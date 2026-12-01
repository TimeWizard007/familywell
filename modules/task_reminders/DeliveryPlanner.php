<?php

namespace Modules\TaskReminders;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Tasks\Task;

/**
 * FW-003 P2: compute and upsert delivery ledger rows for a rule's current occurrence.
 * Does not send notifications. Fire times stored as UTC.
 */
final class DeliveryPlanner
{
    /**
     * Ensure pending/sent ledger rows exist for the current occurrence; cancel pending for others.
     *
     * @param  array{date: Carbon, time: ?string}  $due
     */
    public static function sync(ReminderRule $rule, Task $task, array $due, int $sendHour, string $timezone, CarbonImmutable $nowUtc): string
    {
        $occurrenceKey = ReminderRule::occurrenceKey($due['date'], $due['time']);
        $dueInstant = self::dueInstant($due['date'], $due['time'], $sendHour, $timezone);

        // Drop pending work for a previous occurrence (due moved / recurring roll),
        // including per-user snooze wakes so superseded occurrences cannot still buzz.
        ReminderDelivery::withoutGlobalScopes()
            ->where('rule_id', $rule->id)
            ->where('occurrence_key', '!=', $occurrenceKey)
            ->where('status', ReminderDelivery::STATUS_PENDING)
            ->update(['status' => ReminderDelivery::STATUS_CANCELLED, 'updated_at' => now()]);

        ReminderSnooze::clearStaleForTask((int) $task->id, $occurrenceKey);

        $slots = self::slots($rule, $task, $dueInstant, $occurrenceKey);
        $wanted = [];

        foreach ($slots as $slot) {
            self::ensureSlot($rule, $task, $occurrenceKey, $slot['series'], $slot['seq'], $slot['fire_at'], null);
            $wanted[] = $slot['series'].'|'.$slot['seq'];
        }

        // Drop pending shared slots no longer in the plan (offset/due/overdue config changed).
        $orphans = ReminderDelivery::withoutGlobalScopes()
            ->where('rule_id', $rule->id)
            ->where('occurrence_key', $occurrenceKey)
            ->whereNull('user_id')
            ->where('status', ReminderDelivery::STATUS_PENDING)
            ->get();
        foreach ($orphans as $orphan) {
            if (! in_array($orphan->series.'|'.$orphan->seq, $wanted, true)) {
                $orphan->forceFill(['status' => ReminderDelivery::STATUS_CANCELLED])->save();
            }
        }

        // Snooze wakes: materialise when until_at has been reached or is imminent (same tick).
        self::syncSnoozeWakes($rule, $task, $occurrenceKey, $nowUtc);

        return $occurrenceKey;
    }

    /**
     * @return list<array{series: string, seq: int, fire_at: CarbonImmutable}>
     */
    public static function slots(ReminderRule $rule, Task $task, CarbonImmutable $dueInstant, string $occurrenceKey): array
    {
        $slots = [];
        $offset = max(0, (int) $rule->offset_minutes);
        $notifyAtDue = (bool) $rule->notify_at_due;
        $repeatMax = max(1, min(ReminderRule::MAX_REPEAT_COUNT, (int) ($rule->repeat_max ?? 1)));
        $repeatEvery = $rule->repeat_every_minutes !== null ? (int) $rule->repeat_every_minutes : null;

        // Pre-due series: only when there is a positive initial offset (offset 0 + notify_at_due → due series only).
        if ($offset > 0) {
            $count = $repeatEvery ? $repeatMax : 1;
            for ($n = 0; $n < $count; $n++) {
                $fire = $dueInstant->subMinutes($offset)->addMinutes($n * (int) ($repeatEvery ?? 0));
                // Strictly before due; equal-to-due coalesces into the due series.
                if ($fire->gte($dueInstant)) {
                    continue;
                }
                $slots[] = ['series' => ReminderDelivery::SERIES_PRE, 'seq' => $n, 'fire_at' => $fire];
            }
        }

        if ($notifyAtDue) {
            $slots[] = ['series' => ReminderDelivery::SERIES_DUE, 'seq' => 0, 'fire_at' => $dueInstant];
        }

        // Overdue only while the current occurrence is still open.
        $overdueEvery = $rule->overdue_every_minutes !== null ? (int) $rule->overdue_every_minutes : null;
        $overdueMax = max(0, min(ReminderRule::MAX_REPEAT_COUNT, (int) ($rule->overdue_max ?? 0)));
        if (! $task->done && $overdueEvery && $overdueEvery > 0 && $overdueMax > 0) {
            for ($n = 0; $n < $overdueMax; $n++) {
                $fire = $dueInstant->addMinutes(($n + 1) * $overdueEvery);
                $slots[] = ['series' => ReminderDelivery::SERIES_OVERDUE, 'seq' => $n, 'fire_at' => $fire];
            }
        }

        return $slots;
    }

