<?php

namespace Modules\Vehicles;

/**
 * Integer money in hundredths, matching Spending. Input is a decimal major-unit string so
 * allowance math never goes through IEEE floats.
 */
final class FuelMoney
{
    public static function toMinor(string $amount): int
    {
        $normalized = FuelVolume::normalizeDecimal($amount);
        $shifted = bcmul($normalized, '100', 4);
        $rounded = FuelVolume::roundHalfUp($shifted, 0);

        return (int) $rounded;
    }

    public static function fromMinor(int $minor): string
    {
        $sign = $minor < 0 ? '-' : '';
        $abs = abs($minor);

        return $sign.intdiv($abs, 100).'.'.str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Convert minor units with a decimal rate string; half-up to a whole hundredth. */
    public static function convertMinor(int $amountMinor, string $rate): int
    {
        $product = bcmul((string) $amountMinor, FuelVolume::normalizeDecimal($rate), 8);

        return (int) FuelVolume::roundHalfUp($product, 0);
    }
}
