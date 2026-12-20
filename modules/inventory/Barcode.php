<?php

namespace Modules\Inventory;

use InvalidArgumentException;

/**
 * Retail barcode validation and GTIN-14 normalization.
 * EAN-8, EAN-13, UPC-A and UPC-E are supported. Eight-digit input requires an explicit format.
 */
final class Barcode
{
    public const FORMATS = ['ean8', 'ean13', 'upca', 'upce'];

    /**
     * @return array{format:string,code_raw:string,gtin14:string,display:string}
     */
    public static function normalize(string $raw, ?string $format): array
    {
        $digits = preg_replace('/[\s-]+/', '', $raw) ?? '';
        if ($digits === '' || ! preg_match('/^\d+$/', $digits)) {
            throw new InvalidArgumentException('Barcode must contain digits only.');
        }
        $format = $format !== null ? strtolower(trim($format)) : null;
        if ($format === null || $format === '') {
            $format = self::inferFormat($digits);
        }
        if (! in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException('Unknown barcode format.');
        }

        $canonical = match ($format) {
            'ean8' => self::ean8($digits),
            'ean13' => self::ean13($digits),
            'upca' => self::upca($digits),
            'upce' => self::upce($digits),
        };

        return [
            'format' => $format,
            'code_raw' => $digits,
            'gtin14' => $canonical,
            'display' => $digits,
        ];
    }

    public static function inferFormat(string $digits): string
    {
        return match (strlen($digits)) {
            12 => 'upca',
            13 => 'ean13',
            8 => throw new InvalidArgumentException('Eight-digit barcodes require an explicit EAN-8 or UPC-E format.'),
            default => throw new InvalidArgumentException('Barcode length does not match a supported retail format.'),
        };
    }

    public static function expandUpce(string $upce): string
    {
        if (! preg_match('/^[01]\d{7}$/', $upce)) {
            throw new InvalidArgumentException('UPC-E must be 8 digits and start with 0 or 1.');
        }
        $ns = $upce[0];
        $d = substr($upce, 1, 6);
        $check = $upce[7];
        $last = $d[5];
        $body = match (true) {
            in_array($last, ['0', '1', '2'], true) => $d[0].$d[1].$last.'0000'.$d[2].$d[3].$d[4],
            $last === '3' => $d[0].$d[1].$d[2].'00000'.$d[3].$d[4],
            $last === '4' => $d[0].$d[1].$d[2].$d[3].'00000'.$d[4],
            default => $d[0].$d[1].$d[2].$d[3].$d[4].'0000'.$last,
        };
        $upca = $ns.$body.$check;
        if (! self::validCheckDigit($upca)) {
            throw new InvalidArgumentException('UPC-E check digit is invalid.');
        }

        return $upca;
    }

    public static function gtin14(string $bodyWithCheck): string
    {
        if (! self::validCheckDigit($bodyWithCheck)) {
            throw new InvalidArgumentException('Barcode check digit is invalid.');
        }

        return str_pad($bodyWithCheck, 14, '0', STR_PAD_LEFT);
    }

    public static function validCheckDigit(string $digits): bool
    {
        if (! preg_match('/^\d{8,14}$/', $digits)) {
            return false;
        }
        $check = (int) substr($digits, -1);
        $body = substr($digits, 0, -1);

        return self::checkDigit($body) === $check;
    }

    public static function checkDigit(string $body): int
    {
        $sum = 0;
        $reversed = strrev($body);
        $length = strlen($reversed);
        for ($i = 0; $i < $length; $i++) {
            $n = (int) $reversed[$i];
            $sum += ($i % 2 === 0) ? $n * 3 : $n;
        }

        return (10 - ($sum % 10)) % 10;
    }

    private static function ean8(string $digits): string
    {
        if (strlen($digits) !== 8) {
            throw new InvalidArgumentException('EAN-8 must be 8 digits.');
        }

        return self::gtin14($digits);
    }

    private static function ean13(string $digits): string
    {
        if (strlen($digits) !== 13) {
            throw new InvalidArgumentException('EAN-13 must be 13 digits.');
        }

        return self::gtin14($digits);
    }

    private static function upca(string $digits): string
    {
        if (strlen($digits) !== 12) {
            throw new InvalidArgumentException('UPC-A must be 12 digits.');
        }

        return self::gtin14($digits);
    }

    private static function upce(string $digits): string
    {
        return self::gtin14(self::expandUpce($digits));
    }
}