    public static function dueInstant(Carbon $dueDate, ?string $dueTime, int $sendHour, string $timezone): CarbonImmutable
    {
        return ReminderRule::fireAt($dueDate, $dueTime, 0, $sendHour, $timezone)->utc();
    }

    private static function ensureSlot(
        ReminderRule $rule,
        Task $task,
        string $occurrenceKey,
        string $series,
        int $seq,
        CarbonImmutable $fireAtUtc,
        ?int $userId,
    ): ReminderDelivery {
        $key = ReminderDelivery::makeKey((int) $task->id, $occurrenceKey, $series, $seq, $userId);
        $existing = ReminderDelivery::withoutGlobalScopes()->where('delivery_key', $key)->first();
        if ($existing) {
            // Rematerialise cancelled slots (config edit, reopen, orphan toggle) with the new fire_at.
            // Never revive sent/skipped — those identities must not re-buzz for this occurrence.
            if ($existing->status === ReminderDelivery::STATUS_PENDING
                || $existing->status === ReminderDelivery::STATUS_CANCELLED) {
                $existing->forceFill([
                    'status' => ReminderDelivery::STATUS_PENDING,
                    'fire_at' => $fireAtUtc,
                    'sent_at' => null,
                ])->save();
            }

            return $existing;
        }

        return ReminderDelivery::withoutGlobalScopes()->create([
            'family_id' => $rule->family_id,
            'task_id' => $task->id,
            'rule_id' => $rule->id,
            'occurrence_key' => $occurrenceKey,
            'series' => $series,
            'seq' => $seq,
            'user_id' => $userId,
            'delivery_key' => $key,
            'fire_at' => $fireAtUtc,
            'status' => ReminderDelivery::STATUS_PENDING,
        ]);
    }

    private static function syncSnoozeWakes(ReminderRule $rule, Task $task, string $occurrenceKey, CarbonImmutable $nowUtc): void
    {
        $snoozes = ReminderSnooze::withoutGlobalScopes()
            ->where('task_id', $task->id)
            ->where('occurrence_key', $occurrenceKey)
            ->where('until_at', '<=', $nowUtc)
            ->get();

        foreach ($snoozes as $snooze) {
            $userId = (int) $snooze->user_id;
            $fireAt = CarbonImmutable::parse($snooze->until_at)->utc();

            // Missed the catch-up window entirely (outage / module off / failed push past 24h):
            // drop the snooze — do not invent a new skipped wake every minute (seq runaway).
            if (! ReminderRule::isDue($fireAt, $nowUtc)) {
                ReminderSnooze::clearFor((int) $task->id, $userId, $occurrenceKey);

                continue;
            }

            // Reuse a pending wake for this user; if the last wake already finished, allocate a new seq
            // (never revive sent — preserves migration safety for shared slots and prior snooze wakes).
            $pending = ReminderDelivery::withoutGlobalScopes()
                ->where('rule_id', $rule->id)
                ->where('occurrence_key', $occurrenceKey)
                ->where('series', ReminderDelivery::SERIES_SNOOZE)
                ->where('user_id', $userId)
                ->where('status', ReminderDelivery::STATUS_PENDING)
                ->first();

            if ($pending) {
                $pending->forceFill(['fire_at' => $fireAt])->save();
                $wake = $pending;
            } else {
                $nextSeq = (int) ReminderDelivery::withoutGlobalScopes()
                    ->where('rule_id', $rule->id)
                    ->where('occurrence_key', $occurrenceKey)
                    ->where('series', ReminderDelivery::SERIES_SNOOZE)
                    ->where('user_id', $userId)
                    ->max('seq');
                $seq = ReminderDelivery::withoutGlobalScopes()
                    ->where('rule_id', $rule->id)
                    ->where('occurrence_key', $occurrenceKey)
                    ->where('series', ReminderDelivery::SERIES_SNOOZE)
                    ->where('user_id', $userId)
                    ->exists() ? $nextSeq + 1 : 0;
                $wake = self::ensureSlot(
                    $rule,
                    $task,
                    $occurrenceKey,
                    ReminderDelivery::SERIES_SNOOZE,
                    $seq,
                    $fireAt,
                    $userId,
                );
            }

            if ((int) $snooze->wake_delivery_id !== (int) $wake->id) {
                $snooze->forceFill(['wake_delivery_id' => $wake->id])->save();
            }
        }
    }

