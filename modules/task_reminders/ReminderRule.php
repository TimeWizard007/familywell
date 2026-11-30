<?php

namespace Modules\TaskReminders;

use App\Support\Tenancy\BelongsToFamily;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Tasks\Task;

/**
 * One optional reminder per list task. Hang off the task primitive by FK (cascade on delete);
 * the tasks module knows nothing about it. Scheduler / delivery are P3 — this row is the config
 * + durable occurrence ledger (`reminded_for` / `last_sent_at`).
 *
 * Decisions (recurring / dedup / auth / DST / delivery): see TaskRemindersServiceProvider
 * and private familywell-ops FW-002 notes (P2–P4).
 */
class ReminderRule extends Model
{
    use BelongsToFamily;

    protected $table = 'task_reminders_rules';

    protected $fillable = ['task_id', 'offset_minutes', 'reminded_for', 'last_sent_at', 'family_id'];

    protected $casts = [
        'offset_minutes' => 'integer',
        'last_sent_at' => 'datetime',
    ];

    /** UI + MCP presets (minutes before due). Custom allowed up to MAX_OFFSET. */
    public const PRESETS = [0, 5, 15, 30, 60, 120, 1440, 10080];

    /** 30 days in minutes. */
    public const MAX_OFFSET = 43200;

    /** P3 catch-up: deliver at most this many hours after fire_at. */
    public const CATCH_UP_HOURS = 24;

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    public static function validOffset(mixed $minutes): bool
    {
        if (is_bool($minutes) || ! is_numeric($minutes) || (is_string($minutes) && ! preg_match('/^\d+$/', $minutes))) {
            return false;
        }
        $n = (int) $minutes;

        return $n >= 0 && $n <= self::MAX_OFFSET;
    }

    /**
     * Occurrence identity for the ledger (P3 claim key).
     * Timed: Y-m-d\TH:i of the effective due. Date-only: Y-m-d (anchor hour is not part of the key).
     */
    public static function occurrenceKey(Carbon $dueDate, ?string $dueTime): string
    {
        $day = $dueDate->toDateString();

        return $dueTime ? $day.'T'.substr($dueTime, 0, 5) : $day;
    }

    /**
     * Effective upcoming due for reminder math (P3). Reuses recurring_todos next_occurrence when the
     * current occurrence is done; does not change recurring_todos behaviour.
     *
     * @return array{date: Carbon, time: ?string}|null
     */
    public static function effectiveDue(Task $task): ?array
    {
        if (! $task->task_list_id) {
            return null;
        }

        $time = $task->due_time ? substr((string) $task->due_time, 0, 5) : null;

        if (! $task->done) {
            if (! $task->due_date) {
                return null;
            }

            return ['date' => $task->due_date->copy(), 'time' => $time];
        }

        // Done + recurring: remind against the next occurrence before the tick rolls due_date.
        // withoutGlobalScopes: P3's console tick has no CurrentFamily; BelongsToFamily would hide the row.
        if (class_exists(\Modules\RecurringTodos\RecurringRule::class)) {
            $next = \Modules\RecurringTodos\RecurringRule::withoutGlobalScopes()
                ->where('task_id', $task->id)
                ->value('next_occurrence');
            if ($next) {
                return ['date' => Carbon::parse($next)->startOfDay(), 'time' => $time];
            }
        }

        return null;
    }

    /**
     * Ledger key for the task's effective upcoming due (P3 claim identity). Null when nothing to remind.
     * After recurring-todos:tick rolls due_date onto a next_occurrence that was already reminded, this
     * returns the same key — so the tick must not re-arm a pre-occurrence reminder.
     */
    public static function effectiveOccurrenceKey(Task $task): ?string
    {
        $due = self::effectiveDue($task);

        return $due ? self::occurrenceKey($due['date'], $due['time']) : null;
    }

    /**
     * Family-local instant when the reminder should fire (due instant minus offset).
     * Date-only dues use $sendHour (family setting, default 9) as the due clock time.
     */
    public static function fireAt(
        Carbon|CarbonImmutable $dueDate,
        ?string $dueTime,
        int $offsetMinutes,
        int $sendHour,
        string $timezone,
    ): CarbonImmutable {
        $day = $dueDate->toDateString();
        $due = $dueTime
            ? CarbonImmutable::parse($day.' '.substr($dueTime, 0, 5), $timezone)
            : CarbonImmutable::parse($day, $timezone)->setTime(max(0, min(23, $sendHour)), 0);

        return $due->subMinutes(max(0, $offsetMinutes));
    }

    /** True when family-local $now is in [fireAt, fireAt + CATCH_UP_HOURS]. */
    public static function isDue(CarbonImmutable $fireAt, CarbonImmutable $now): bool
    {
        if ($now->lt($fireAt)) {
            return false;
        }

        return $now->lte($fireAt->addHours(self::CATCH_UP_HOURS));
    }
}
