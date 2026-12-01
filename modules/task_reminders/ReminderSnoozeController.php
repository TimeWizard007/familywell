<?php

namespace Modules\TaskReminders;

use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Tasks\Task;

/**
 * FW-003 P3: authenticated snooze set/cancel for the current user + task occurrence.
 * Session + CSRF via `web`/`auth`/`family`/`module:task_reminders`. Never trusts client user id.
 *
 * Task is resolved after the family middleware (not via scoped implicit binding) so a prior
 * request's CurrentFamily cannot hide or leak another family's task id.
 */
class ReminderSnoozeController
{
    public function store(Request $request, int $task, ShareAccess $access): JsonResponse
    {
        $user = $request->user();
        $model = $this->findTaskInCurrentFamily($task);
        $this->assertCanAct($user, $model, $access);

        $data = $request->validate([
            'minutes' => ['sometimes', 'nullable'],
            'occurrence_key' => ['sometimes', 'nullable', 'string', 'max:16'],
        ]);

        $minutes = array_key_exists('minutes', $data) && $data['minutes'] !== null && $data['minutes'] !== ''
            ? $data['minutes']
            : ReminderSnooze::DEFAULT_DURATION;

        if (! ReminderSnooze::validDuration($minutes)) {
            throw ValidationException::withMessages([
                'minutes' => Translations::get('task_reminders.invalid_snooze_duration'),
            ]);
        }

        $key = $this->currentOccurrenceKey($model);
        $this->assertOccurrence($key, $data['occurrence_key'] ?? null);
        $this->assertSnoozeable($model);

        $dueDate = $model->due_date?->toDateString();
        $dueTime = $model->due_time;

        ReminderSnooze::setFor($model, $user, $key, (int) $minutes, CarbonImmutable::now('UTC'));

        $model->refresh();
        // Hard invariant: snooze never mutates due.
        abort_unless(
            $model->due_date?->toDateString() === $dueDate && $model->due_time === $dueTime,
            500,
            'Snooze must not change task due.',
        );

        return response()->json([
            'reminder_snooze' => ReminderSnooze::payloadFor($model, $user),
        ]);
    }

    public function destroy(Request $request, int $task, ShareAccess $access): JsonResponse
    {
        $user = $request->user();
        $model = $this->findTaskInCurrentFamily($task);
        $this->assertCanAct($user, $model, $access);

        $data = $request->validate([
            'occurrence_key' => ['sometimes', 'nullable', 'string', 'max:16'],
        ]);

        $key = $this->currentOccurrenceKey($model);
        $this->assertOccurrence($key, $data['occurrence_key'] ?? null);

        if ($key) {
            ReminderSnooze::clearFor((int) $model->id, (int) $user->id, $key);
        }

        return response()->json([
            'reminder_snooze' => ReminderSnooze::payloadFor($model->fresh(), $user),
        ]);
    }

    private function findTaskInCurrentFamily(int $taskId): Task
    {
        $familyId = CurrentFamily::id();
        abort_unless($familyId, 404);

        // Keep SoftDeletes; only bypass the family scope (family is enforced below after middleware).
        $task = Task::withoutGlobalScope('family')->whereKey($taskId)->first();
        abort_unless($task && (int) $task->family_id === (int) $familyId, 404);

        return $task;
    }

    private function assertCanAct($user, Task $task, ShareAccess $access): void
    {
        $task->loadMissing('list.shares');
        abort_unless($task->task_list_id && $task->list, 404);
        abort_unless($access->canView($user, $task->list), 403);
    }

    private function currentOccurrenceKey(Task $task): ?string
    {
        return ReminderRule::effectiveOccurrenceKey($task);
    }

    private function assertOccurrence(?string $current, mixed $clientKey): void
    {
        if (! $current) {
            throw ValidationException::withMessages([
                'occurrence_key' => Translations::get('task_reminders.snooze_not_available'),
            ]);
        }
        if ($clientKey !== null && $clientKey !== '' && (string) $clientKey !== $current) {
            throw ValidationException::withMessages([
                'occurrence_key' => Translations::get('task_reminders.snooze_stale_occurrence'),
            ]);
        }
    }

    private function assertSnoozeable(Task $task): void
    {
        if (! ReminderRule::where('task_id', $task->id)->exists()) {
            throw ValidationException::withMessages([
                'task' => Translations::get('task_reminders.snooze_not_available'),
            ]);
        }
    }
}
