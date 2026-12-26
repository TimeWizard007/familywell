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
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Notifications\ChannelDeliveryResult;
use Modules\Notifications\ChannelLedger;
use Modules\Notifications\Notify;
use Modules\TaskReminders\DeliveryPlanner;
use Modules\TaskReminders\ReminderDelivery;
use Modules\TaskReminders\ReminderRecipientState;
use Modules\TaskReminders\ReminderRule;
use Modules\TaskReminders\ReminderSettings;
use Modules\TaskReminders\ReminderSnooze;
use Modules\Tasks\Task;

/**
 * FW-003 P2: fire due reminder deliveries via Notify / PushAlert, then stamp the ledger
 * (send-then-stamp per recipient). Replaces single reminded_for gating.
 *
 * Guarantees (honest — unchanged envelope):
 * - Stamp recipient/delivery only after Notify::tryPush succeeds for that recipient (or empty → close).
 * - tryPush does not prove device delivery.
 * - Crash between send and stamp → possible duplicate on the next minute tick.
 * - Partial recipient failure → those recipients retry; successful ones stay sent (no re-send).
 * - Not exactly-once. Latest-only catch-up per series within 24h avoids downtime floods.
 * - Per-user snooze suppresses scheduled series for that user; wake coalesces into one snooze delivery.
 */
class TickReminders extends Command
{
    protected $signature = 'task-reminders:tick';

    protected $description = 'Send due task reminder deliveries (family-local time) and stamp the ledger';

