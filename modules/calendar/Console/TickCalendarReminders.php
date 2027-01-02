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
use Modules\Calendar\CalendarEventUserReminder;
use Modules\Calendar\CalendarReminderDelivery;
use Modules\Calendar\CalendarReminderPlanner;
use Modules\Calendar\CalendarReminderRecipientState;
use Modules\Calendar\CalendarReminders;
use Modules\Calendar\CalendarReminderSettings;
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
            $reminder = CalendarEventUserReminder::withoutGlobalScopes()->find($locked->reminder_id);
            $user = User::whereKey($locked->user_id)->first();
            if (! $event || $event->trashed() || ! $reminder || ! $user) {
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
            if (($settings?->muted) || $eventMuted) {
                $this->mark($locked, CalendarReminderDelivery::STATUS_SKIPPED);

                return 'skip';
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
            if ($state && ! ChannelLedger::due($state)) {
                return 'skip';
            }

            $locale = (string) ($user->locale ?? 'en');
            $title = strtr(Translations::get('calendar.reminder_push_title', $locale), [':title' => $event->title]);
            $when = $event->start_time
                ? substr((string) $event->start_time, 0, 5)
                : Translations::get('calendar.all_day', $locale);
            $body = strtr(Translations::get('calendar.reminder_push_body', $locale), [
                ':when' => $when,
                ':date' => $locked->occurrence_key,
            ]);
            $result = Notify::deliver(
                $user,
                'calendar_reminders',
                $title,
                $body,
                $event->url(),
                ['kind' => 'calendar_reminder', 'eventId' => (int) $event->id, 'occurrenceKey' => $locked->occurrence_key],
                [],
                ChannelLedger::prior($state),
            );
            if (! $result->stopped()) {
                $this->upsertState($locked, $user, CalendarReminderRecipientState::STATUS_PENDING, $result);

                return 'skip';
            }
            $this->upsertState($locked, $user, CalendarReminderRecipientState::STATUS_SENT, $result);
            $this->mark($locked, CalendarReminderDelivery::STATUS_SENT);

            return 'sent';
        });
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

    private function upsertState(CalendarReminderDelivery $delivery, User $user, string $status, $result): void
    {
        CalendarReminderRecipientState::withoutGlobalScopes()->updateOrCreate(
            ['delivery_id' => $delivery->id, 'user_id' => $user->id],
            [
                'family_id' => $delivery->family_id,
                'status' => $status,
                'sent_at' => $status === CalendarReminderRecipientState::STATUS_SENT ? now() : null,
            ] + ChannelLedger::stamp($result),
        );
    }
}
