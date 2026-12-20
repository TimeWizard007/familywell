<?php

namespace Modules\Vehicles;

/**
 * Independent money/volume rollover. Unused allowance may carry into the next period, capped at
 * one additional base limit. Overspend never becomes a negative carry. A null base means that
 * axis has no limit, so rollover is zero.
 */
final class FuelCardRollover
{
    public static function available(?int $base, int $rolloverIn): ?int
    {
        if ($base === null) {
            return null;
        }

        return $base + $rolloverIn;
    }

    public static function unused(?int $available, int $used): int
    {
        if ($available === null) {
            return 0;
        }

        return max(0, $available - $used);
    }

    public static function overspend(?int $available, int $used): int
    {
        if ($available === null) {
            return 0;
        }

        return max(0, $used - $available);
    }

    public static function carry(?int $base, int $rolloverIn, int $used, bool $enabled): int
    {
        if (! $enabled || $base === null) {
            return 0;
        }

        $unused = self::unused(self::available($base, $rolloverIn), $used);

        return min($unused, $base);
    }
}
