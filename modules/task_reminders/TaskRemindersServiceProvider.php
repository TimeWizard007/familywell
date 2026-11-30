<?php

namespace Modules\TaskReminders;

use App\Support\Modules\Hooks;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Modules\Tasks\Task;

/**
 * Optional per-task reminder before due, entirely through the `task` primitive's hooks (no tasks-module
 * edits): serialize → expose offset + family send_hour; saved → persist / clear the rule; mcp.schema →
 * offer remind_offset_minutes. Scheduler and Notify delivery are **P3** (not registered here).
 *
 * ## Architecture decisions (P2)
 *
 * **1. Recurring.** No second recurrence engine. Fire times use ReminderRule::effectiveDue(): open tasks
 * use due_date + due_time; done + recurring_todos rule use next_occurrence + due_time so day/week-ahead
 * offsets can fire before the next occurrence becomes the active due_date. recurring_todos behaviour
 * is unchanged.
 *
 * **2. Dedup / P3 delivery.** Durable occurrence key = ReminderRule::effectiveOccurrenceKey (Y-m-d or
 * Y-m-d\TH:i) in reminded_for. One Notify::push batch per occurrence. PushAlert is synchronous (no
 * ShouldQueue) and Notify already try/catches delivery. Recommended P3: **send then stamp** (at-least-once)
 * — stamp reminded_for only after Notification::send returns; a crash between send and stamp may
 * duplicate once on the next tick; prefer that over claim-before-send missing a reminder when send
 * throws. Optional refinement: stamp `sending:{key}` → send → `{key}` and retry `sending:` rows
 * (still at-least-once, no new queue/container). withoutOverlapping on the minute schedule remains.
 * Recurring tick saveQuietly does not clear the ledger; when due_date rolls onto an already-reminded
 * next_occurrence the key is unchanged so the reminder is not re-armed.
 *
 * **3. Auth at delivery (P3).** Re-check module enablement, list task, assignee still in family + list
 * access (or Notify::accessibleUsers when unassigned), and wantsPush('tasks'). P2 only validates writes
 * (list task, offset range). Disable: hooks self-gate; rule rows kept; re-enable restores config.
 *
 * Every listener self-gates on isEnabled (see important_todos).
 */
class TaskRemindersServiceProvider extends ServiceProvider
{
    public function boot(Hooks $hooks): void
    {
        Route::middleware(['web', 'auth', 'family', 'module:task_reminders'])
            ->prefix('m/task-reminders')
            ->name('task-reminders.')
            ->group(function () {
                Route::patch('/settings', [ReminderSettingsController::class, 'update'])->name('settings');
            });

        $hooks->listen('task.serialize', function (array $payload, Task $task) {
            if (! $this->enabledHere()) {
                return $payload;
            }
            $payload['remind_offset_minutes'] = ReminderRule::where('task_id', $task->id)->value('offset_minutes');
            $payload['remind_send_hour'] = $this->sendHour();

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

                return;
            }

            if ($request->exists('remind_offset_minutes')) {
                $raw = $request->input('remind_offset_minutes');
                if ($raw === null || $raw === '' || $raw === false) {
                    ReminderRule::where('task_id', $task->id)->delete();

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

                ReminderRule::updateOrCreate(
                    ['task_id' => $task->id],
                    [
                        'offset_minutes' => (int) $raw,
                        // New offset = new intent for the current occurrence.
                        'reminded_for' => null,
                        'last_sent_at' => null,
                    ],
                );

                return;
            }

            $rule = ReminderRule::where('task_id', $task->id)->first();
            if (! $rule) {
                return;
            }

            // No due left and we are not setting a new reminder → drop the rule.
            if (! $task->due_date) {
                $rule->delete();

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
        });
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
