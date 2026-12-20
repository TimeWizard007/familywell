<?php

namespace Modules\Inventory;

use App\Support\Media\StoredImage;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * Optional Open Food Facts lookup. Disabled families never leave the process.
 * Scanning and ordinary barcode resolve never call this class.
 */
final class InventoryOff
{
    public const USER_AGENT = 'FamilyWell/1.3 (https://familywell.org)';

    public const API_HOST = 'world.openfoodfacts.org';

    public const SUCCESS_TTL_DAYS = 7;

    public const NEGATIVE_TTL_HOURS = 24;

    public const MAX_JSON_BYTES = 262144;

    public const MAX_IMAGE_BYTES = 2097152;

    public const MAX_IMAGE_EDGE = 4000;

    public const RATE_PER_MINUTE = 12;

    public const FIELDS = 'code,product_name,generic_name,brands,quantity,categories,image_front_url,image_url';

    /** @var list<string> */
    public const IMAGE_HOSTS = [
        'images.openfoodfacts.org',
        'static.openfoodfacts.org',
        'world.openfoodfacts.org',
    ];

    public static function enabled(?int $familyId = null): bool
    {
        return (bool) InventorySetting::current($familyId ?? (int) CurrentFamily::id())->off_enabled;
    }

    public static function imagesAccepted(): bool
    {
        return (bool) config('inventory.off_accept_images', false);
    }

    public static function sharedCacheStore(): string
    {
        $default = (string) config('cache.default');

        return in_array($default, ['database', 'redis', 'memcached'], true) ? $default : 'database';
    }

    /**
     * Bounded OFF lookup codes for a normalized retail barcode. Never submits GTIN-14.
     *
     * @param  array{format:string,code_raw:string,gtin14:string,display:string}  $normalized
     * @return list<string>
     */
    public static function lookupCodes(array $normalized): array
    {
        $display = $normalized['display'];
        $format = $normalized['format'];
        if ($format === 'ean8') {
            return [$display];
        }
        if ($format === 'ean13') {
            return [$display];
        }
        if ($format === 'upce') {
            $display = Barcode::expandUpce($normalized['code_raw']);
        }
        $codes = [$display];
        if (strlen($display) === 12) {
            $codes[] = '0'.$display;
        }

        return array_values(array_unique($codes));
    }

    /**
     * @return array<string, mixed>
     */
    public static function suggest(string $raw, ?string $format, bool $refresh = false): array
    {
        if (! self::enabled()) {
            throw ValidationException::withMessages(['code' => Translations::get('inventory.off_disabled')]);
        }
        try {
            $normalized = Barcode::normalize($raw, $format);
        } catch (\InvalidArgumentException $e) {
            $key = str_contains($e->getMessage(), 'explicit') ? 'inventory.barcode_format_required' : 'inventory.barcode_invalid';
            throw ValidationException::withMessages(['code' => Translations::get($key)]);
        }

        $owned = InventoryProductBarcode::query()->where('gtin14', $normalized['gtin14'])->first();
        if ($owned) {
            return [
                'kind' => 'local',
                'gtin14' => $normalized['gtin14'],
                'message' => Translations::get('inventory.off_local_owned'),
            ];
        }

        $cached = InventoryOffCache::query()->where('gtin14', $normalized['gtin14'])->first();
        if ($cached && ! $refresh && $cached->expires_at?->isFuture()) {
            return self::present($normalized, $cached, true);
        }

        $lock = Cache::store(self::sharedCacheStore())->lock('off-fetch-'.$normalized['gtin14'], 20);
        try {
            $lock->block(10);
            $cached = InventoryOffCache::query()->where('gtin14', $normalized['gtin14'])->first();
            if ($cached && ! $refresh && $cached->expires_at?->isFuture()) {
                return self::present($normalized, $cached, true);
            }
            $result = self::fetch($normalized);
            self::store($normalized, $result);

            return self::present($normalized, InventoryOffCache::query()->where('gtin14', $normalized['gtin14'])->first(), false);
        } catch (LockTimeoutException) {
            return self::unavailable($normalized, 'rate_limited');
        } finally {
            optional($lock)->release();
        }
    }

