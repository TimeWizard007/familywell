<?php

namespace Modules\Wallet;

use App\Support\Translations;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Inventory\Barcode;

/**
 * Wallet code payloads. The stored format and payload stay as entered or scanned.
 * Unsupported formats are rejected; nothing is rewritten as QR.
 */
final class WalletCode
{
    public const FORMATS = ['ean8', 'ean13', 'upca', 'upce', 'code128', 'code39', 'qr', 'datamatrix', 'aztec', 'pdf417'];

    /**
     * @return array{format:?string,payload:?string}
     */
    public static function normalize(?string $payload, ?string $format): array
    {
        $payload = $payload !== null ? trim($payload) : '';
        $format = $format !== null ? strtolower(trim($format)) : '';
        if ($payload === '' && $format === '') {
            return ['format' => null, 'payload' => null];
        }
        if ($payload === '' || $format === '') {
            // P1 cards may still hold a payload without a format. P2 UI always sends both.
            if ($payload !== '' && $format === '') {
                return ['format' => null, 'payload' => $payload];
            }
            throw ValidationException::withMessages([
                'barcode_format' => Translations::get('wallet.format_required'),
            ]);
        }
        if (! in_array($format, self::FORMATS, true)) {
            throw ValidationException::withMessages([
                'barcode_format' => Translations::get('wallet.format_unsupported'),
            ]);
        }

        try {
            $canonical = match ($format) {
                'ean8', 'ean13', 'upca', 'upce' => self::retail($payload, $format),
                'code128' => self::code128($payload),
                'code39' => self::code39($payload),
                default => self::matrix($payload, $format),
            };
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'code_payload' => Translations::get('wallet.code_invalid'),
            ]);
        }

        return ['format' => $format, 'payload' => $canonical];
    }

    public static function compressUpce(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) === 13 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) === 14 && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (preg_match('/^[01]\d{7}$/', $digits)) {
            return $digits;
        }
        if (! preg_match('/^[01]\d{11}$/', $digits)) {
            return null;
        }

        $ns = $digits[0];
        $body = substr($digits, 1, 10);
        $check = $digits[11];
        $data = null;
        if (in_array($body[2], ['0', '1', '2'], true) && substr($body, 3, 4) === '0000') {
            $data = $body[0].$body[1].$body[7].$body[8].$body[9].$body[2];
        } elseif (substr($body, 3, 5) === '00000' && $body[2] !== '0') {
            $data = substr($body, 0, 3).substr($body, 8, 2).'3';
        } elseif (substr($body, 4, 5) === '00000' && $body[3] !== '0') {
            $data = substr($body, 0, 4).$body[9].'4';
        } elseif (substr($body, 5, 4) === '0000' && ! in_array($body[9], ['0', '1', '2'], true)) {
            $data = substr($body, 0, 5).$body[9];
        }
        if ($data === null) {
            return null;
        }
        $upce = $ns.$data.$check;
        try {
            return Barcode::expandUpce($upce) === $digits ? $upce : null;
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function retail(string $payload, string $format): string
    {
        $digits = preg_replace('/[\s-]+/', '', $payload) ?? '';
        if ($format === 'upca' && strlen($digits) === 13 && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        if ($format === 'upce') {
            $compressed = self::compressUpce($digits);
            if ($compressed === null) {
                throw new InvalidArgumentException('UPC-E payload is invalid.');
            }
            $digits = $compressed;
        }
        $normalized = Barcode::normalize($digits, $format);

        return $normalized['code_raw'];
    }

    private static function code128(string $payload): string
    {
        if ($payload === '' || strlen($payload) > 80 || ! preg_match('/^[\x20-\x7E]+$/', $payload)) {
            throw new InvalidArgumentException('Code 128 payload is invalid.');
        }

        return $payload;
    }

    private static function code39(string $payload): string
    {
        if ($payload === '' || strlen($payload) > 48 || ! preg_match('/^[0-9A-Z \-\.\$\/\+%]+$/', $payload)) {
            throw new InvalidArgumentException('Code 39 payload is invalid.');
        }

        return $payload;
    }

    private static function matrix(string $payload, string $format): string
    {
        $max = match ($format) {
            'qr' => 512,
            'datamatrix' => 512,
            'aztec' => 512,
            default => 512,
        };
        if ($payload === '' || mb_strlen($payload) > $max) {
            throw new InvalidArgumentException('Code payload is invalid.');
        }

        return $payload;
    }
}
