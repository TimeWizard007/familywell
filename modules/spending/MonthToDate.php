<?php

namespace Modules\Spending;

use App\Support\Tenancy\FamilyClock;
use Illuminate\Support\Collection;

// The "this month" figure: month-to-date spend across the viewer's visible, non-archived lists, rolled up
// into one display currency exactly like analytics(period=mtd). Shared by the Spending overview widget
// and the dashboard's Spending card (registered in SpendingServiceProvider) so the two numbers agree.
class MonthToDate
{
    /**
     * Active lists the viewer can see, as id => base currency. Family-visibility lists are visible to any
     * member (the BelongsToFamily scope limits to the current family); invited/private ones need a share.
     *
     * @return Collection<int, string>
     */
    public static function visibleEventCurrencies(int $userId): Collection
    {
        return SpendEvent::query()
            ->with(['shareSetting', 'shares'])
            ->whereNull('archived_at')
            ->get()
            ->filter(fn (SpendEvent $e) => $e->visibility() === 'family' || $e->shares->contains('user_id', $userId))
            ->pluck('currency', 'id');
    }

    // The family's default currency, else the most common base currency across the lists, else EUR.
    public static function displayCurrencyFor(Collection $eventCcy): string
    {
        return SpendSetting::defaultCurrency()
            ?: ($eventCcy->countBy()->sortDesc()->keys()->first() ?? Currencies::FALLBACK);
    }

    /**
     * Month-to-date total in $currency (display cents). Each stored base amount is converted once with
     * Fx::convert and those integers are summed, so this matches the sum of the category rows and the
     * sum of the individual rows. Summing a list first and converting once can differ by a cent.
     *
     * @param  Collection<int, string>  $eventCcy  id => base currency
     */
    public static function total(Collection $eventCcy, string $currency): int
    {
        return self::rollup($eventCcy, $currency)['total'];
    }

    /**
     * One pass over every expense that counts in this month. Category amounts sum to total.
     *
     * @param  Collection<int, string>  $eventCcy  id => base currency
     * @return array{total: int, count: int, byCategory: list<array{key: string, amount: int, count: int}>, byShop: array<string, int>}
     */
    public static function rollup(Collection $eventCcy, string $currency): array
    {
        $byCategory = [];
        $byShop = [];
        $total = 0;
        foreach (self::monthSpends($eventCcy) as $row) {
            $cents = Fx::convert((int) $row->base_amount, (string) $eventCcy[$row->spend_event_id], $currency);
            $total += $cents;
            $key = (string) $row->category;
            $byCategory[$key]['amount'] = ($byCategory[$key]['amount'] ?? 0) + $cents;
            $byCategory[$key]['count'] = ($byCategory[$key]['count'] ?? 0) + 1;
            if ($row->store) {
                $byShop[$row->store] = ($byShop[$row->store] ?? 0) + $cents;
            }
        }
        $groups = [];
        foreach ($byCategory as $key => $row) {
            $groups[] = ['key' => $key, 'amount' => $row['amount'], 'count' => $row['count']];
        }

        return ['total' => $total, 'count' => array_sum(array_column($groups, 'count')), 'byCategory' => $groups, 'byShop' => $byShop];
    }

    /**
     * The expenses behind rollup(). Callers that need several figures should use rollup() once.
     *
     * @param  Collection<int, string>  $eventCcy
     */
    public static function monthSpends(Collection $eventCcy): Collection
    {
        if ($eventCcy->isEmpty()) {
            return collect();
        }

        return Spend::query()
            ->whereIn('spend_event_id', $eventCcy->keys())
            ->countsInMonthly()
            ->whereBetween('spent_at', self::bounds())
            ->get(['id', 'spend_event_id', 'category', 'store', 'base_amount', 'spent_at']);
    }

    /**
     * Month-to-date total PER SHOP in $currency (display cents), same lists/bounds/rounding as total(). Feeds
     * the "This month at Lidl: …" hint on the add-expense forms: the client looks up whatever shop is in
     * the form, so the hint recomputes as the shop changes without a round-trip. Only shops with a store
     * set are keyed (no-store spends have nothing to hint about). Amounts are the ALREADY-recorded spends,
     * so the expense being typed is never counted.
     *
     * @param  Collection<int, string>  $eventCcy  id => base currency
     * @return array<string, int> shop name => display cents
     */
    public static function byShop(Collection $eventCcy, string $currency): array
    {
        if ($eventCcy->isEmpty()) {
            return [];
        }

        return self::rollup($eventCcy, $currency)['byShop'];
    }

    /**
     * Home's spending card: how many expenses this month and the month-to-date split by week (Monday-start
     * weeks touching this month, up to the current one; display cents, same lists/bounds/rounding as total()).
     * The last entry is "this week".
     *
     * ponytail: fetches the month's rows instead of a SQL GROUP BY week, because week truncation differs between
     * sqlite (tests) and pgsql; a family's month is a few hundred rows at most. Move to SQL if that ever grows.
     *
     * @param  Collection<int, string>  $eventCcy  id => base currency
     * @return array{count: int, weeks: list<int>}
     */
    public static function weeks(Collection $eventCcy, string $currency): array
    {
        $today = FamilyClock::date();
        $first = $today->copy()->startOfMonth()->startOfWeek();
        $weeks = array_fill(0, (int) $first->diffInWeeks($today->copy()->startOfWeek()) + 1, 0);
        if ($eventCcy->isEmpty()) {
            return ['count' => 0, 'weeks' => $weeks];
        }
        $rows = self::monthSpends($eventCcy);

        foreach ($rows as $r) {
            $i = (int) $first->diffInWeeks($r->spent_at->copy()->startOfWeek());
            $weeks[$i] += Fx::convert((int) $r->base_amount, (string) $eventCcy[$r->spend_event_id], $currency);
        }

        return ['count' => $rows->count(), 'weeks' => $weeks];
    }

    /**
     * This month so far: the 1st .. end of today, by the FAMILY's calendar (FamilyClock), so the card turns over at
     * their midnight, not UTC's. spent_at may carry a time, hence end of day.
     *
     * @return array{0: string, 1: string}
     */
    public static function bounds(): array
    {
        $today = FamilyClock::date();

        return [$today->copy()->startOfMonth()->toDateString(), $today->copy()->endOfDay()->toDateTimeString()];
    }
}