    public static function attachAcceptedImage(InventoryProduct $product, string $gtin14): void
    {
        if (! self::imagesAccepted()) {
            throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_rejected')]);
        }
        $row = InventoryOffCache::query()->where('gtin14', $gtin14)->first();
        $url = $row?->image_url;
        if (! is_string($url) || $url === '') {
            throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_unavailable')]);
        }
        $bytes = self::downloadImage($url);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $ext = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_rejected')]),
        };
        $path = tempnam(sys_get_temp_dir(), 'off');
        try {
            file_put_contents($path, $bytes);
            $upload = new UploadedFile($path, 'off.'.$ext, $mime, null, true);
            StoredImage::delete($product->image_path);
            $product->update([
                'image_path' => StoredImage::store($upload, null, 'inventory'),
                'image_license' => 'CC-BY-SA',
                'image_attribution' => 'Open Food Facts (CC BY-SA)',
            ]);
        } finally {
            if (is_string($path) && is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * @param  array{format:string,code_raw:string,gtin14:string,display:string}  $normalized
     * @return array{status:string,lookup_code:string,payload:?array,image_url:?string,reason:?string}
     */
    private static function fetch(array $normalized): array
    {
        $last = ['status' => 'not_found', 'lookup_code' => $normalized['display'], 'payload' => null, 'image_url' => null, 'reason' => 'not_found'];
        foreach (self::lookupCodes($normalized) as $code) {
            $attempt = self::request($code);
            $last = $attempt + ['lookup_code' => $code];
            if ($attempt['status'] === 'found') {
                return $last;
            }
            if (in_array($attempt['status'], ['unavailable'], true) && ($attempt['reason'] ?? '') !== 'not_found') {
                return $last;
            }
        }

        return $last;
    }

    /**
     * @return array{status:string,payload:?array,image_url:?string,reason:?string}
     */
    private static function request(string $code): array
    {
        $base = rtrim((string) config('inventory.off_base', 'https://'.self::API_HOST), '/');
        $host = parse_url($base, PHP_URL_HOST);
        if ($host !== self::API_HOST) {
            return ['status' => 'unavailable', 'payload' => null, 'image_url' => null, 'reason' => 'host'];
        }
        if (self::retryAfterActive()) {
            return ['status' => 'unavailable', 'payload' => null, 'image_url' => null, 'reason' => 'rate_limited'];
        }
        $url = $base.'/api/v3/product/'.rawurlencode($code).'?fields='.self::FIELDS;
        try {
            $resolve = self::curlResolve($host, 443);
        } catch (\Throwable) {
            return ['status' => 'unavailable', 'payload' => null, 'image_url' => null, 'reason' => 'network'];
        }
        if (! self::consumeBudget()) {
            return ['status' => 'unavailable', 'payload' => null, 'image_url' => null, 'reason' => 'rate_limited'];
        }
        try {
            $response = Http::withHeaders([
                'User-Agent' => self::USER_AGENT,
                'Accept' => 'application/json',
            ])->connectTimeout(3)->timeout(8)->withOptions([
                'allow_redirects' => false,
                'curl' => [CURLOPT_RESOLVE => $resolve],
            ])->get($url);
        } catch (\Throwable) {
            return ['status' => 'unavailable', 'payload' => null, 'image_url' => null, 'reason' => 'network'];
        }

        if ($response->status() === 429 || $response->status() === 503) {
            self::rememberRetryAfter($response->header('Retry-After'));

            return ['status' => 'unavailable', 'payload' => null, 'image_url' => null, 'reason' => 'rate_limited'];
        }
        if ($response->status() >= 500) {
            return ['status' => 'unavailable', 'payload' => null, 'image_url' => null, 'reason' => 'server'];
        }
        if ($response->status() === 404) {
            return ['status' => 'not_found', 'payload' => null, 'image_url' => null, 'reason' => 'not_found'];
        }
        if ($response->status() >= 300) {
            return ['status' => 'unavailable', 'payload' => null, 'image_url' => null, 'reason' => 'redirect'];
        }
        $body = $response->body();
        if (strlen($body) > self::MAX_JSON_BYTES) {
            return ['status' => 'unavailable', 'payload' => null, 'image_url' => null, 'reason' => 'too_large'];
        }
        $json = json_decode($body, true);
        if (! is_array($json)) {
            return ['status' => 'unavailable', 'payload' => null, 'image_url' => null, 'reason' => 'invalid_json'];
        }
        $found = ($json['status'] ?? null) === 1
            || ($json['status'] ?? null) === 'success'
            || (($json['result']['id'] ?? null) === 'product_found');
        $product = is_array($json['product'] ?? null) ? $json['product'] : null;
        if (! $found || $product === null) {
            return ['status' => 'not_found', 'payload' => null, 'image_url' => null, 'reason' => 'not_found'];
        }

        $payload = self::subset($product, $code);
        $image = self::safeImageUrl($product['image_front_url'] ?? $product['image_url'] ?? null);

        return ['status' => 'found', 'payload' => $payload, 'image_url' => $image, 'reason' => null];
    }

    /**
     * @param  array<string, mixed>  $product
     * @return array<string, mixed>
     */
    private static function subset(array $product, string $code): array
    {
        $name = self::text($product['product_name'] ?? null) ?: self::text($product['generic_name'] ?? null);
        $quantity = self::text($product['quantity'] ?? null);
        $parsed = self::parseQuantity($quantity);

        return [
            'code' => $code,
            'name' => $name,
            'brand' => self::text($product['brands'] ?? null),
            'description' => self::text($product['generic_name'] ?? null),
            'quantityText' => $quantity,
            'packageQuantity' => $parsed['quantity'],
            'packageUnit' => $parsed['unit'],
            'packageResolved' => $parsed['resolved'],
            'category' => self::category($product['categories'] ?? null),
            'sourceUrl' => 'https://world.openfoodfacts.org/product/'.$code,
            'attribution' => 'Open Food Facts',
            'license' => 'ODbL / Database Contents License',
            'imageLicense' => 'CC-BY-SA',
        ];
    }

    /** @return array{quantity:?string,unit:?string,resolved:bool} */
    public static function parseQuantity(?string $text): array
    {
        if ($text === null || trim($text) === '') {
            return ['quantity' => null, 'unit' => null, 'resolved' => false];
        }
        if (! preg_match('/^\s*(\d+(?:[.,]\d+)?)\s*(kg|g|ml|l|L)\s*$/u', $text, $m)) {
            return ['quantity' => null, 'unit' => null, 'resolved' => false];
        }
        $qty = str_replace(',', '.', $m[1]);
        $unit = strtolower($m[2]) === 'l' ? 'L' : strtolower($m[2]);

        return ['quantity' => $qty, 'unit' => $unit, 'resolved' => true];
    }

    private static function category(mixed $value): ?string
    {
        $text = self::text($value);
        if ($text === null) {
            return null;
        }
        $first = trim(explode(',', $text)[0]);

        return $first !== '' ? mb_substr($first, 0, 80) : null;
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trim = trim($value);

        return $trim === '' ? null : mb_substr($trim, 0, 255);
    }

    /** @return list<string> */
    public static function publicIps(string $host): array
    {
        $ips = [];
        foreach (@dns_get_record($host, DNS_A + DNS_AAAA) ?: [] as $row) {
            if (! empty($row['ip'])) {
                $ips[] = $row['ip'];
            }
            if (! empty($row['ipv6'])) {
                $ips[] = $row['ipv6'];
            }
        }
        if ($ips === []) {
            $ips = gethostbynamel($host) ?: [];
        }
        $ips = array_values(array_unique($ips));
        if ($ips === []) {
            throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_unavailable')]);
        }
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_rejected')]);
            }
        }

        return $ips;
    }