    /** Cancel all pending shared deliveries for a rule (completed / deleted / no due). */
    public static function cancelPendingForRule(int $ruleId): void
    {
        ReminderDelivery::withoutGlobalScopes()
            ->where('rule_id', $ruleId)
            ->where('status', ReminderDelivery::STATUS_PENDING)
            ->update(['status' => ReminderDelivery::STATUS_CANCELLED, 'updated_at' => now()]);
    }

    /**
     * Among deliveries that share a recipient scope + fire minute, keep the highest-rank series
     * (snooze > due > pre > overdue) and return the losers for the tick to mark skipped.
     *
     * @param  Collection<int, ReminderDelivery>  $deliveries
     * @return array{0: Collection<int, ReminderDelivery>, 1: Collection<int, ReminderDelivery>}  [winners, losers]
     */
    public static function partitionOverlapping(Collection $deliveries): array
    {
        $rank = [
            ReminderDelivery::SERIES_SNOOZE => 4,
            ReminderDelivery::SERIES_DUE => 3,
            ReminderDelivery::SERIES_PRE => 2,
            ReminderDelivery::SERIES_OVERDUE => 1,
        ];
        $winners = collect();
        $losers = collect();
        $groups = $deliveries->groupBy(function (ReminderDelivery $d) {
            $ts = CarbonImmutable::parse($d->fire_at)->utc()->format('Y-m-d\TH:i');

            return ($d->user_id ?? 'shared').'|'.$ts;
        });
        foreach ($groups as $group) {
            if ($group->count() === 1) {
                $winners->push($group->first());

                continue;
            }
            $winner = $group->sortByDesc(fn (ReminderDelivery $d) => $rank[$d->series] ?? 0)->first();
            foreach ($group as $d) {
                if ((int) $d->id === (int) $winner->id) {
                    $winners->push($d);
                } else {
                    $losers->push($d);
                }
            }
        }

        return [$winners->values(), $losers->values()];
    }

    /**
     * Latest-only catch-up within the 24h window, per series (+ per user for snooze).
     *
     * @param  Collection<int, ReminderDelivery>  $deliveries
     * @return array{0: Collection<int, ReminderDelivery>, 1: Collection<int, ReminderDelivery>}  [keep, skip]
     */
    public static function partitionCatchUp(Collection $deliveries, CarbonImmutable $nowUtc): array
    {
        $keep = collect();
        $skip = collect();
        $groups = $deliveries->groupBy(fn (ReminderDelivery $d) => $d->series.'|'.($d->user_id ?? 'shared'));

        foreach ($groups as $group) {
            $inWindow = $group->filter(function (ReminderDelivery $d) use ($nowUtc) {
                $fire = CarbonImmutable::parse($d->fire_at)->utc();

                return ReminderRule::isDue($fire, $nowUtc);
            });
            foreach ($group as $d) {
                if (! $inWindow->contains(fn (ReminderDelivery $x) => (int) $x->id === (int) $d->id)) {
                    $skip->push($d);
                }
            }
            if ($inWindow->isEmpty()) {
                continue;
            }
            $latest = $inWindow->sortByDesc(
                fn (ReminderDelivery $d) => CarbonImmutable::parse($d->fire_at)->getTimestamp()
            )->first();
            foreach ($inWindow as $d) {
                if ((int) $d->id === (int) $latest->id) {
                    $keep->push($d);
                } else {
                    $skip->push($d);
                }
            }
        }

        return [$keep->values(), $skip->values()];
    }
}