    public function handle(ModuleRegistry $modules, ShareAccess $access): int
    {
        $prior = CurrentFamily::id();
        $sent = 0;
        $skipped = 0;

        try {
            $settingsByFamily = ReminderSettings::withoutGlobalScopes()
                ->get(['family_id', 'send_hour'])
                ->keyBy('family_id');

            ReminderRule::withoutGlobalScopes()
                ->select([
                    'id', 'family_id', 'task_id', 'offset_minutes',
                    'repeat_every_minutes', 'repeat_max', 'notify_at_due',
                    'overdue_every_minutes', 'overdue_max',
                ])
                ->orderBy('id')
                ->chunkById(100, function ($rules) use ($modules, $access, $settingsByFamily, &$sent, &$skipped) {
                    foreach ($rules as $rule) {
                        try {
                            $result = $this->processRule($rule, $modules, $access, $settingsByFamily);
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
            $prior !== null ? CurrentFamily::set($prior) : CurrentFamily::forget();
        }

        $this->info("Task reminders: {$sent} sent, {$skipped} skipped.");

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, ReminderSettings>  $settingsByFamily
     * @return 'sent'|'skip'|'noop'
     */
    private function processRule(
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
            DeliveryPlanner::cancelPendingForRule((int) $rule->id);
            if ($task) {
                ReminderSnooze::clearAllForTask((int) $task->id);
            }

            return 'skip';
        }

        $due = ReminderRule::effectiveDue($task);
        if (! $due) {
            DeliveryPlanner::cancelPendingForRule((int) $rule->id);
            ReminderSnooze::clearAllForTask((int) $task->id);

            return 'skip';
        }

        $tz = FamilyClock::zone($familyId);
        $sendHour = (int) ($settingsByFamily->get($familyId)->send_hour ?? 9);
        $nowUtc = CarbonImmutable::now('UTC');
        $occurrenceKey = DeliveryPlanner::sync($rule, $task, $due, $sendHour, $tz, $nowUtc);

        $deliveries = ReminderDelivery::withoutGlobalScopes()
            ->where('rule_id', $rule->id)
            ->where('occurrence_key', $occurrenceKey)
            ->where('status', ReminderDelivery::STATUS_PENDING)
            ->where('fire_at', '<=', $nowUtc)
            ->orderBy('fire_at')
            ->orderBy('id')
            ->get();

        if ($deliveries->isEmpty()) {
            return 'noop';
        }

        // Latest-only catch-up per series (shared series keyed without user; snooze per user).
        [$eligible, $catchUpSkip] = DeliveryPlanner::partitionCatchUp($deliveries, $nowUtc);
        foreach ($catchUpSkip as $d) {
            $this->markDelivery($d, ReminderDelivery::STATUS_SKIPPED);
            // Out-of-window snooze wakes must not leave a blocking snooze row forever.
            if ($d->series === ReminderDelivery::SERIES_SNOOZE && $d->user_id) {
                ReminderSnooze::clearFor((int) $task->id, (int) $d->user_id, $occurrenceKey, cancelWake: false);
            }
        }
        if ($eligible->isEmpty()) {
            return 'skip';
        }

        // Same fire-minute overlaps → one buzz (due beats pre beats overdue; snooze wins).
        [$eligible, $overlapSkip] = DeliveryPlanner::partitionOverlapping($eligible);
        foreach ($overlapSkip as $d) {
            $this->markDelivery($d, ReminderDelivery::STATUS_SKIPPED);
        }

        $anySent = false;
        $anySkip = false;
        foreach ($eligible as $delivery) {
            $result = $this->processDelivery($delivery, $task, $due, $familyId, $access, $occurrenceKey, $nowUtc);
            if ($result === 'sent') {
                $anySent = true;
            } elseif ($result === 'skip') {
                $anySkip = true;
            }
        }

        return $anySent ? 'sent' : ($anySkip ? 'skip' : 'noop');
    }

    /**
     * @param  array{date: Carbon, time: ?string}  $due
     * @return 'sent'|'skip'|'noop'
     */
    private function processDelivery(
        ReminderDelivery $delivery,
        Task $task,
        array $due,
        int $familyId,
        ShareAccess $access,
        string $occurrenceKey,
        CarbonImmutable $nowUtc,
    ): string {
        // Snooze wake: only that user, and only while they still may see the list.
        if ($delivery->series === ReminderDelivery::SERIES_SNOOZE) {
            $user = User::whereKey($delivery->user_id)->first();
            $stillAllowed = $user
                && $task->list
                && $user->families()->whereKey($familyId)->exists()
                && $access->canView($user, $task->list);
            if (! $stillAllowed) {
                $this->markDelivery($delivery, ReminderDelivery::STATUS_CANCELLED);
                if ($user) {
                    ReminderSnooze::clearFor((int) $task->id, (int) $user->id, $occurrenceKey);
                }

                return 'skip';
            }
            $recipients = collect([$user]);
        } else {
            $recipients = $this->recipients($task, $familyId, $access);
        }

        $url = '/m/tasks/lists/'.$task->task_list_id;

        if ($recipients->isEmpty()) {
            $this->markDelivery($delivery, ReminderDelivery::STATUS_SENT);
            $this->mirrorLegacyStamp($delivery, $occurrenceKey);

            return 'sent';
        }

        $pendingLeft = false;
        $anySent = false;

        foreach ($recipients as $user) {
            $existing = ReminderRecipientState::withoutGlobalScopes()
                ->where('delivery_id', $delivery->id)
                ->where('user_id', $user->id)
                ->first();
            if ($existing && in_array($existing->status, [
                ReminderRecipientState::STATUS_SENT,
                ReminderRecipientState::STATUS_SKIPPED,
                ReminderRecipientState::STATUS_SUPPRESSED,
                ReminderRecipientState::STATUS_CANCELLED,
            ], true)) {
                continue;
            }

            // Suppress scheduled series while a snooze row exists for this user + occurrence.
            // Keep suppressing after until_at so the expiry tick coalesces into the wake only
            // (the row is cleared after a successful snooze-wake send).
            if ($delivery->series !== ReminderDelivery::SERIES_SNOOZE) {
                if (ReminderSnooze::blockingFor((int) $task->id, (int) $user->id, $occurrenceKey)) {
                    $this->upsertRecipient($delivery, $user, ReminderRecipientState::STATUS_SUPPRESSED);

                    continue;
                }
            }

            [$title, $body] = $this->copy($task, $due, (string) ($user->locale ?? 'en'), $delivery);
            $locale = (string) ($user->locale ?? 'en');
            $data = [
                'kind' => 'task_reminder',
                'taskId' => (int) $task->id,
                'listId' => (int) $task->task_list_id,
                'occurrenceKey' => $occurrenceKey,
                // Confirm URL for SW actions — GET never mutates; the page requires an explicit POST.
                'confirmSnooze' => '/m/task-reminders/action?a=snooze_15&task='.$task->id.'&occ='.rawurlencode($occurrenceKey),
                'confirmDone' => '/m/task-reminders/action?a=mark_done&task='.$task->id.'&occ='.rawurlencode($occurrenceKey),
            ];
            $actions = [
                [
                    'action' => 'snooze_15',
                    'title' => strtr(Translations::get('task_reminders.push_action_snooze', $locale), [':minutes' => '15']),
                ],
                [
                    'action' => 'mark_done',
                    'title' => Translations::get('task_reminders.push_action_done', $locale),
                ],
            ];
            if ($existing && ! ChannelLedger::due($existing)) {
                $pendingLeft = true;

                continue;
            }
            $result = Notify::deliver($user, 'tasks', $title, $body, $url, $data, $actions, ChannelLedger::prior($existing));
            if (! $result->stopped()) {
                $this->upsertRecipient($delivery, $user, ReminderRecipientState::STATUS_PENDING, $result);
                $pendingLeft = true;

                continue;
            }

            $this->upsertRecipient($delivery, $user, ReminderRecipientState::STATUS_SENT, $result);
            $anySent = true;

            // After a successful snooze wake, drop the snooze row without cancelling this delivery
            // (coalesce complete — stamp happens below while status is still pending).
            if ($delivery->series === ReminderDelivery::SERIES_SNOOZE) {
                ReminderSnooze::clearFor((int) $task->id, (int) $user->id, $occurrenceKey, cancelWake: false);
            }
        }

        if ($pendingLeft) {
            return 'skip';
        }

        // All recipients terminal (sent and/or suppressed).
        $this->markDelivery($delivery, ReminderDelivery::STATUS_SENT);
        $this->mirrorLegacyStamp($delivery, $occurrenceKey);

        return $anySent || $recipients->isNotEmpty() ? 'sent' : 'noop';
    }

    private function mirrorLegacyStamp(ReminderDelivery $delivery, string $occurrenceKey): void
    {
        ReminderRule::withoutGlobalScopes()->where('id', $delivery->rule_id)->update([
            'reminded_for' => $occurrenceKey,
            'last_sent_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function upsertRecipient(ReminderDelivery $delivery, User $user, string $status, ?ChannelDeliveryResult $result = null): void
    {
        ReminderRecipientState::withoutGlobalScopes()->updateOrCreate(
            [
                'delivery_id' => $delivery->id,
                'user_id' => $user->id,
            ],
            [
                'family_id' => $delivery->family_id,
                'status' => $status,
                'sent_at' => $status === ReminderRecipientState::STATUS_SENT ? now() : null,
            ] + ($result ? ChannelLedger::stamp($result) : []),
        );
    }

    private function markDelivery(ReminderDelivery $delivery, string $status): void
    {
        ReminderDelivery::withoutGlobalScopes()
            ->where('id', $delivery->id)
            ->where('status', ReminderDelivery::STATUS_PENDING)
            ->update([
                'status' => $status,
                'sent_at' => $status === ReminderDelivery::STATUS_SENT ? now() : null,
                'updated_at' => now(),
            ]);
        $delivery->status = $status;
    }

    /** @return Collection<int, User> */
    private function recipients(Task $task, int $familyId, ShareAccess $access): Collection
    {
        $list = $task->list;
        if ($task->assigned_to) {
            $assignee = User::whereKey($task->assigned_to)->first();
            $inFamily = $assignee && $assignee->families()->whereKey($familyId)->exists();
            if ($inFamily && $access->canView($assignee, $list)) {
                return collect([$assignee]);
            }

            return collect();
        }

        return Notify::accessibleUsers($list);
    }

    /** @param  array{date: Carbon, time: ?string}  $due */
    private function copy(Task $task, array $due, string $locale, ReminderDelivery $delivery): array
    {
        $when = $due['date']->copy()->locale($locale)->translatedFormat('M j');
        $title = strtr(Translations::get('task_reminders.push_title', $locale), [':title' => $task->title]);
        $body = $due['time']
            ? strtr(Translations::get('task_reminders.push_body_timed', $locale), [':when' => $when, ':time' => $due['time']])
            : strtr(Translations::get('task_reminders.push_body', $locale), [':when' => $when]);

        return [$title, $body];
    }
}