    /** @return list<string> */
    public static function curlResolve(string $host, int $port): array
    {
        $entries = [];
        foreach (self::publicIps($host) as $ip) {
            $entries[] = str_contains($ip, ':') ? "{$host}:{$port}:[{$ip}]" : "{$host}:{$port}:{$ip}";
        }

        return $entries;
    }

    private static function consumeBudget(): bool
    {
        $limiter = new RateLimiter(Cache::store(self::sharedCacheStore()));

        return $limiter->attempt('off-product-read', self::RATE_PER_MINUTE, fn () => true, 60);
    }

    private static function retryAfterActive(): bool
    {
        $until = Cache::store(self::sharedCacheStore())->get('off-retry-until');

        return is_numeric($until) && (int) $until > time();
    }

    private static function rememberRetryAfter(mixed $header): void
    {
        $seconds = 0;
        if (is_numeric($header)) {
            $seconds = (int) $header;
        } elseif (is_string($header) && $header !== '') {
            $when = strtotime($header);
            $seconds = $when ? max(0, $when - time()) : 0;
        }
        if ($seconds <= 0) {
            return;
        }
        $seconds = min($seconds, 3600);
        Cache::store(self::sharedCacheStore())->put('off-retry-until', time() + $seconds, $seconds);
    }

    public static function safeImageUrl(mixed $url): ?string
    {
        if (! is_string($url) || $url === '') {
            return null;
        }
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user'])) {
            return null;
        }
        $host = strtolower($parts['host']);
        if (! in_array($host, self::IMAGE_HOSTS, true)) {
            return null;
        }

