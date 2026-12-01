<?php

namespace Modules\TaskReminders;

use App\Models\User;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\BelongsToFamily;
use App\Support\Tenancy\CurrentFamily;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Modules\Tasks\Task;

/**
 * Per-user snooze for one task occurrence. Synchronised across that user's devices (last write wins).
 * Does not mutate tasks.due_date / due_time. While active, the tick suppresses that user's
 * scheduled deliveries for the occurrence and coalesces into one wake at until_at.
 */
class ReminderSnooze extends Model
{
    use BelongsToFamily;

    public const DURATIONS = [5, 10, 15, 30, 60];

    public const DEFAULT_DURATION = 15;

    protected $table = 'task_reminders_snoozes';

    protected $fillable = [
        'family_id',
        'task_id',
        'user_id',
        'occurrence_key',
        'duration_minutes',
        'until_at',
        'wake_delivery_id',
    ];

    protected $casts = [
        'duration_minutes' => 'integer',
        'until_at' => 'datetime',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class, 'task_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function wakeDelivery(): BelongsTo
    {
        return $this->belongsTo(ReminderDelivery::class, 'wake_delivery_id');
    }

    public static function validDuration(mixed $minutes): bool
    {
        if (is_bool($minutes) || ! is_numeric($minutes) || (is_string($minutes) && ! preg_match('/^\d+$/', $minutes))) {
            return false;
        }

        return in_array((int) $minutes, self::DURATIONS, true);
    }

    public function isActive(?CarbonImmutable $now = null): bool
    {
        $now ??= CarbonImmutable::now('UTC');

        return $this->until_at !== null && $this->until_at->greaterThan($now);
    }

    /** Snooze row for this user + occurrence, whether or not until_at is still in the future. */
    public static function forOccurrence(int $taskId, int $userId, string $occurrenceKey): ?self
    {
        return self::withoutGlobalScopes()
            ->where('task_id', $taskId)
            ->where('user_id', $userId)
            ->where('occurrence_key', $occurrenceKey)
            ->first();
    }

    /** Active snooze for this user + occurrence, if any (until_at still in the future). */
    public static function activeFor(int $taskId, int $userId, string $occurrenceKey): ?self
    {
        $row = self::forOccurrence($taskId, $userId, $occurrenceKey);

        return $row && $row->isActive() ? $row : null;
    }

    /**
     * Suppress scheduled series until the snooze row is cleared (after a successful wake send).
     * Uses the row itself — not isActive — so expiry-tick scheduled fires coalesce into the wake.
     */
    public static function blockingFor(int $taskId, int $userId, string $occurrenceKey): ?self
    {
        return self::forOccurrence($taskId, $userId, $occurrenceKey);
    }

    /**
     * Create or replace this user's snooze for the occurrence (last write wins across devices).
     * Cancels any pending snooze-wake delivery so repeated snoozes cannot stack parallel wakes.
     * Does not create a wake delivery here — the tick materialises that when until_at is due.
     */
    public static function setFor(Task $task, User $user, string $occurrenceKey, int $durationMinutes, ?CarbonImmutable $now = null): self
    {
        if (! self::validDuration($durationMinutes)) {
            throw ValidationException::withMessages([
                'minutes' => 'Invalid snooze duration.',
            ]);
        }
        if (! $task->task_list_id) {
            throw ValidationException::withMessages([
                'task' => 'Only list tasks can be snoozed.',
            ]);
        }

        $now ??= CarbonImmutable::now('UTC');
        $familyId = (int) ($task->family_id ?? CurrentFamily::id());

        self::cancelPendingWake((int) $task->id, (int) $user->id, $occurrenceKey);

        return self::withoutGlobalScopes()->updateOrCreate(
            [
                'task_id' => $task->id,
                'user_id' => $user->id,
                'occurrence_key' => $occurrenceKey,
            ],
            [
                'family_id' => $familyId,
                'duration_minutes' => $durationMinutes,
                'until_at' => Carbon::instance($now->addMinutes($durationMinutes)),
                'wake_delivery_id' => null,
            ],
        );
    }

    /**
     * Clear snooze for this user + occurrence.
     * When $cancelWake is true (HTTP cancel / re-snooze / stale cleanup), pending wake rows are cancelled.
     * After a successful wake send the tick passes false so the delivery can still be stamped sent.
     */
    public static function clearFor(int $taskId, int $userId, string $occurrenceKey, bool $cancelWake = true): void
    {
        if ($cancelWake) {
            self::cancelPendingWake($taskId, $userId, $occurrenceKey);
        }
        self::withoutGlobalScopes()
            ->where('task_id', $taskId)
            ->where('user_id', $userId)
            ->where('occurrence_key', $occurrenceKey)
            ->delete();
    }

    /** Drop every snooze (and pending wakes) for a task — completion, delete, loss of due. */
    public static function clearAllForTask(int $taskId): void
    {
        ReminderDelivery::withoutGlobalScopes()
            ->where('task_id', $taskId)
            ->where('series', ReminderDelivery::SERIES_SNOOZE)
            ->where('status', ReminderDelivery::STATUS_PENDING)
            ->update([
                'status' => ReminderDelivery::STATUS_CANCELLED,
                'updated_at' => now(),
            ]);

        self::withoutGlobalScopes()->where('task_id', $taskId)->delete();
    }

    /** Keep only snoozes for the live occurrence; cancel the rest (due moved / recurrence roll). */
    public static function clearStaleForTask(int $taskId, ?string $currentOccurrenceKey): void
    {
        if ($currentOccurrenceKey === null) {
            self::clearAllForTask($taskId);

            return;
        }

        $stale = self::withoutGlobalScopes()
            ->where('task_id', $taskId)
            ->where('occurrence_key', '!=', $currentOccurrenceKey)
            ->get();

        foreach ($stale as $row) {
            self::clearFor((int) $row->task_id, (int) $row->user_id, (string) $row->occurrence_key);
        }
    }

    public static function cancelPendingWake(int $taskId, int $userId, string $occurrenceKey): void
    {
        ReminderDelivery::withoutGlobalScopes()
            ->where('task_id', $taskId)
            ->where('user_id', $userId)
            ->where('occurrence_key', $occurrenceKey)
            ->where('series', ReminderDelivery::SERIES_SNOOZE)
            ->where('status', ReminderDelivery::STATUS_PENDING)
            ->update([
                'status' => ReminderDelivery::STATUS_CANCELLED,
                'updated_at' => now(),
            ]);
    }

    /**
     * Whether this user may start a snooze on the task's current effective occurrence.
     */
    public static function canSnooze(Task $task, User $user, ?ShareAccess $access = null): bool
    {
        if (! $task->task_list_id || ! $task->list) {
            return false;
        }
        $access ??= app(ShareAccess::class);
        if (! $access->canView($user, $task->list)) {
            return false;
        }
        if (! ReminderRule::effectiveOccurrenceKey($task)) {
            return false;
        }

        return ReminderRule::where('task_id', $task->id)->exists();
    }

    /**
     * P4-facing snooze state + available actions for the authenticated user.
     *
     * @return array{
     *   durations: list<int>,
     *   default_duration: int,
     *   occurrence_key: ?string,
     *   active: bool,
     *   until_at: ?string,
     *   duration_minutes: ?int,
     *   can_snooze: bool,
     *   can_cancel: bool
     * }
     */
    public static function payloadFor(Task $task, User $user, ?ShareAccess $access = null): array
    {
        $key = ReminderRule::effectiveOccurrenceKey($task);
        $active = $key ? self::activeFor((int) $task->id, (int) $user->id, $key) : null;
        $canSnooze = self::canSnooze($task, $user, $access);

        return [
            'durations' => self::DURATIONS,
            'default_duration' => self::DEFAULT_DURATION,
            'occurrence_key' => $key,
            'active' => $active !== null,
            'until_at' => $active?->until_at
                ? CarbonImmutable::parse($active->until_at)->utc()->toIso8601String()
                : null,
            'duration_minutes' => $active?->duration_minutes,
            'can_snooze' => $canSnooze,
            'can_cancel' => $active !== null,
        ];
    }
}
