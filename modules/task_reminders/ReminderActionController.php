<?php

namespace Modules\TaskReminders;

use App\Events\TasksChanged;
use App\Support\Modules\Hooks;
use App\Support\Realtime;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Notifications\Notify;
use Modules\Tasks\Task;

/**
 * FW-003 P4: Web Push / deep-link confirm surface.
 * GET never mutates — it only shows a confirm UI. POST performs snooze or mark-done
 * with session auth, CSRF, occurrence checks and list authorization.
 */
class ReminderActionController
{
    public function show(Request $request, ShareAccess $access): Response
    {
        $action = (string) $request->query('a', '');
        $taskId = (int) $request->query('task', 0);
        $occurrence = $request->query('occ');
        $minutes = (int) $request->query('minutes', ReminderSnooze::DEFAULT_DURATION);

        $payload = $this->describe($request->user(), $taskId, $action, $occurrence, $minutes, $access);

        return Inertia::render('task-reminders/confirm', $payload);
    }

    public function perform(Request $request, ShareAccess $access): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:snooze_15,snooze,mark_done'],
            'task_id' => ['required', 'integer'],
            'occurrence_key' => ['sometimes', 'nullable', 'string', 'max:16'],
            'minutes' => ['sometimes', 'nullable'],
        ]);

        $user = $request->user();
        $task = $this->findTaskInCurrentFamily((int) $data['task_id']);
        $task->loadMissing('list.shares');
        abort_unless($task->list && $access->canView($user, $task->list), 403);

        $action = $data['action'];
        if ($action === 'mark_done') {
            $listUrl = '/m/tasks/lists/'.$task->task_list_id;
            if ($task->done) {
                return redirect()->to($listUrl);
            }

            // Stale push payloads must not complete a rolled occurrence.
            $key = ReminderRule::effectiveOccurrenceKey($task);
            $clientKey = $data['occurrence_key'] ?? null;
            if ($clientKey !== null && $clientKey !== '' && $key && (string) $clientKey !== $key) {
                throw ValidationException::withMessages([
                    'occurrence_key' => Translations::get('task_reminders.snooze_stale_occurrence'),
                ]);
            }

            // Match TasksController::updateTask done semantics: stamp, notify, task.saved, realtime.
            $task->update(['done' => true]);
            Notify::toAccessOf($task->list, 'tasks', $user->id, 'Task done', "{$user->name} completed: {$task->title}", $listUrl);
            $hookRequest = Request::create($request->url(), 'POST', ['done' => true]);
            $hookRequest->setUserResolver(fn () => $user);
            app(Hooks::class)->fire('task.saved', $task->fresh(), $hookRequest);
            Realtime::broadcast(new TasksChanged((int) CurrentFamily::id()));

            return redirect()->to($listUrl);
        }

        $minutes = $action === 'snooze_15'
            ? ReminderSnooze::DEFAULT_DURATION
            : ($data['minutes'] ?? ReminderSnooze::DEFAULT_DURATION);
        if (! ReminderSnooze::validDuration($minutes)) {
            throw ValidationException::withMessages([
                'minutes' => Translations::get('task_reminders.invalid_snooze_duration'),
            ]);
        }

        $key = ReminderRule::effectiveOccurrenceKey($task);
        if (! $key || ! ReminderRule::where('task_id', $task->id)->exists()) {
            throw ValidationException::withMessages([
                'task' => Translations::get('task_reminders.snooze_not_available'),
            ]);
        }
        $clientKey = $data['occurrence_key'] ?? null;
        if ($clientKey !== null && $clientKey !== '' && (string) $clientKey !== $key) {
            throw ValidationException::withMessages([
                'occurrence_key' => Translations::get('task_reminders.snooze_stale_occurrence'),
            ]);
        }

        ReminderSnooze::setFor($task, $user, $key, (int) $minutes, CarbonImmutable::now('UTC'));

        return redirect()->to('/m/tasks/lists/'.$task->task_list_id);
    }

    /**
     * @return array{
     *   action: string,
     *   taskId: ?int,
     *   taskTitle: ?string,
     *   listUrl: ?string,
     *   occurrenceKey: ?string,
     *   minutes: int,
     *   ok: bool,
     *   reason: ?string,
     *   labels: array{title: string, confirm: string, cancel: string, hint: string}
     * }
     */
    private function describe($user, int $taskId, string $action, mixed $occurrence, int $minutes, ShareAccess $access): array
    {
        $labels = $this->labels($action, $minutes);
        $base = [
            'action' => $action,
            'taskId' => null,
            'taskTitle' => null,
            'listUrl' => null,
            'occurrenceKey' => null,
            'minutes' => in_array($minutes, ReminderSnooze::DURATIONS, true) ? $minutes : ReminderSnooze::DEFAULT_DURATION,
            'ok' => false,
            'reason' => null,
            'labels' => $labels,
        ];

        if (! in_array($action, ['snooze_15', 'snooze', 'mark_done'], true)) {
            $base['reason'] = 'unknown_action';

            return $base;
        }

        if ($taskId < 1 || ! CurrentFamily::id()) {
            $base['reason'] = 'missing_task';

            return $base;
        }

        $task = Task::withoutGlobalScope('family')->whereKey($taskId)->first();
        if (! $task || (int) $task->family_id !== (int) CurrentFamily::id()) {
            $base['reason'] = 'missing_task';

            return $base;
        }
        $task->loadMissing('list.shares');
        if (! $task->list || ! $access->canView($user, $task->list)) {
            $base['reason'] = 'forbidden';

            return $base;
        }

        $key = ReminderRule::effectiveOccurrenceKey($task);
        if ($occurrence !== null && $occurrence !== '' && $key && (string) $occurrence !== $key) {
            $base['reason'] = 'stale';
            $base['taskId'] = $task->id;
            $base['taskTitle'] = $task->title;
            $base['listUrl'] = '/m/tasks/lists/'.$task->task_list_id;

            return $base;
        }

        if ($action !== 'mark_done' && (! $key || ! ReminderRule::where('task_id', $task->id)->exists())) {
            $base['reason'] = 'unavailable';
            $base['taskId'] = $task->id;
            $base['taskTitle'] = $task->title;
            $base['listUrl'] = '/m/tasks/lists/'.$task->task_list_id;

            return $base;
        }

        return [
            'action' => $action,
            'taskId' => $task->id,
            'taskTitle' => $task->title,
            'listUrl' => '/m/tasks/lists/'.$task->task_list_id,
            'occurrenceKey' => $key,
            'minutes' => $action === 'snooze_15' ? ReminderSnooze::DEFAULT_DURATION : $base['minutes'],
            'ok' => true,
            'reason' => null,
            'labels' => $labels,
        ];
    }

    /** @return array{title: string, confirm: string, cancel: string, hint: string} */
    private function labels(string $action, int $minutes): array
    {
        if ($action === 'mark_done') {
            return [
                'title' => Translations::get('task_reminders.action_done_title'),
                'confirm' => Translations::get('task_reminders.action_done_confirm'),
                'cancel' => Translations::get('task_reminders.action_cancel'),
                'hint' => Translations::get('task_reminders.action_done_hint'),
            ];
        }

        $m = $action === 'snooze_15' ? ReminderSnooze::DEFAULT_DURATION : $minutes;

        return [
            'title' => strtr(Translations::get('task_reminders.action_snooze_title'), [':minutes' => (string) $m]),
            'confirm' => Translations::get('task_reminders.action_snooze_confirm'),
            'cancel' => Translations::get('task_reminders.action_cancel'),
            'hint' => Translations::get('task_reminders.action_snooze_hint'),
        ];
    }

    private function findTaskInCurrentFamily(int $taskId): Task
    {
        $familyId = CurrentFamily::id();
        abort_unless($familyId, 404);
        $task = Task::withoutGlobalScope('family')->whereKey($taskId)->first();
        abort_unless($task && (int) $task->family_id === (int) $familyId, 404);

        return $task;
    }
}
