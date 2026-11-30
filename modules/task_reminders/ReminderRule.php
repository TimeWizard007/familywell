<?php

namespace Modules\TaskReminders;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Modules\Tasks\Task;

/**
 * One optional reminder per list task. Hang off the task primitive by FK (cascade on delete);
 * the tasks module knows nothing about it. Scheduler / delivery are P3 — this row is the config
 * + durable occurrence ledger (`reminded_for` / `last_sent_at`).
 *
 * Decisions (recurring / dedup / auth): see TaskRemindersServiceProvider and
 * familywell-ops/FW-002-P2-DECISIONS.md.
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
}
