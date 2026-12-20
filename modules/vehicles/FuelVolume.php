<?php

namespace Modules\Vehicles;

/**
 * Integer fuel-volume accounting in nanolitres. 1 L = 1_000_000_000 nL.
 * US gallon = 3.785411784 L exactly; imperial gallon = 4.54609 L exactly.
 * Conversion uses bcmath so US and imperial gallons never share a factor.
 */
final class FuelVolume
{
    public const UNITS = ['l', 'us_gal', 'imp_gal'];

    public const NL_PER_LITRE = '1000000000';

    public const NL_PER_US_GALLON = '3785411784';

    public const NL_PER_IMP_GALLON = '4546090000';

    public static function nlPerUnit(string $unit): string
    {
        return match ($unit) {
            'l' => self::NL_PER_LITRE,
            'us_gal' => self::NL_PER_US_GALLON,
            'imp_gal' => self::NL_PER_IMP_GALLON,
            default => throw new \InvalidArgumentException("Unknown volume unit [{$unit}]"),
        };
    }

    /** Quantity in $unit (decimal string) → integer nanolitres, half-up. */
    public static function toNanolitres(string $quantity, string $unit): int
    {
        $product = bcmul(self::normalizeDecimal($quantity), self::nlPerUnit($unit), 8);

        return (int) self::roundHalfUp($product, 0);
    }

    /** Integer nanolitres → decimal string in $unit, trimmed. */
    public static function fromNanolitres(int $nl, string $unit, int $scale = 6): string
    {
        $raw = bcdiv((string) $nl, self::nlPerUnit($unit), $scale + 2);
        $rounded = self::roundHalfUp($raw, $scale);

        return self::trimDecimal($rounded);
    }

    public static function normalizeDecimal(string $value): string
    {
        $value = trim($value);
        if ($value === '' || ! preg_match('/^-?\d+(\.\d+)?$/', $value)) {
            throw new \InvalidArgumentException("Invalid decimal [{$value}]");
        }

        return $value;
    }

    public static function roundHalfUp(string $value, int $scale): string
    {
        $factor = bcpow('10', (string) $scale, 0);
        $shifted = bcmul($value, $factor, $scale + 4);
        $increment = str_starts_with($shifted, '-') ? '-0.5' : '0.5';
        $truncated = bcadd($shifted, $increment, 0);

        return bcdiv($truncated, $factor, $scale);
    }

    public static function trimDecimal(string $value): string
    {
        if (! str_contains($value, '.')) {
            return $value;
        }

        return rtrim(rtrim($value, '0'), '.') ?: '0';
    }
}
