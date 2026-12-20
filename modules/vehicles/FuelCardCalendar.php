<?php

namespace Modules\Vehicles;

use Carbon\CarbonImmutable;

/**
 * Monthly fuel-card billing periods. Start day 1–31 clamps to the last valid day of a short month
 * and returns to the configured day in longer months, so February never causes permanent drift.
 */
final class FuelCardCalendar
{
    public static function clampDay(int $year, int $month, int $startDay): int
    {
        $startDay = max(1, min(31, $startDay));
        $last = CarbonImmutable::create($year, $month, 1)->daysInMonth;

        return min($startDay, $last);
    }

    public static function canonicalStart(int $year, int $month, int $startDay): CarbonImmutable
    {
        return CarbonImmutable::create($year, $month, self::clampDay($year, $month, $startDay))->startOfDay();
    }

    public static function isCanonicalStart(CarbonImmutable $date, int $startDay): bool
    {
        $date = $date->startOfDay();

        return $date->toDateString() === self::canonicalStart($date->year, $date->month, $startDay)->toDateString();
    }

    /** First canonical start strictly after $after. */
    public static function canonicalStartAfter(CarbonImmutable $after, int $startDay): CarbonImmutable
    {
        $after = $after->startOfDay();
        $cursor = $after->startOfMonth();
        for ($i = 0; $i < 4; $i++) {
            $candidate = self::canonicalStart($cursor->year, $cursor->month, $startDay);
            if ($candidate->gt($after)) {
                return $candidate;
            }
            $cursor = $cursor->addMonthNoOverflow()->startOfMonth();
        }

        throw new \RuntimeException('Could not resolve the next billing start');
    }

    /**
     * Period containing $date under a stable start-day rule.
     *
     * @return array{0:string,1:string} starts_on, ends_on
     */
    public static function containing(string $date, int $startDay): array
    {
        $day = CarbonImmutable::parse($date)->startOfDay();
        $thisMonth = self::canonicalStart($day->year, $day->month, $startDay);
        if ($day->gte($thisMonth)) {
            $start = $thisMonth;
        } else {
            $prev = $day->subMonthNoOverflow();
            $start = self::canonicalStart($prev->year, $prev->month, $startDay);
        }
        $end = self::canonicalStartAfter($start, $startDay)->subDay();

        return [$start->toDateString(), $end->toDateString()];
    }

    /**
     * The period that begins the day after $previousEnd. A billing-day change may make this a
     * short bridge period; the next canonical start still follows, with no gap or overlap.
     *
     * @return array{0:string,1:string}
     */
    public static function following(string $previousEnd, int $startDay): array
    {
        $start = CarbonImmutable::parse($previousEnd)->startOfDay()->addDay();
        $end = self::canonicalStartAfter($start, $startDay)->subDay();

        return [$start->toDateString(), $end->toDateString()];
    }
}
