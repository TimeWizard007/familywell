<?php

namespace Modules\Inventory;

use App\Support\Tenancy\FamilyClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Warranty calendar status on family-local dates.
 *
 * Unknown: no expiry date. The household owns the asset; warranty was never recorded.
 * Upcoming: start date is after today, even if expiry is later.
 * Active: today is on or before the expiry date, and start is unknown or already reached.
 * Expiring: active or upcoming, and the expiry date is today through today+30 inclusive.
 * Expired: the family-local day after the expiry date. The expiry day itself is still covered.
 *
 * Warranty expiry never changes stock or possession.
 */
final class InventoryWarranty
{
    public const EXPIRING_DAYS = 30;

    public static function status(?string $startsOn, ?string $expiresOn, ?int $familyId = null): string
    {
        if ($expiresOn === null || $expiresOn === '') {
            return 'unknown';
        }
        $today = FamilyClock::today($familyId);
        if ($startsOn && $startsOn > $today) {
            return $expiresOn < $today ? 'expired' : 'upcoming';
        }
        if ($today > $expiresOn) {
            return 'expired';
        }
        $limit = CarbonImmutable::parse($today)->addDays(self::EXPIRING_DAYS)->toDateString();
        if ($expiresOn <= $limit) {
            return 'expiring';
        }

        return 'active';
    }

    /**
     * Apply the accepted warranty status to an asset query so lists can paginate in SQL.
     *
     * @param  Builder<InventoryAsset>  $query
     */
    public static function constrain(Builder $query, ?string $status, ?int $familyId = null): void
    {
        if (! $status || in_array($status, ['all', 'none'], true)) {
            return;
        }
        $today = FamilyClock::today($familyId);
        $soon = CarbonImmutable::parse($today)->addDays(self::EXPIRING_DAYS)->toDateString();
        if ($status === 'unknown') {
            $query->whereNull('warranty_expires_on');

            return;
        }
        $query->whereNotNull('warranty_expires_on');
        if ($status === 'expired') {
            $query->whereDate('warranty_expires_on', '<', $today);

            return;
        }
        if ($status === 'upcoming') {
            $query->whereDate('warranty_starts_on', '>', $today)->whereDate('warranty_expires_on', '>=', $today);

            return;
        }
        $started = fn (Builder $inner) => $inner->whereNull('warranty_starts_on')->orWhereDate('warranty_starts_on', '<=', $today);
        if ($status === 'expiring') {
            $query->whereDate('warranty_expires_on', '>=', $today)
                ->whereDate('warranty_expires_on', '<=', $soon)
                ->where($started);

            return;
        }
        if ($status === 'active') {
            $query->whereDate('warranty_expires_on', '>', $soon)->where($started);
        }
    }

    public static function expiryFromDuration(string $startsOn, int $months): string
    {
        return CarbonImmutable::parse($startsOn)->addMonthsNoOverflow($months)->toDateString();
    }

    public static function progress(?string $startsOn, ?string $expiresOn, ?int $familyId = null): ?int
    {
        if (! $startsOn || ! $expiresOn || $expiresOn < $startsOn) {
            return null;
        }
        $today = FamilyClock::today($familyId);
        $start = CarbonImmutable::parse($startsOn)->startOfDay();
        $end = CarbonImmutable::parse($expiresOn)->startOfDay();
        $now = CarbonImmutable::parse($today)->startOfDay();
        $span = max(1, $start->diffInDays($end));
        if ($now->lt($start)) {
            return 0;
        }
        if ($now->gt($end)) {
            return 100;
        }

        return (int) min(100, max(0, round(($start->diffInDays($now) / $span) * 100)));
    }
}
