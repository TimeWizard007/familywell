<?php

namespace Modules\Inventory;

use App\Support\Media\StoredImage;
use App\Support\Translations;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Private asset files. Storage names are generated. MIME comes from content, not the client.
 * Documents download as attachments. Photos may render inline with nosniff. No public URLs.
 */
final class InventoryAssetFiles
{
    public const DISK = 'r2';

    public static function disk(): string
    {
        if (app()->environment('testing') || filled(config('filesystems.disks.r2.key'))) {
            return 'r2';
        }

        return 'local';
    }

    public const DOCUMENT_MAX_KB = 12288;

    public const PHOTO_MAX_KB = 8192;

    public const DOCUMENT_LIMIT = 20;

    public const PHOTO_LIMIT = 8;

    public const MAX_EDGE = 4096;

    public const DOCUMENT_MIMES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public const PHOTO_MIMES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public static function directory(int $familyId, int $assetId, string $kind): string
    {
        return 'inventory/'.$familyId.'/assets/'.$assetId.'/'.$kind;
    }

    public static function path(int $familyId, int $assetId, string $kind, string $storageName): string
    {
        return self::directory($familyId, $assetId, $kind).'/'.$storageName;
    }

    /** @return array{mime: string, ext: string, bytes: int, sha256: string, width: ?int, height: ?int, contents: string} */
    public static function inspect(UploadedFile $file, bool $photo): array
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages(['file' => Translations::get('inventory.document_upload_failed')]);
        }
        $original = (string) $file->getClientOriginalName();
        if (str_contains($original, '..') || str_contains($original, '/') || str_contains($original, '\\')) {
            throw ValidationException::withMessages(['file' => Translations::get('inventory.document_name_unsafe')]);
        }
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (in_array($ext, ['svg', 'html', 'htm', 'js', 'exe', 'php', 'sh', 'xml'], true)) {
            throw ValidationException::withMessages(['file' => Translations::get('inventory.document_type_rejected')]);
        }
        $maxKb = $photo ? self::PHOTO_MAX_KB : self::DOCUMENT_MAX_KB;
        if ($file->getSize() > $maxKb * 1024) {
            throw ValidationException::withMessages(['file' => Translations::get('inventory.document_too_large')]);
        }
        $contents = (string) file_get_contents($file->getRealPath());
        $mime = self::detectMime($contents);
        $allowed = $photo ? self::PHOTO_MIMES : self::DOCUMENT_MIMES;
        if ($mime === null || ! isset($allowed[$mime])) {
            throw ValidationException::withMessages(['file' => Translations::get('inventory.document_type_rejected')]);
        }
        $width = $height = null;
        if (str_starts_with($mime, 'image/')) {
            $info = @getimagesizefromstring($contents);
            if (! is_array($info) || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1) {
                throw ValidationException::withMessages(['file' => Translations::get('inventory.document_type_rejected')]);
            }
            $width = (int) $info[0];
            $height = (int) $info[1];
            if ($width > self::MAX_EDGE || $height > self::MAX_EDGE) {
                throw ValidationException::withMessages(['file' => Translations::get('inventory.photo_too_large_dims')]);
            }
        }

        return [
            'mime' => $mime,
            'ext' => $allowed[$mime],
            'bytes' => strlen($contents),
            'sha256' => hash('sha256', $contents),
            'width' => $width,
            'height' => $height,
            'contents' => $contents,
        ];
    }

    public static function store(int $familyId, int $assetId, string $kind, string $ext, string $contents): string
    {
        $name = Str::lower(Str::ulid()->toBase32()).'.'.$ext;
        $path = self::path($familyId, $assetId, $kind, $name);
        $ok = Storage::disk(self::disk())->put($path, $contents);
        if (! $ok || ! Storage::disk(self::disk())->exists($path)) {
            throw ValidationException::withMessages(['file' => Translations::get('inventory.document_upload_failed')]);
        }

        return $name;
    }

    public static function delete(int $familyId, int $assetId, string $kind, ?string $storageName): bool
    {
        if (! $storageName || str_contains($storageName, '/') || str_contains($storageName, '..')) {
            return true;
        }
        $path = self::path($familyId, $assetId, $kind, $storageName);
        $disk = Storage::disk(self::disk());
        $ok = true;
        if ($disk->exists($path)) {
            $ok = $disk->delete($path) && ! $disk->exists($path);
        }
        $thumb = StoredImage::thumbPath($path);
        if ($disk->exists($thumb)) {
            $ok = $disk->delete($thumb) && ! $disk->exists($thumb) && $ok;
        }

        return $ok;
    }

    public static function deleteOrQueue(int $familyId, int $assetId, string $kind, ?string $storageName): void
    {
        if (self::delete($familyId, $assetId, $kind, $storageName)) {
            if (Schema::hasTable('inventory_file_cleanups') && $storageName) {
                InventoryFileCleanup::query()->where('family_id', $familyId)->where('kind', $kind)->where('storage_name', $storageName)->delete();
            }

            return;
        }
        if (! Schema::hasTable('inventory_file_cleanups') || ! $storageName) {
            return;
        }
        InventoryFileCleanup::query()->updateOrCreate(
            ['family_id' => $familyId, 'kind' => $kind, 'storage_name' => $storageName],
            ['asset_id' => $assetId, 'last_error' => 'delete_failed', 'attempts' => 1],
        );
    }

    public static function retryCleanups(?int $familyId = null): int
    {
        if (! Schema::hasTable('inventory_file_cleanups')) {
            return 0;
        }
        $done = 0;
        $rows = InventoryFileCleanup::withoutGlobalScopes()
            ->when($familyId, fn ($q) => $q->where('family_id', $familyId))
            ->orderBy('id')
            ->get();
        foreach ($rows as $row) {
            if (self::delete((int) $row->family_id, (int) $row->asset_id, (string) $row->kind, (string) $row->storage_name)) {
                $row->delete();
                $done++;
            } else {
                $row->forceFill(['attempts' => (int) $row->attempts + 1, 'last_error' => 'delete_failed'])->save();
            }
        }

        return $done;
    }

    public static function exists(int $familyId, int $assetId, string $kind, string $storageName): bool
    {
        return Storage::disk(self::disk())->exists(self::path($familyId, $assetId, $kind, $storageName));
    }

    public static function response(int $familyId, int $assetId, string $kind, string $storageName, string $mime, string $downloadName, bool $inline): StreamedResponse
    {
        if (str_contains($storageName, '/') || str_contains($storageName, '..')) {
            abort(404);
        }
        $path = self::path($familyId, $assetId, $kind, $storageName);
        abort_unless(Storage::disk(self::disk())->exists($path), 404);
        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '_', $downloadName) ?: 'document';
        $disposition = ($inline && str_starts_with($mime, 'image/')) ? 'inline' : 'attachment';

        return Storage::disk(self::disk())->response($path, $safe, [
            'Content-Type' => $mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => $disposition.'; filename="'.$safe.'"',
            'Cache-Control' => 'private, no-store',
            'X-Frame-Options' => 'DENY',
        ]);
    }

    private static function detectMime(string $contents): ?string
    {
        if (str_starts_with($contents, '%PDF')) {
            return 'application/pdf';
        }
        if (str_starts_with($contents, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }
        if (str_starts_with($contents, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }
        if (strlen($contents) >= 12 && str_starts_with($contents, 'RIFF') && substr($contents, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        $trim = ltrim($contents);
        if (str_starts_with($trim, '<') || str_starts_with($trim, '<?xml')) {
            return null;
        }

        return null;
    }
}
