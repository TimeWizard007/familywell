<?php

namespace Modules\Calendar;

use App\Support\Tenancy\FamilyClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;

final class CalendarReminderPlanner
{
    public static function planAll(): void
    {
        if (! CalendarReminders::schemaReady()) {
            return;
        }
        $eventIds = CalendarEventUserReminder::withoutGlobalScopes()->distinct()->pluck('event_id');
        if (CalendarSharedReminders::schemaReady()) {
            $eventIds = $eventIds->merge(CalendarEventSharedReminder::withoutGlobalScopes()->distinct()->pluck('event_id'));
        }
        foreach ($eventIds->unique()->sort()->values() as $eventId) {
            $event = CalendarEvent::withoutGlobalScopes()->find($eventId);
            if ($event) {
                self::planEvent($event);
            }
        }
    }

    public static function planEvent(CalendarEvent $event): void
    {
        if (! CalendarReminders::schemaReady() || $event->trashed()) {
            self::cancelPendingForEvent((int) $event->id);

            return;
        }
        $familyId = (int) $event->family_id;
        $tz = FamilyClock::zone($familyId);
        $nowUtc = CarbonImmutable::now('UTC');
        $today = FamilyClock::today($familyId);
        $from = CarbonImmutable::parse($today)->subDays(2)->toDateString();
        $to = CarbonImmutable::parse($today)->addDays(30)->toDateString();
        $starts = Occurrences::starts(
            $event->start_date->toDateString(),
            $event->end_date->toDateString(),
            (string) $event->repeat,
            (int) $event->repeat_interval,
            $event->repeat_until?->toDateString(),
            $from,
            $to,
        );

        $reminders = CalendarEventUserReminder::withoutGlobalScopes()->where('event_id', $event->id)->get();
        $wanted = [];
        foreach ($reminders as $reminder) {
            $settings = CalendarReminderSettings::withoutGlobalScopes()
                ->where('family_id', $familyId)
                ->where('user_id', $reminder->user_id)
                ->first();
            $hour = (int) ($settings->all_day_hour ?? CalendarReminderSettings::DEFAULT_ALL_DAY_HOUR);
            foreach ($starts as $start) {
                $fire = CalendarReminders::fireAt($event, $start, (int) $reminder->offset_minutes, $hour, $tz);
                $key = self::deliveryKey((int) $reminder->id, $start);
                $wanted[$key] = true;
                if ($fire->lt(CarbonImmutable::parse($reminder->created_at)->utc())) {
                    continue; // adding a reminder must not send a historical notice
                }
                if ($fire->lt($nowUtc->subHours(CalendarReminders::CATCH_UP_HOURS))) {
                    continue;
                }
                self::ensurePending($reminder, $event, $start, $fire, $key);
            }
        }

        if (CalendarSharedReminders::schemaReady()) {
            $shared = CalendarEventSharedReminder::withoutGlobalScopes()->where('event_id', $event->id)->get();
            foreach ($shared as $reminder) {
                foreach (CalendarSharedReminders::eligibleRecipientIds($event, $reminder) as $userId) {
                    $settings = CalendarReminderSettings::withoutGlobalScopes()
                        ->where('family_id', $familyId)
                        ->where('user_id', $userId)
                        ->first();
                    $hour = (int) ($settings->all_day_hour ?? CalendarReminderSettings::DEFAULT_ALL_DAY_HOUR);
                    foreach ($starts as $start) {
                        $fire = CalendarReminders::fireAt($event, $start, (int) $reminder->offset_minutes, $hour, $tz);
                        $key = self::sharedDeliveryKey((int) $reminder->id, $userId, $start);
                        $wanted[$key] = true;
                        if ($fire->lt(CarbonImmutable::parse($reminder->created_at)->utc())) {
                            continue;
                        }
                        if ($fire->lt($nowUtc->subHours(CalendarReminders::CATCH_UP_HOURS))) {
                            continue;
                        }
                        self::ensureSharedPending($reminder, $event, $userId, $start, $fire, $key);
                    }
                }
            }
        }

        $pending = CalendarReminderDelivery::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('status', CalendarReminderDelivery::STATUS_PENDING)
            ->get();
        foreach ($pending as $delivery) {
            if (! isset($wanted[$delivery->delivery_key])) {
                $delivery->forceFill(['status' => CalendarReminderDelivery::STATUS_CANCELLED])->save();
            }
        }
    }

