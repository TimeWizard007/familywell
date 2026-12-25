<?php

namespace Modules\Vehicles;

use App\Support\Tenancy\FamilyClock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opens, catches up and closes fuel-card billing periods. Snapshots are written when a period
 * is initialized. Concurrent creators collide on unique (fuel_card_id, starts_on) and reuse
 * the winner's row.
 */
final class FuelCardPeriods
{
    public static function ensureCurrent(FuelCard $card, ?string $today = null): FuelCardPeriod
    {
        $today ??= FamilyClock::today((int) $card->family_id);

        return self::ensureContaining($card, $today);
    }

    public static function ensureContaining(FuelCard $card, string $date, bool $confirmHistorical = false): FuelCardPeriod
    {
        return DB::transaction(function () use ($card, $date, $confirmHistorical) {
            $locked = FuelCard::withoutGlobalScopes()->whereKey($card->id)->lockForUpdate()->firstOrFail();

            self::closeExpired($locked, FamilyClock::today((int) $locked->family_id));

            $existing = self::periodContaining($locked, $date);
            if ($existing) {
                return $existing;
            }

            $first = FuelCardPeriod::withoutGlobalScopes()
                ->where('fuel_card_id', $locked->id)
                ->orderBy('starts_on')
                ->first();
            $last = FuelCardPeriod::withoutGlobalScopes()
                ->where('fuel_card_id', $locked->id)
                ->orderByDesc('starts_on')
                ->first();

            if (! $last) {
                [$start, $end] = FuelCardCalendar::containing($date, (int) $locked->billing_start_day);

                return self::open($locked, $start, $end, null);
            }

            if ($date < $first->starts_on->toDateString()) {
                if (! $confirmHistorical) {
                    throw ValidationException::withMessages([
                        'filled_on' => 'This fill is before the earliest known card period. Confirm the historical opening-period assumption to continue.',
                    ]);
                }

                $period = self::openHistoricalChain($locked, $date, $first);
                self::replayRollover($locked);

                return $period;
            }

            while ($last->ends_on->toDateString() < $date) {
                [$start, $end] = FuelCardCalendar::following($last->ends_on->toDateString(), (int) $locked->billing_start_day);
                $last = self::open($locked, $start, $end, $last);
            }

            return $last;
        });
    }

    /** Recompute rollover_in on every period after $fromStartsOn using frozen snapshots and current usage. */
    public static function replayRollover(FuelCard $card, ?string $fromStartsOn = null): void
    {
        DB::transaction(function () use ($card, $fromStartsOn) {
            FuelCard::withoutGlobalScopes()->whereKey($card->id)->lockForUpdate()->firstOrFail();
            $periods = FuelCardPeriod::withoutGlobalScopes()
                ->where('fuel_card_id', $card->id)
                ->orderBy('starts_on')
                ->lockForUpdate()
                ->get();

            $previous = null;
            foreach ($periods as $period) {
                if ($previous) {
                    $usage = FuelCardUsage::forPeriod($card, $previous);
                    $money = FuelCardRollover::carry(
                        $previous->money_limit_minor,
                        (int) $previous->rollover_in_money_minor,
                        $usage['moneyUsedMinor'],
                        (bool) $previous->rollover_money,
                    );
                    $volume = FuelCardRollover::carry(
                        $previous->volume_limit_nl,
                        (int) $previous->rollover_in_volume_nl,
                        $usage['volumeUsedNl'],
                        (bool) $previous->rollover_volume,
                    );
                    if ($fromStartsOn === null || $period->starts_on->toDateString() >= $fromStartsOn) {
                        $period->update([
                            'rollover_in_money_minor' => $money,
                            'rollover_in_volume_nl' => $volume,
                        ]);
                    }
                }
                $previous = $period->fresh();
            }
        });
    }

