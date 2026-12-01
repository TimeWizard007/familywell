<?php

namespace Modules\TaskReminders;

use App\Support\Modules\Hooks;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Modules\TaskReminders\Console\TickReminders;
use Modules\Tasks\Task;

/**
 * Optional per-task reminder before due, entirely through the `task` primitive's hooks (no tasks-module
 * edits): serialize / saved / mcp.schema, plus `task-reminders:tick` (Notify + ledger stamp) and
 * authenticated snooze endpoints (FW-003 P3).
 *
 * ## Architecture
 *
 * **1. Recurring.** ReminderRule::effectiveDue() only — open → due_date; done+recurring → next_occurrence
 * + due_time. No second recurrence engine.
 *
 * **2. Delivery (FW-003 P2).** Minute schedule, withoutOverlapping. Materialise ledger slots, then
 * send-then-stamp per recipient via Notify::tryPush. Mirrors reminded_for for observability. Does **not**
 * claim exactly-once — see TickReminders docblock. Latest-only catch-up ≤ 24h per series.
 *
 * **3. Auth at delivery.** Module gates, list task, assignee membership+list access (else no fallback),
 * or Notify::accessibleUsers; snooze wakes re-check canView. PushAlert::via still honours wantsPush('tasks').
 *
 * **4. Snooze (FW-003 P3/P4).** Per-user, session+CSRF endpoints + UI; suppress+coalesce; never mutates due.
 * **5. Confirm actions (FW-003 P4).** GET confirm page + POST perform — Web Push actions open the page only.
 *
 * Every HTTP listener self-gates on isEnabled (see important_todos).
 */
class TaskRemindersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->commands([TickReminders::class]);
    }

    public function boot(Hooks $hooks): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            // Expiry 5 minutes: a crashed worker must not hold the minute-job mutex for Laravel's
            // default 24h and starve reminders; overlaps are still prevented for a healthy run.
            $schedule->command('task-reminders:tick')->everyMinute()->withoutOverlapping(5);
        });

        Route::middleware(['web', 'auth', 'family', 'module:task_reminders'])
            ->prefix('m/task-reminders')
            ->name('task-reminders.')
            ->group(function () {
                Route::patch('/settings', [ReminderSettingsController::class, 'update'])->name('settings');
                Route::post('/tasks/{task}/snooze', [ReminderSnoozeController::class, 'store'])
                    ->whereNumber('task')
                    ->name('snooze.store');
                Route::delete('/tasks/{task}/snooze', [ReminderSnoozeController::class, 'destroy'])
                    ->whereNumber('task')
                    ->name('snooze.destroy');
                Route::get('/action', [ReminderActionController::class, 'show'])->name('action.show');
                Route::post('/action', [ReminderActionController::class, 'perform'])->name('action.perform');
            });

        $hooks->listen('task.serialize', function (array $payload, Task $task) {
            if (! $this->enabledHere()) {
                return $payload;
            }
            $rule = ReminderRule::where('task_id', $task->id)->first();
            $payload['remind_offset_minutes'] = $rule?->offset_minutes;
            $payload['remind_send_hour'] = $this->sendHour();
            $payload['remind_repeat_every_minutes'] = $rule?->repeat_every_minutes;
            $payload['remind_repeat_max'] = $rule?->repeat_max ?? 1;
            $payload['remind_notify_at_due'] = (bool) ($rule?->notify_at_due ?? false);
            $payload['remind_overdue_every_minutes'] = $rule?->overdue_every_minutes;
            $payload['remind_overdue_max'] = $rule?->overdue_max ?? 0;

            $user = auth()->user();
            // Skip the snooze payload work when this task has no reminder rule.
            if ($user && $rule) {
                $payload['reminder_snooze'] = ReminderSnooze::payloadFor($task, $user);
            }

            return $payload;
        });

        $hooks->listen('task.mcp.schema', function (array $props, $schema) {
            if (! $this->enabledHere()) {
                return $props;
            }

            return $props + ['remind_offset_minutes' => $schema->integer()
                ->description('Minutes before due to remind (0 = at due). Presets: '.implode(', ', ReminderRule::PRESETS).'. Custom up to '.ReminderRule::MAX_OFFSET.' (30 days). null clears. Date-only tasks use the family send_hour (default 9).')
                ->nullable()];
        });

        $hooks->listen('task.saved', function (Task $task, Request $request) {
            if (! $this->enabledHere()) {
                return;
            }

            // List tasks only (project / event listless tasks are out of scope).
            if (! $task->task_list_id) {
                ReminderRule::where('task_id', $task->id)->delete();
                ReminderSnooze::clearAllForTask((int) $task->id);

                return;
            }

            if ($request->exists('remind_offset_minutes')) {
                $raw = $request->input('remind_offset_minutes');
                if ($raw === null || $raw === '' || $raw === false) {
                    ReminderRule::where('task_id', $task->id)->delete();
                    ReminderSnooze::clearAllForTask((int) $task->id);

                    return;
                }

                if (! ReminderRule::validOffset($raw)) {
                    throw ValidationException::withMessages([
                        'remind_offset_minutes' => strtr(Translations::get('task_reminders.invalid_offset'), [':max' => (string) ReminderRule::MAX_OFFSET]),
                    ]);
                }

                // A reminder needs a date; default to today if the task has none yet (same as recurrence).
                if (! $task->due_date) {
                    $task->due_date = FamilyClock::today();
                    $task->saveQuietly();
                }

                $attrs = ReminderRule::defaultsFromOffset((int) $raw);
                $advanced = $request->boolean('remind_advanced');
                if ($advanced || $request->exists('remind_notify_at_due') || $request->exists('remind_repeat_every_minutes') || $request->exists('remind_overdue_every_minutes')) {
                    $attrs = array_merge($attrs, $this->validatedAdvanced($request, (int) $raw));
                }

                $rule = ReminderRule::updateOrCreate(['task_id' => $task->id], $attrs);
                DeliveryPlanner::cancelPendingForRule((int) $rule->id);

                return;
            }

            $rule = ReminderRule::where('task_id', $task->id)->first();
            if (! $rule) {
                ReminderSnooze::clearAllForTask((int) $task->id);

                return;
            }

            // No due left and we are not setting a new reminder → drop the rule.
            if (! $task->due_date) {
                $rule->delete();
                ReminderSnooze::clearAllForTask((int) $task->id);

                return;
            }

            // Re-arm on reopen; clear ledger only when the *effective* occurrence identity moved
            // (use effectiveDue so a pre-occurrence reminder for next_occurrence is not wiped by an
            // unrelated edit while the task is still done waiting for recurring-todos:tick).
            $reopened = $request->exists('done') && ! $task->done;
            $key = ReminderRule::effectiveOccurrenceKey($task);
            if ($reopened || ($rule->reminded_for && $key && $rule->reminded_for !== $key)) {
                $rule->forceFill(['reminded_for' => null, 'last_sent_at' => null])->save();
            }

            // Completed non-recurring (no effective key) or due moved → drop stale snoozes.
            ReminderSnooze::clearStaleForTask((int) $task->id, $key);
        });
    }

    /**
     * @return array{
     *   repeat_every_minutes: ?int,
     *   repeat_max: int,
     *   notify_at_due: bool,
     *   overdue_every_minutes: ?int,
     *   overdue_max: int
     * }
     */
    private function validatedAdvanced(Request $request, int $offsetMinutes): array
    {
        $repeatEvery = $request->input('remind_repeat_every_minutes');
        if ($repeatEvery === '' || $repeatEvery === false) {
            $repeatEvery = null;
        }
        if (! ReminderRule::validRepeatEvery($repeatEvery)) {
            throw ValidationException::withMessages([
                'remind_repeat_every_minutes' => Translations::get('task_reminders.invalid_repeat_every'),
            ]);
        }

        $repeatMax = $request->input('remind_repeat_max', 1);
        if (! ReminderRule::validRepeatMax($repeatMax)) {
            throw ValidationException::withMessages([
                'remind_repeat_max' => Translations::get('task_reminders.invalid_repeat_max'),
            ]);
        }

        $overdueEvery = $request->input('remind_overdue_every_minutes');
        if ($overdueEvery === '' || $overdueEvery === false) {
            $overdueEvery = null;
        }
        if (! ReminderRule::validRepeatEvery($overdueEvery)) {
            throw ValidationException::withMessages([
                'remind_overdue_every_minutes' => Translations::get('task_reminders.invalid_overdue_every'),
            ]);
        }

        $overdueMax = $request->input('remind_overdue_max', 0);
        if (! ReminderRule::validOverdueMax($overdueMax)) {
            throw ValidationException::withMessages([
                'remind_overdue_max' => Translations::get('task_reminders.invalid_overdue_max'),
            ]);
        }

        $notifyAtDue = $request->exists('remind_notify_at_due')
            ? $request->boolean('remind_notify_at_due')
            : ($offsetMinutes === 0);

        // Offset 0 has no pre series — force notify-at-due and clear pre repeats.
        if ($offsetMinutes === 0) {
            $notifyAtDue = true;
            $repeatEvery = null;
            $repeatMax = 1;
        }

        if ($repeatEvery === null) {
            $repeatMax = 1;
        }
        if ($overdueEvery === null || (int) $overdueMax === 0) {
            $overdueEvery = null;
            $overdueMax = 0;
        }

        return [
            'repeat_every_minutes' => $repeatEvery === null ? null : (int) $repeatEvery,
            'repeat_max' => (int) $repeatMax,
            'notify_at_due' => $notifyAtDue,
            'overdue_every_minutes' => $overdueEvery === null ? null : (int) $overdueEvery,
            'overdue_max' => (int) $overdueMax,
        ];
    }

    private function enabledHere(): bool
    {
        $familyId = CurrentFamily::id();

        return $familyId && app(ModuleRegistry::class)->isEnabled('task_reminders', (int) $familyId);
    }

    /** Memoized per request so serialize does not re-query settings for every task. */
    private function sendHour(): int
    {
        $bag = app('request')->attributes;
        if (! $bag->has('task_reminders.send_hour')) {
            $bag->set('task_reminders.send_hour', ReminderSettings::current()->send_hour);
        }

        return (int) $bag->get('task_reminders.send_hour');
    }
}
