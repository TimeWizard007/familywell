<?php

namespace Modules\Inventory;

/**
 * Authenticated FamilyWell QR identifiers. The payload is a configured application URL plus
 * a stable public id. It is not a credential.
 */
final class InventoryQr
{
    public static function baseUrl(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public static function productUrl(string $publicId): string
    {
        return self::baseUrl().'/m/inventory/p/'.$publicId;
    }

    public static function locationUrl(string $publicId): string
    {
        return self::baseUrl().'/m/inventory/l/'.$publicId;
    }

    public static function warehouseUrl(string $publicId): string
    {
        return self::baseUrl().'/m/inventory/w/'.$publicId;
    }

    public static function assetUrl(string $publicId): string
    {
        return self::baseUrl().'/m/inventory/a/'.$publicId;
    }

    /**
     * @return array{kind:'product'|'location'|'warehouse'|'asset', publicId:string}|null
     */
    public static function parse(string $raw): ?array
    {
        $value = trim($raw);
        if ($value === '' || strlen($value) > 512) {
            return null;
        }

        $path = $value;
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) === 1) {
            $parts = parse_url($value);
            if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
                return null;
            }
            $scheme = strtolower((string) $parts['scheme']);
            if (! in_array($scheme, ['http', 'https'], true)) {
                return null;
            }
            $app = parse_url(self::baseUrl());
            $appHost = strtolower((string) ($app['host'] ?? ''));
            $host = strtolower((string) $parts['host']);
            if ($appHost === '' || $host !== $appHost) {
                return null;
            }
            $appPort = $app['port'] ?? (($app['scheme'] ?? 'https') === 'https' ? 443 : 80);
            $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
            if ((int) $port !== (int) $appPort) {
                return null;
            }
            $path = (string) ($parts['path'] ?? '');
        }

        if (preg_match('#^/m/inventory/p/([a-f0-9]{32})/?$#', $path, $m) === 1) {
            return ['kind' => 'product', 'publicId' => $m[1]];
        }
        if (preg_match('#^/m/inventory/l/([a-f0-9]{32})/?$#', $path, $m) === 1) {
            return ['kind' => 'location', 'publicId' => $m[1]];
        }
        if (preg_match('#^/m/inventory/w/([a-f0-9]{32})/?$#', $path, $m) === 1) {
            return ['kind' => 'warehouse', 'publicId' => $m[1]];
        }
        if (preg_match('#^/m/inventory/a/([a-f0-9]{32})/?$#', $path, $m) === 1) {
            return ['kind' => 'asset', 'publicId' => $m[1]];
        }

        return null;
    }

    public static function looksLikeUrl(string $raw): bool
    {
        $value = trim($raw);

        return str_starts_with($value, '/') || preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) === 1;
    }

    public static function safeReturnPath(?string $path): string
    {
        $path = trim((string) $path);
        if ($path === '' || ! str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '\\')) {
            return '/m/inventory/scan';
        }
        if (preg_match('#^/m/(inventory|shopping)(/[A-Za-z0-9/_\\-\\.?=&%]*)?$#', $path) !== 1) {
            return '/m/inventory/scan';
        }

        return $path;
    }
}
