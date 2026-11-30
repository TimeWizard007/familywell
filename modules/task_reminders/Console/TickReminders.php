<?php

namespace Modules\TaskReminders\Console;

use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Modules\Notifications\Notify;
use Modules\TaskReminders\ReminderRule;
use Modules\TaskReminders\ReminderSettings;
use Modules\Tasks\Task;

/**
 * P3: fire due task reminders via Notify / PushAlert, then stamp reminded_for (send-then-stamp).
 *
 * Guarantees (honest):
 * - Stamp only after Notify::tryPush succeeds for every locale group (or there were no recipients).
 * - Notify::push / tryPush do not prove device delivery — only that sync Notification::send did not throw.
 * - Crash between successful send and stamp → possible duplicate on the next minute tick.
 * - Partial locale-group failure → no stamp → successful groups may be duplicated on retry; failed groups retry.
 * - Not exactly-once. Not guaranteed at-least-once (process kill mid-send, or permanent send failures).
 * - Web Push remains best-effort (muted categories skip push but keep in-app database rows).
 */
class TickReminders extends Command
{
    protected $signature = 'task-reminders:tick';

    protected $description = 'Send due task reminders (family-local time) and stamp the occurrence ledger';

    public function handle(ModuleRegistry $modules, ShareAccess $access): int
    {
        $prior = CurrentFamily::id();
        $sent = 0;
        $skipped = 0;

        try {
            $settingsByFamily = ReminderSettings::withoutGlobalScopes()
                ->get(['family_id', 'send_hour'])
                ->keyBy('family_id');

            // Lean select: only ledger columns needed to decide eligibility; task/list loaded per rule.
            ReminderRule::withoutGlobalScopes()
                ->select(['id', 'family_id', 'task_id', 'offset_minutes', 'reminded_for'])
                ->orderBy('id')
                ->chunkById(100, function ($rules) use ($modules, $access, $settingsByFamily, &$sent, &$skipped) {
                    foreach ($rules as $rule) {
                        // One broken rule (bad data, unexpected throw) must not abort the rest of the tick.
                        try {
                            $result = $this->process($rule, $modules, $access, $settingsByFamily);
                            if ($result === 'sent') {
                                $sent++;
                            } elseif ($result === 'skip') {
                                $skipped++;
                            }
                        } catch (\Throwable $e) {
                            report($e);
                            $skipped++;
                        }
                    }
                });
        } finally {
            // Always leave console/HTTP CurrentFamily as we found it (also after a mid-tick exception).
            $prior !== null ? CurrentFamily::set($prior) : CurrentFamily::forget();
        }

        $this->info("Task reminders: {$sent} sent, {$skipped} skipped.");

        return self::SUCCESS;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ReminderSettings>  $settingsByFamily
     * @return 'sent'|'skip'|'noop'
     */
    private function process(
        ReminderRule $rule,
        ModuleRegistry $modules,
        ShareAccess $access,
        $settingsByFamily,
    ): string {
        $familyId = (int) $rule->family_id;
        if (! $modules->isEnabled('task_reminders', $familyId) || ! $modules->isEnabled('tasks', $familyId)) {
            return 'skip';
        }

        CurrentFamily::set($familyId);

        $task = Task::withoutGlobalScopes()->withTrashed()->with(['list.shares'])->find($rule->task_id);
        if (! $task || $task->trashed() || ! $task->task_list_id || ! $task->list) {
            return 'skip';
        }

        $due = ReminderRule::effectiveDue($task);
        if (! $due) {
            return 'skip'; // completed non-recurring, or undated
        }

        $key = ReminderRule::occurrenceKey($due['date'], $due['time']);
        if ($rule->reminded_for === $key) {
            return 'noop';
        }

        $tz = FamilyClock::zone($familyId);
        $sendHour = (int) ($settingsByFamily->get($familyId)->send_hour ?? 9);
        $fireAt = ReminderRule::fireAt($due['date'], $due['time'], (int) $rule->offset_minutes, $sendHour, $tz);
        $now = CarbonImmutable::now($tz);
        if (! ReminderRule::isDue($fireAt, $now)) {
            return 'skip';
        }

        $recipients = $this->recipients($task, $familyId, $access);
        $url = '/m/tasks/lists/'.$task->task_list_id;

        if ($recipients->isEmpty()) {
            // Eligible time window, but nobody may see the list / assignee left — close the occurrence.
            $this->stamp($rule, $key);

            return 'sent';
        }

        $ok = true;
        foreach ($recipients->groupBy(fn (User $u) => $u->locale ?? 'en') as $locale => $users) {
            [$title, $body] = $this->copy($task, $due, (string) $locale);
            if (! Notify::tryPush($users, 'tasks', null, $title, $body, $url)) {
                $ok = false;
            }
        }

        if (! $ok) {
            // Do not stamp: failed attempt must not look successful. Retry next minute may duplicate
            // groups that already succeeded in this pass.
            return 'skip';
        }

        $this->stamp($rule, $key);

        return 'sent';
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    private function recipients(Task $task, int $familyId, ShareAccess $access)
    {
        $list = $task->list;
        if ($task->assigned_to) {
            $assignee = User::whereKey($task->assigned_to)->first();
            $inFamily = $assignee && $assignee->families()->whereKey($familyId)->exists();
            if ($inFamily && $access->canView($assignee, $list)) {
                return collect([$assignee]);
            }

            // Assigned but left / lost list access: nobody (do not fall back to the whole list).
            return collect();
        }

        return Notify::accessibleUsers($list);
    }

    /** @param  array{date: \Illuminate\Support\Carbon, time: ?string}  $due */
    private function copy(Task $task, array $due, string $locale): array
    {
        $when = $due['date']->copy()->locale($locale)->translatedFormat('M j');
        $title = strtr(Translations::get('task_reminders.push_title', $locale), [':title' => $task->title]);
        $body = $due['time']
            ? strtr(Translations::get('task_reminders.push_body_timed', $locale), [':when' => $when, ':time' => $due['time']])
            : strtr(Translations::get('task_reminders.push_body', $locale), [':when' => $when]);

        return [$title, $body];
    }

    private function stamp(ReminderRule $rule, string $key): void
    {
        // Re-check ledger in WHERE so two overlapping ticks cannot both "win" after send
        // (withoutOverlapping is the primary guard; this is belt-and-suspenders).
        ReminderRule::withoutGlobalScopes()
            ->where('id', $rule->id)
            ->where(function ($q) use ($key) {
                $q->whereNull('reminded_for')->orWhere('reminded_for', '!=', $key);
            })
            ->update([
                'reminded_for' => $key,
                'last_sent_at' => now(),
                'updated_at' => now(),
            ]);
        $rule->reminded_for = $key;
    }
}
