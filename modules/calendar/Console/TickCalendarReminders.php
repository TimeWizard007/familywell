<?php

namespace Modules\Calendar\Console;

use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Calendar\CalendarEvent;
use Modules\Calendar\CalendarEventReminderMute;
use Modules\Calendar\CalendarEventSharedReminder;
use Modules\Calendar\CalendarEventSharedReminderMute;
use Modules\Calendar\CalendarEventUserReminder;
use Modules\Calendar\CalendarReminderDelivery;
use Modules\Calendar\CalendarReminderMail;
use Modules\Calendar\CalendarReminderPlanner;
use Modules\Calendar\CalendarReminderRecipientState;
use Modules\Calendar\CalendarReminders;
use Modules\Calendar\CalendarReminderSettings;
use Modules\Calendar\CalendarSharedReminders;
use Modules\Notifications\ChannelLedger;
use Modules\Notifications\Notify;

class TickCalendarReminders extends Command
{
    protected $signature = 'calendar-reminders:tick';

    protected $description = 'Send due Calendar event reminders and stamp the ledger';

    public function handle(ModuleRegistry $modules, ShareAccess $access): int
    {
        $prior = CurrentFamily::id();
        $sent = 0;
        $skipped = 0;
        try {
            CalendarReminderPlanner::planAll();
            $nowUtc = CarbonImmutable::now('UTC');
            CalendarReminderDelivery::withoutGlobalScopes()
                ->where('status', CalendarReminderDelivery::STATUS_PENDING)
                ->where('fire_at', '<=', $nowUtc)
                ->orderBy('id')
                ->chunkById(100, function ($rows) use ($modules, $access, $nowUtc, &$sent, &$skipped) {
                    foreach ($rows as $delivery) {
                        try {
                            $result = $this->process($delivery, $modules, $access, $nowUtc);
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
        $this->info("Calendar reminders: {$sent} sent, {$skipped} skipped.");

        return self::SUCCESS;
    }

    /** @return 'sent'|'skip'|'noop' */
    private function process(CalendarReminderDelivery $delivery, ModuleRegistry $modules, ShareAccess $access, CarbonImmutable $nowUtc): string
    {
        return DB::transaction(function () use ($delivery, $modules, $access, $nowUtc) {
            $locked = CalendarReminderDelivery::withoutGlobalScopes()->whereKey($delivery->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== CalendarReminderDelivery::STATUS_PENDING) {
                return 'noop';
            }
            $familyId = (int) $locked->family_id;
            if (! $modules->isEnabled('calendar', $familyId)) {
                $this->mark($locked, CalendarReminderDelivery::STATUS_SKIPPED);

                return 'skip';
            }
            CurrentFamily::set($familyId);

            if ($locked->fire_at && CarbonImmutable::parse($locked->fire_at)->utc()->lt($nowUtc->subHours(CalendarReminders::CATCH_UP_HOURS))) {
                $this->mark($locked, CalendarReminderDelivery::STATUS_SKIPPED);

                return 'skip';
            }

            $event = CalendarEvent::withoutGlobalScopes()->withTrashed()->find($locked->event_id);
            $user = User::whereKey($locked->user_id)->first();
            $personal = $locked->reminder_id ? CalendarEventUserReminder::withoutGlobalScopes()->find($locked->reminder_id) : null;
            $shared = $locked->shared_reminder_id ? CalendarEventSharedReminder::withoutGlobalScopes()->find($locked->shared_reminder_id) : null;
            if (! $event || $event->trashed() || ! $user || (! $personal && ! $shared)) {
                $this->mark($locked, CalendarReminderDelivery::STATUS_CANCELLED);

                return 'skip';
            }
            if ($shared && ! in_array((int) $user->id, CalendarSharedReminders::eligibleRecipientIds($event, $shared), true)) {
                $this->mark($locked, CalendarReminderDelivery::STATUS_CANCELLED);

                return 'skip';
            }
            if (! CalendarReminders::stillAllowed($user, $event, $access, $familyId)) {
                $this->mark($locked, CalendarReminderDelivery::STATUS_CANCELLED);

                return 'skip';
            }
            $settings = CalendarReminderSettings::withoutGlobalScopes()
                ->where('family_id', $familyId)->where('user_id', $user->id)->first();
            $eventMuted = CalendarEventReminderMute::withoutGlobalScopes()
                ->where('event_id', $event->id)->where('user_id', $user->id)->exists();
            $sharedMuted = $shared && CalendarEventSharedReminderMute::withoutGlobalScopes()
                ->where('event_id', $event->id)->where('user_id', $user->id)->exists();
            if (($settings?->muted) || $eventMuted || $sharedMuted) {
                $this->mark($locked, CalendarReminderDelivery::STATUS_SKIPPED);

                return 'skip';
            }

            if ($this->equivalentAlreadySent($locked)) {
                $this->mark($locked, CalendarReminderDelivery::STATUS_SENT);

                return 'noop';
            }

            $state = CalendarReminderRecipientState::withoutGlobalScopes()
                ->where('delivery_id', $locked->id)->where('user_id', $user->id)->first();
            if ($state && in_array($state->status, [
                CalendarReminderRecipientState::STATUS_SENT,
                CalendarReminderRecipientState::STATUS_SKIPPED,
                CalendarReminderRecipientState::STATUS_CANCELLED,
            ], true)) {
                $this->mark($locked, CalendarReminderDelivery::STATUS_SENT);

                return 'noop';
            }
            if ($state && ! ChannelLedger::due($state) && ! $this->emailDue($state)) {
                return 'skip';
            }

            $offset = (int) ($personal?->offset_minutes ?? $shared?->offset_minutes ?? 0);
            $wantInApp = (bool) ($settings->channel_in_app ?? true);
            $wantPush = (bool) ($settings->channel_push ?? true);
            $wantEmail = (bool) ($settings->channel_email ?? false);
            if ($shared) {
                $wantInApp = $wantInApp && (bool) $shared->channel_in_app;
                $wantPush = $wantPush && (bool) $shared->channel_push;
                $wantEmail = $wantEmail && (bool) $shared->channel_email;
            }
            if (! $user->wantsPush('calendar_reminders')) {
                $wantPush = false;
            }

            $locale = (string) ($user->locale ?? 'en');
            $private = $event->visibility() === 'private';
            $title = $private
                ? Translations::get('calendar.reminder_private_title', $locale)
                : strtr(Translations::get('calendar.reminder_push_title', $locale), [':title' => $event->title]);
            $when = $event->start_time
                ? substr((string) $event->start_time, 0, 5)
                : Translations::get('calendar.all_day', $locale);
            $body = $private
                ? Translations::get('calendar.reminder_private_preview', $locale)
                : strtr(Translations::get('calendar.reminder_push_body', $locale), [
                    ':when' => $when,
                    ':date' => $locked->occurrence_key,
                ]);

            $prior = ChannelLedger::prior($state);
            $result = null;
            if ($wantInApp || $wantPush) {
                $result = Notify::deliver(
                    $user,
                    'calendar_reminders',
                    $title,
                    $body,
                    $event->url(),
                    ['kind' => 'calendar_reminder', 'eventId' => (int) $event->id, 'occurrenceKey' => $locked->occurrence_key],
                    [],
                    $prior,
                    ['in_app' => $wantInApp, 'push' => $wantPush],
                );
            }

            $email = [
                'status' => $state?->email_status ?? 'skipped',
                'attempts' => (int) ($state?->email_attempts ?? 0),
                'next_retry_at' => null,
                'error' => $state?->last_email_error,
            ];
            if ($wantEmail) {
                $email = CalendarReminderMail::send($user, $event, $locked, $offset, [
                    'email_status' => $state?->email_status,
                    'email_attempts' => $state?->email_attempts,
                ]);
            } elseif (! $state?->email_status) {
                $email = ['status' => 'skipped', 'attempts' => 0, 'next_retry_at' => null, 'error' => null];
            }

            $pushOpen = $result && ! $result->stopped();
            $emailOpen = $wantEmail && ($email['status'] ?? '') === 'temporary_failure';
            $stamp = [
                'email_status' => $email['status'],
                'email_attempts' => $email['attempts'],
                'last_email_error' => $email['error'],
            ];
            if ($emailOpen && empty($stamp['next_retry_at'] ?? null) && ! empty($email['next_retry_at'])) {
                $stamp['next_retry_at'] = $email['next_retry_at'];
            }
            if ($pushOpen || $emailOpen) {
                $this->upsertState($locked, $user, CalendarReminderRecipientState::STATUS_PENDING, $result, $stamp);

                return 'skip';
            }
            $this->upsertState($locked, $user, CalendarReminderRecipientState::STATUS_SENT, $result, $stamp);
            $this->mark($locked, CalendarReminderDelivery::STATUS_SENT);

            return 'sent';
        });
    }

    private function equivalentAlreadySent(CalendarReminderDelivery $delivery): bool
    {
        return CalendarReminderDelivery::withoutGlobalScopes()
            ->where('event_id', $delivery->event_id)
            ->where('user_id', $delivery->user_id)
            ->where('occurrence_key', $delivery->occurrence_key)
            ->where('fire_at', $delivery->fire_at)
            ->where('status', CalendarReminderDelivery::STATUS_SENT)
            ->where('id', '!=', $delivery->id)
            ->exists();
    }

    private function emailDue(?CalendarReminderRecipientState $state): bool
    {
        return ($state?->email_status ?? null) === 'temporary_failure';
    }

    private function mark(CalendarReminderDelivery $delivery, string $status): void
    {
        CalendarReminderDelivery::withoutGlobalScopes()
            ->where('id', $delivery->id)
            ->where('status', CalendarReminderDelivery::STATUS_PENDING)
            ->update([
                'status' => $status,
                'sent_at' => $status === CalendarReminderDelivery::STATUS_SENT ? now() : null,
                'updated_at' => now(),
            ]);
    }

    private function upsertState(CalendarReminderDelivery $delivery, User $user, string $status, $result, array $email): void
    {
        $ledger = $result ? ChannelLedger::stamp($result) : [
            'in_app_status' => 'skipped',
            'in_app_notification_id' => null,
            'push_status' => 'skipped',
            'push_attempts' => 0,
            'next_retry_at' => $email['next_retry_at'] ?? null,
            'last_push_error' => null,
        ];
        if (! empty($email['next_retry_at']) && empty($ledger['next_retry_at'])) {
            $ledger['next_retry_at'] = $email['next_retry_at'];
        }
        CalendarReminderRecipientState::withoutGlobalScopes()->updateOrCreate(
            ['delivery_id' => $delivery->id, 'user_id' => $user->id],
            [
                'family_id' => $delivery->family_id,
                'status' => $status,
                'sent_at' => $status === CalendarReminderRecipientState::STATUS_SENT ? now() : null,
            ] + $ledger + [
                'email_status' => $email['email_status'],
                'email_attempts' => $email['email_attempts'],
                'last_email_error' => $email['last_email_error'],
            ],
        );
    }
}
