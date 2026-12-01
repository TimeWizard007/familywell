<?php

namespace Modules\TaskReminders;

use App\Support\Tenancy\BelongsToFamily;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Tasks\Task;

/**
 * One reminder configuration per list task. Hang off the task primitive by FK (cascade on delete).
 *
 * FW-002: offset_minutes + reminded_for / last_sent_at (mirrored after P2 sends for observability).
 * FW-003: repeat / notify_at_due / overdue config; delivery ledger is ReminderDelivery (+ recipient states).
 *
 * Decisions: familywell-ops FW-002 notes + FW-003-DESIGN.md §17.
 */
class ReminderRule extends Model
{
    use BelongsToFamily;

    protected $table = 'task_reminders_rules';

    protected $fillable = [
        'task_id',
        'offset_minutes',
        'repeat_every_minutes',
        'repeat_max',
        'notify_at_due',
        'overdue_every_minutes',
        'overdue_max',
        'reminded_for',
        'last_sent_at',
        'family_id',
    ];

    protected $attributes = [
        'repeat_max' => 1,
        'notify_at_due' => false,
        'overdue_max' => 0,
    ];

    protected $casts = [
        'offset_minutes' => 'integer',
        'repeat_every_minutes' => 'integer',
        'repeat_max' => 'integer',
        'notify_at_due' => 'boolean',
        'overdue_every_minutes' => 'integer',
        'overdue_max' => 'integer',
        'last_sent_at' => 'datetime',
    ];

    /** UI + MCP presets (minutes before due). Custom allowed up to MAX_OFFSET. */
    public const PRESETS = [0, 5, 15, 30, 60, 120, 1440, 10080];

    /** 30 days in minutes. */
    public const MAX_OFFSET = 43200;

    /** Cap on pre-due or overdue repeat counts (inclusive of the first). */
    public const MAX_REPEAT_COUNT = 20;

    /** Max minutes between repeats (7 days). */
    public const MAX_REPEAT_EVERY = 10080;

    /** P3 catch-up: deliver at most this many hours after fire_at. */
    public const CATCH_UP_HOURS = 24;

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(ReminderDelivery::class, 'rule_id');
    }

    public static function validOffset(mixed $minutes): bool
    {
        if (is_bool($minutes) || ! is_numeric($minutes) || (is_string($minutes) && ! preg_match('/^\d+$/', $minutes))) {
            return false;
        }
        $n = (int) $minutes;

        return $n >= 0 && $n <= self::MAX_OFFSET;
    }

    public static function validRepeatEvery(mixed $minutes): bool
    {
        if ($minutes === null || $minutes === '') {
            return true;
        }
        if (is_bool($minutes) || ! is_numeric($minutes) || (is_string($minutes) && ! preg_match('/^\d+$/', $minutes))) {
            return false;
        }
        $n = (int) $minutes;

        return $n >= 1 && $n <= self::MAX_REPEAT_EVERY;
    }

    public static function validRepeatMax(mixed $max): bool
    {
        if (is_bool($max) || ! is_numeric($max) || (is_string($max) && ! preg_match('/^\d+$/', $max))) {
            return false;
        }
        $n = (int) $max;

        return $n >= 1 && $n <= self::MAX_REPEAT_COUNT;
    }

    public static function validOverdueMax(mixed $max): bool
    {
        if (is_bool($max) || ! is_numeric($max) || (is_string($max) && ! preg_match('/^\d+$/', $max))) {
            return false;
        }
        $n = (int) $max;

        return $n >= 0 && $n <= self::MAX_REPEAT_COUNT;
    }

    /**
     * Safe defaults when creating/updating from a single offset (FW-002 UI path).
     * offset 0 → notify_at_due only (no duplicate pre+due). Repeats/overdue off.
     *
     * @return array{offset_minutes: int, repeat_every_minutes: null, repeat_max: int, notify_at_due: bool, overdue_every_minutes: null, overdue_max: int, reminded_for: null, last_sent_at: null}
     */
    public static function defaultsFromOffset(int $offsetMinutes): array
    {
        $atDue = $offsetMinutes === 0;

        return [
            'offset_minutes' => $offsetMinutes,
            'repeat_every_minutes' => null,
            'repeat_max' => 1,
            'notify_at_due' => $atDue,
            'overdue_every_minutes' => null,
            'overdue_max' => 0,
            'reminded_for' => null,
            'last_sent_at' => null,
        ];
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
