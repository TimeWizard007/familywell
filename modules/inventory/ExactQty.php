<?php

namespace Modules\Inventory;

use InvalidArgumentException;

/**
 * Exact inventory quantity arithmetic. Values are decimal strings. Storage is NUMERIC(20,6):
 * at most 14 integer digits and 6 fractional digits. No float casts. Conversions that cannot
 * be represented at the destination scale are rejected rather than rounded.
 */
final class ExactQty
{
    public const SCALE = 6;

    public const MAX_INTEGER_DIGITS = 14;

    public const MAX = '99999999999999.999999';

    /** Intermediate product scale, wide enough that a later destination-scale check is honest. */
    private const WORK_SCALE = 20;

    public static function parse(string $raw, int $scale): string
    {
        $value = self::normalize($raw);
        self::assertScale($value, $scale);
        self::assertFits($value);

        return self::trimScale($value, $scale);
    }

    public static function normalize(string $raw): string
    {
        $raw = trim(str_replace(',', '.', $raw));
        if ($raw === '' || ! preg_match('/^\d+(?:\.\d+)?$/', $raw)) {
            throw new InvalidArgumentException('Quantity must be a non-negative decimal string.');
        }
        [$whole, $frac] = array_pad(explode('.', $raw, 2), 2, '');
        $whole = ltrim($whole, '0');
        $whole = $whole === '' ? '0' : $whole;
        if (strlen($whole) > self::MAX_INTEGER_DIGITS) {
            throw new InvalidArgumentException('Quantity exceeds 14 integer digits.');
        }
        if ($frac === '') {
            return $whole;
        }

        return $whole.'.'.$frac;
    }

    public static function assertFits(string $value): void
    {
        $value = self::normalize($value);
        [$whole, $frac] = array_pad(explode('.', $value, 2), 2, '');
        if (strlen($whole) > self::MAX_INTEGER_DIGITS) {
            throw new InvalidArgumentException('Quantity exceeds 14 integer digits.');
        }
        if (strlen(rtrim($frac, '0')) > self::SCALE) {
            throw new InvalidArgumentException('Quantity exceeds 6 fractional digits.');
        }
        if (bccomp(self::pad($value, self::SCALE), self::MAX, self::SCALE) === 1) {
            throw new InvalidArgumentException('Quantity exceeds NUMERIC(20,6).');
        }
    }

    public static function assertScale(string $value, int $scale): void
    {
        $value = self::normalize($value);
        $frac = explode('.', $value, 2)[1] ?? '';
        if ($scale === 0 && rtrim($frac, '0') !== '') {
            throw new InvalidArgumentException('Count units reject fractional quantities.');
        }
        if (strlen(rtrim($frac, '0')) > $scale) {
            throw new InvalidArgumentException('Quantity has more fractional digits than the unit allows.');
        }
    }

    public static function add(string $a, string $b): string
    {
        $sum = bcadd(self::parse($a, self::SCALE), self::parse($b, self::SCALE), self::SCALE);
        self::assertFits($sum);

        return self::trimScale($sum, self::SCALE);
    }

    /**
     * Multiply at a wide intermediate scale, then require the result to be exact at $destScale.
     * bcmul at scale 6 is not used to decide original exactness: that would silently round.
     */
    public static function mulExact(string $a, string $b, int $destScale): string
    {
        $left = self::normalize($a);
        $right = self::normalize($b);
        self::assertFits($left);
        self::assertFits($right);
        $product = bcmul($left, $right, self::WORK_SCALE);
        if (! self::integerPartFits($product)) {
            throw new InvalidArgumentException('Quantity multiplication overflowed.');
        }
        if (! self::exactAtScale($product, $destScale)) {
            throw new InvalidArgumentException('Conversion is not exact at the destination scale.');
        }
        $roundedCheck = self::trimScale($product, $destScale);
        self::assertFits($roundedCheck);
        self::assertScale($roundedCheck, $destScale);

        return $roundedCheck;
    }

    public static function convert(string $quantity, string $fromFactor, string $toFactor, int $destScale): string
    {
        $base = self::mulExact($quantity, $fromFactor, self::SCALE);
        if (bccomp($toFactor, '1', self::SCALE) === 0) {
            self::assertScale($base, $destScale);

            return self::trimScale($base, $destScale);
        }
        $work = bcdiv($base, self::normalize($toFactor), self::WORK_SCALE);
        if (! self::exactAtScale($work, $destScale)) {
            throw new InvalidArgumentException('Conversion is not exact at the destination scale.');
        }
        $result = self::trimScale($work, $destScale);
        self::assertFits($result);

        return $result;
    }

    public static function compare(string $a, string $b): int
    {
        return bccomp(self::signed($a), self::signed($b), self::SCALE);
    }

    public static function signed(string $raw): string
    {
        $raw = trim(str_replace(',', '.', $raw));
        $negative = str_starts_with($raw, '-');
        $body = $negative ? substr($raw, 1) : ltrim($raw, '+');
        $value = self::normalize($body === '' ? '0' : $body);

        return $negative && ! self::isZeroUnsigned($value) ? '-'.$value : $value;
    }

    private static function isZeroUnsigned(string $value): bool
    {
        return bccomp(self::normalize($value), '0', self::SCALE) === 0;
    }