    public static function replanUser(int $userId, int $familyId): void
    {
        $eventIds = CalendarEventUserReminder::withoutGlobalScopes()
            ->where('user_id', $userId)
            ->where('family_id', $familyId)
            ->pluck('event_id')
            ->unique();
        foreach ($eventIds as $eventId) {
            $event = CalendarEvent::withoutGlobalScopes()->find($eventId);
            if ($event) {
                self::planEvent($event);
            }
        }
    }

    public static function cancelPendingForEvent(int $eventId): void
    {
        if (! CalendarReminders::schemaReady()) {
            return;
        }
        CalendarReminderDelivery::withoutGlobalScopes()
            ->where('event_id', $eventId)
            ->where('status', CalendarReminderDelivery::STATUS_PENDING)
            ->update(['status' => CalendarReminderDelivery::STATUS_CANCELLED, 'updated_at' => now()]);
    }

    public static function cancelPendingForUserEvent(int $eventId, int $userId): void
    {
        CalendarReminderDelivery::withoutGlobalScopes()
            ->where('event_id', $eventId)
            ->where('user_id', $userId)
            ->where('status', CalendarReminderDelivery::STATUS_PENDING)
            ->update(['status' => CalendarReminderDelivery::STATUS_CANCELLED, 'updated_at' => now()]);
    }

    public static function deliveryKey(int $reminderId, string $occurrenceKey): string
    {
        return 'cer:'.$reminderId.':'.$occurrenceKey;
    }

    public static function sharedDeliveryKey(int $sharedReminderId, int $userId, string $occurrenceKey): string
    {
        return 'ces:'.$sharedReminderId.':'.$userId.':'.$occurrenceKey;
    }

    private static function ensurePending(
        CalendarEventUserReminder $reminder,
        CalendarEvent $event,
        string $occurrenceKey,
        CarbonImmutable $fireUtc,
        string $key,
    ): void {
        $existing = CalendarReminderDelivery::withoutGlobalScopes()->where('delivery_key', $key)->first();
        if ($existing) {
            if ($existing->status === CalendarReminderDelivery::STATUS_SENT) {
                return;
            }
            $existing->forceFill([
                'fire_at' => $fireUtc,
                'status' => CalendarReminderDelivery::STATUS_PENDING,
                'sent_at' => null,
            ])->save();

            return;
        }
        try {
            CalendarReminderDelivery::withoutGlobalScopes()->create([
                'family_id' => $event->family_id,
                'event_id' => $event->id,
                'reminder_id' => $reminder->id,
                'user_id' => $reminder->user_id,
                'occurrence_key' => $occurrenceKey,
                'delivery_key' => $key,
                'fire_at' => $fireUtc,
                'status' => CalendarReminderDelivery::STATUS_PENDING,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Concurrent planner already inserted this delivery.
        }
    }

    private static function ensureSharedPending(
        CalendarEventSharedReminder $reminder,
        CalendarEvent $event,
        int $userId,
        string $occurrenceKey,
        CarbonImmutable $fireUtc,
        string $key,
    ): void {
        $existing = CalendarReminderDelivery::withoutGlobalScopes()->where('delivery_key', $key)->first();
        if ($existing) {
            if ($existing->status === CalendarReminderDelivery::STATUS_SENT) {
                return;
            }
            $existing->forceFill([
                'fire_at' => $fireUtc,
                'status' => CalendarReminderDelivery::STATUS_PENDING,
                'sent_at' => null,
            ])->save();

            return;
        }
        try {
            CalendarReminderDelivery::withoutGlobalScopes()->create([
                'family_id' => $event->family_id,
                'event_id' => $event->id,
                'reminder_id' => null,
                'shared_reminder_id' => $reminder->id,
                'user_id' => $userId,
                'occurrence_key' => $occurrenceKey,
                'delivery_key' => $key,
                'fire_at' => $fireUtc,
                'status' => CalendarReminderDelivery::STATUS_PENDING,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Concurrent planner already inserted this delivery.
        }
    }
}
