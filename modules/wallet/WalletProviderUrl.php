<?php

namespace Modules\Wallet;

use App\Support\Translations;
use Illuminate\Validation\ValidationException;

/**
 * Optional provider website on a wallet card. Only HTTPS URLs are stored.
 * The app never fetches the destination.
 */
final class WalletProviderUrl
{
    public static function normalize(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (strlen($url) > 500 || ! self::isHttps($url)) {
            throw ValidationException::withMessages([
                'provider_url' => Translations::get('wallet.provider_url_invalid'),
            ]);
        }

        return $url;
    }

    public static function host(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? $host : null;
    }

    public static function isHttps(string $url): bool
    {
        if (preg_match('/\s/', $url) || ! str_starts_with(strtolower($url), 'https://')) {
            return false;
        }
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return (bool) filter_var($url, FILTER_VALIDATE_URL);
    }
}