    public static function sub(string $a, string $b): string
    {
        $diff = bcsub(self::pad($a, self::SCALE), self::pad($b, self::SCALE), self::SCALE);
        if (str_starts_with($diff, '-')) {
            $abs = self::trimScale(substr($diff, 1), self::SCALE);
            self::assertFits($abs);

            return $abs === '0' ? '0' : '-'.$abs;
        }
        self::assertFits($diff);

        return self::trimScale($diff, self::SCALE);
    }

    public static function negate(string $value): string
    {
        $value = trim($value);
        if (str_starts_with($value, '-')) {
            $positive = self::normalize(substr($value, 1));

            return $positive;
        }
        $value = self::normalize($value);

        return self::isZero($value) ? '0' : '-'.$value;
    }

    public static function abs(string $value): string
    {
        $value = trim($value);

        return str_starts_with($value, '-') ? self::normalize(substr($value, 1)) : self::normalize($value);
    }

    public static function parseSigned(string $raw): string
    {
        $raw = trim(str_replace(',', '.', $raw));
        $negative = str_starts_with($raw, '-');
        $body = $negative ? substr($raw, 1) : $raw;
        $value = self::parse($body, self::SCALE);

        return $negative && ! self::isZero($value) ? '-'.$value : $value;
    }

    /**
     * Parse a stock quantity. Count units reject fractions unless a grandfathered remainder is allowed.
     */
    public static function parseStock(string $raw, int $scale, bool $allowFractionalCount = false): string
    {
        $value = self::normalize($raw);
        if ($scale === 0 && $allowFractionalCount) {
            self::assertFits($value);

            return self::trimScale($value, self::SCALE);
        }
        self::assertScale($value, $scale);
        self::assertFits($value);

        return self::trimScale($value, $scale);
    }

    /** Convert a request or JSON quantity into a decimal string without stock arithmetic. */
    public static function fromInput(mixed $value): string
    {
        if (is_int($value)) {
            return self::normalize((string) $value);
        }
        if (is_string($value)) {
            return self::normalize($value);
        }
        if (is_float($value)) {
            // JSON already decoded a number. Format at storage scale, then trim; do not calculate with it.
            $formatted = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');

            return self::normalize($formatted === '' ? '0' : $formatted);
        }

        throw new InvalidArgumentException('Quantity must be a non-negative decimal string.');
    }

    public static function fromDb(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        return self::trimScale(self::normalize((string) $raw), self::SCALE);
    }

    /** Legacy decimal(12,2) can store at most 10 integer digits and 2 fractional digits. */
    public static function fitsLegacyProjection(string $exact): bool
    {
        $exact = self::normalize($exact);
        [$whole, $frac] = array_pad(explode('.', $exact, 2), 2, '');
        if (strlen($whole) > 10) {
            return false;
        }

        return strlen(rtrim($frac, '0')) <= 2;
    }

    public static function isZero(string $value): bool
    {
        return self::compare($value, '0') === 0;
    }

    public static function isNegative(string $value): bool
    {
        return str_starts_with(self::signed($value), '-');
    }

    public static function trimScale(string $value, int $scale): string
    {
        $value = self::normalize($value);
        if ($scale === 0) {
            return explode('.', $value, 2)[0];
        }
        $padded = self::pad($value, $scale);
        $trimmed = rtrim(rtrim($padded, '0'), '.');

        return $trimmed === '' ? '0' : $trimmed;
    }

    public static function divExact(string $left, string $right, int $scale): string
    {
        $right = self::normalize($right);
        if (self::isZero($right)) {
            throw new InvalidArgumentException('Cannot divide by zero.');
        }
        $quotient = bcdiv(self::normalize($left), $right, self::WORK_SCALE);
        if (! self::exactAtScale($quotient, $scale)) {
            throw new InvalidArgumentException('Quotient is not exact at the destination scale.');
        }
        $result = self::trimScale($quotient, $scale);
        self::assertFits($result);

        return $result;
    }

    public static function ceilCount(string $raw): string
    {
        $value = self::normalize($raw);
        $whole = explode('.', $value, 2)[0];
        $frac = explode('.', $value, 2)[1] ?? '';
        if ($frac === '' || rtrim($frac, '0') === '') {
            return $whole === '' ? '0' : $whole;
        }

        return bcadd($whole === '' ? '0' : $whole, '1', 0);
    }

    public static function fractionalCount(string $raw): bool
    {
        $raw = trim((string) $raw);
        if ($raw === '' || ! is_numeric($raw)) {
            return false;
        }
        $normalized = self::normalize(str_replace(',', '.', $raw));

        return str_contains($normalized, '.') && rtrim(explode('.', $normalized, 2)[1], '0') !== '';
    }

    private static function exactAtScale(string $value, int $scale): bool
    {
        $value = self::normalize($value);
        $frac = explode('.', $value, 2)[1] ?? '';
        if (strlen($frac) <= $scale) {
            return true;
        }

        return rtrim(substr($frac, $scale), '0') === '';
    }

    private static function integerPartFits(string $value): bool
    {
        $whole = explode('.', ltrim($value, '+'), 2)[0];
        $whole = ltrim($whole, '0');

        return strlen($whole === '' ? '0' : $whole) <= self::MAX_INTEGER_DIGITS;
    }

    private static function pad(string $value, int $scale): string
    {
        return bcadd(self::normalize($value), '0', $scale);
    }
}
