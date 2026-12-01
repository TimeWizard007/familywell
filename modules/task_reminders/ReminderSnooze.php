<?php

namespace Modules\TaskReminders;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use App\Support\Tenancy\CurrentFamily;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Modules\Tasks\Task;

/**
 * Per-user snooze for one task occurrence. Synchronised across devices via this row.
 * Does not mutate tasks.due_date / due_time. While active, P2 must suppress that user's
 * scheduled deliveries for the occurrence and coalesce into one wake at until_at.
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

    /** Active snooze for this user + occurrence, if any. */
    public static function activeFor(int $taskId, int $userId, string $occurrenceKey): ?self
    {
        $row = self::withoutGlobalScopes()
            ->where('task_id', $taskId)
            ->where('user_id', $userId)
            ->where('occurrence_key', $occurrenceKey)
            ->first();

        return $row && $row->isActive() ? $row : null;
    }

    /**
     * Create or replace this user's snooze for the occurrence (last write wins across devices).
     * Does not create a wake delivery here — P2 materialises that when the tick owns scheduling.
     */
    public static function setFor(Task $task, User $user, string $occurrenceKey, int $durationMinutes, ?CarbonImmutable $now = null): self
    {
        if (! self::validDuration($durationMinutes)) {
            throw ValidationException::withMessages([
                'snooze_minutes' => 'Invalid snooze duration.',
            ]);
        }
        if (! $task->task_list_id) {
            throw ValidationException::withMessages([
                'task' => 'Only list tasks can be snoozed.',
            ]);
        }

        $now ??= CarbonImmutable::now('UTC');
        $familyId = (int) ($task->family_id ?? CurrentFamily::id());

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

    public static function clearFor(int $taskId, int $userId, string $occurrenceKey): void
    {
        self::withoutGlobalScopes()
            ->where('task_id', $taskId)
            ->where('user_id', $userId)
            ->where('occurrence_key', $occurrenceKey)
            ->delete();
    }
}