        return $url;
    }

    private static function downloadImage(string $url): string
    {
        $safe = self::safeImageUrl($url);
        if ($safe === null) {
            throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_rejected')]);
        }
        $host = strtolower((string) parse_url($safe, PHP_URL_HOST));
        $resolve = self::curlResolve($host, 443);
        try {
            $response = Http::withHeaders(['User-Agent' => self::USER_AGENT])
                ->connectTimeout(3)->timeout(8)
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => $resolve],
                ])->get($safe);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
            throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_unavailable')]);
        }
        if ($response->status() >= 300 && $response->status() < 400) {
            throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_rejected')]);
        }
        $effective = (string) $response->effectiveUri();
        if ($effective !== '' && self::safeImageUrl($effective) === null && parse_url($effective, PHP_URL_HOST)) {
            throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_rejected')]);
        }
        if (! $response->successful()) {
            throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_unavailable')]);
        }
        $bytes = $response->body();
        if ($bytes === '' || strlen($bytes) > self::MAX_IMAGE_BYTES) {
            throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_rejected')]);
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_rejected')]);
        }
        $info = @getimagesizefromstring($bytes);
        if (! is_array($info) || ($info[0] ?? 0) > self::MAX_IMAGE_EDGE || ($info[1] ?? 0) > self::MAX_IMAGE_EDGE) {
            throw ValidationException::withMessages(['accept_image' => Translations::get('inventory.off_image_rejected')]);
        }

        return $bytes;
    }

    /**
     * @param  array{format:string,code_raw:string,gtin14:string,display:string}  $normalized
     * @param  array{status:string,lookup_code:string,payload:?array,image_url:?string,reason:?string}  $result
     */
    private static function store(array $normalized, array $result): void
    {
        $ttl = $result['status'] === 'found'
            ? now()->addDays(self::SUCCESS_TTL_DAYS)
            : now()->addHours(self::NEGATIVE_TTL_HOURS);
        if ($result['status'] === 'unavailable') {
            $ttl = now()->addMinutes(10);
        }
        InventoryOffCache::query()->updateOrCreate(
            ['gtin14' => $normalized['gtin14']],
            [
                'lookup_code' => $result['lookup_code'],
                'status' => $result['status'],
                'payload' => $result['payload'],
                'image_url' => $result['image_url'],
                'fetched_at' => now(),
                'expires_at' => $ttl,
            ],
        );
        InventoryOffCache::query()->where('expires_at', '<', now()->subDays(30))->delete();
    }

    /**
     * @param  array{format:string,code_raw:string,gtin14:string,display:string}  $normalized
     * @return array<string, mixed>
     */
    private static function present(array $normalized, ?InventoryOffCache $row, bool $cached): array
    {
        $status = $row?->status ?? 'unavailable';
        $payload = is_array($row?->payload) ? $row->payload : null;

        return [
            'kind' => $status === 'found' ? 'suggestion' : $status,
            'cached' => $cached,
            'format' => $normalized['format'],
            'code' => $normalized['display'],
            'gtin14' => $normalized['gtin14'],
            'lookupCode' => $row?->lookup_code,
            'suggestion' => $payload,
            'hasImage' => self::imagesAccepted() && is_string($row?->image_url) && $row->image_url !== '',
            'source' => 'Open Food Facts',
            'attribution' => 'Open Food Facts',
            'license' => 'ODbL / Database Contents License; images CC BY-SA',
        ];
    }

    /**
     * @param  array{format:string,code_raw:string,gtin14:string,display:string}  $normalized
     * @return array<string, mixed>
     */
    private static function unavailable(array $normalized, string $reason): array
    {
        return [
            'kind' => 'unavailable',
            'cached' => false,
            'reason' => $reason,
            'format' => $normalized['format'],
            'code' => $normalized['display'],
            'gtin14' => $normalized['gtin14'],
            'suggestion' => null,
            'hasImage' => false,
            'source' => 'Open Food Facts',
        ];
    }
}