    public static function adjustCurrent(FuelCard $card, array $data, int $actorId): FuelCardAdjustment
    {
        if ($card->isArchived()) {
            throw ValidationException::withMessages(['card' => 'Archived cards cannot be adjusted.']);
        }

        return DB::transaction(function () use ($card, $data, $actorId) {
            $period = self::ensureCurrent($card);
            $period = FuelCardPeriod::withoutGlobalScopes()->whereKey($period->id)->lockForUpdate()->firstOrFail();

            $beforeMoney = $period->money_limit_minor;
            $beforeVolume = $period->volume_limit_nl;
            $afterMoney = array_key_exists('money_limit_minor', $data) ? $data['money_limit_minor'] : $beforeMoney;
            $afterVolume = array_key_exists('volume_limit_nl', $data) ? $data['volume_limit_nl'] : $beforeVolume;

            $period->update([
                'money_limit_minor' => $afterMoney,
                'volume_limit_nl' => $afterVolume,
            ]);

            return FuelCardAdjustment::create([
                'family_id' => $card->family_id,
                'fuel_card_id' => $card->id,
                'period_id' => $period->id,
                'actor_id' => $actorId,
                'money_limit_minor_before' => $beforeMoney,
                'money_limit_minor_after' => $afterMoney,
                'volume_limit_nl_before' => $beforeVolume,
                'volume_limit_nl_after' => $afterVolume,
                'reason' => $data['reason'] ?? null,
            ]);
        });
    }

    private static function closeExpired(FuelCard $card, string $asOf): void
    {
        FuelCardPeriod::withoutGlobalScopes()
            ->where('fuel_card_id', $card->id)
            ->whereNull('closed_at')
            ->where('ends_on', '<', $asOf)
            ->update(['closed_at' => now()]);
    }

    private static function periodContaining(FuelCard $card, string $date): ?FuelCardPeriod
    {
        return FuelCardPeriod::withoutGlobalScopes()
            ->where('fuel_card_id', $card->id)
            ->where('starts_on', '<=', $date)
            ->where('ends_on', '>=', $date)
            ->first();
    }

    private static function openHistoricalChain(FuelCard $card, string $date, FuelCardPeriod $first): FuelCardPeriod
    {
        [$start, $end] = FuelCardCalendar::containing($date, (int) $card->billing_start_day);
        if ($end >= $first->starts_on->toDateString()) {
            $end = $first->starts_on->copy()->subDay()->toDateString();
        }
        $last = self::open($card, $start, $end, null);

        $guard = 0;
        while ($last->ends_on->copy()->addDay()->toDateString() < $first->starts_on->toDateString() && $guard++ < 240) {
            [$start, $end] = FuelCardCalendar::following($last->ends_on->toDateString(), (int) $card->billing_start_day);
            if ($end >= $first->starts_on->toDateString()) {
                $end = $first->starts_on->copy()->subDay()->toDateString();
            }
            $last = self::open($card, $start, $end, $last);
        }

        return self::periodContaining($card, $date) ?? $last;
    }

    private static function open(FuelCard $card, string $start, string $end, ?FuelCardPeriod $previous): FuelCardPeriod
    {
        $rolloverMoney = 0;
        $rolloverVolume = 0;
        if ($previous) {
            $usage = FuelCardUsage::forPeriod($card, $previous);
            $rolloverMoney = FuelCardRollover::carry(
                $previous->money_limit_minor,
                (int) $previous->rollover_in_money_minor,
                $usage['moneyUsedMinor'],
                (bool) $previous->rollover_money,
            );
            $rolloverVolume = FuelCardRollover::carry(
                $previous->volume_limit_nl,
                (int) $previous->rollover_in_volume_nl,
                $usage['volumeUsedNl'],
                (bool) $previous->rollover_volume,
            );
            if ($previous->closed_at === null) {
                $previous->update(['closed_at' => now()]);
            }
        }

        try {
            return DB::transaction(fn () => FuelCardPeriod::withoutGlobalScopes()->create([
                'family_id' => $card->family_id,
                'fuel_card_id' => $card->id,
                'starts_on' => $start,
                'ends_on' => $end,
                ...$card->snapshotConfig(),
                'rollover_in_money_minor' => $rolloverMoney,
                'rollover_in_volume_nl' => $rolloverVolume,
            ]));
        } catch (QueryException $e) {
            $existing = FuelCardPeriod::withoutGlobalScopes()
                ->where('fuel_card_id', $card->id)
                ->where('starts_on', $start)
                ->first();
            if ($existing) {
                return $existing;
            }
            throw $e;
        }
    }
}
