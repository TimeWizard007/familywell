<?php

namespace Modules\Calendar;

use App\Models\User;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class CalendarReminders
{
    public const MAX_PER_EVENT = 5;

    public const MAX_OFFSET = 40320; // 4 weeks

    public const CATCH_UP_HOURS = 24;

    /** @var list<int> */
    public const PRESETS = [0, 5, 15, 30, 60, 120, 1440, 10080, 20160];

    public static function schemaReady(): bool
    {
        return Schema::hasTable('calendar_event_user_reminders');
    }

    /** @return list<int> */
    public static function normalizeOffsets(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $value) {
            if (! is_numeric($value)) {
                continue;
            }
            $n = (int) $value;
            if ($n < 0 || $n > self::MAX_OFFSET) {
                continue;
            }
            $out[$n] = $n;
        }
        $out = array_values($out);
        sort($out);

        return $out;
    }

    /** @return list<int> */
    public static function validatedOffsets(mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }
        if (! is_array($raw)) {
            throw ValidationException::withMessages(['offsets' => 'offsets']);
        }
        if (count($raw) > self::MAX_PER_EVENT) {
            throw ValidationException::withMessages(['offsets' => 'offsets']);
        }
        $out = [];
        foreach ($raw as $value) {
            if (! is_numeric($value) || (int) $value != $value || (int) $value < 0 || (int) $value > self::MAX_OFFSET) {
                throw ValidationException::withMessages(['offsets' => 'offsets']);
            }
            $out[(int) $value] = (int) $value;
        }
        $out = array_values($out);
        sort($out);

        return $out;
    }

    /** @return array{offsets: list<int>, muted: bool, allDayHour: int, presets: list<int>} */
    public static function payload(CalendarEvent $event, User $user): array
    {
        if (! self::schemaReady()) {
            return ['offsets' => [], 'muted' => false, 'allDayHour' => CalendarReminderSettings::DEFAULT_ALL_DAY_HOUR, 'presets' => self::PRESETS];
        }
        $offsets = CalendarEventUserReminder::query()
            ->where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->orderBy('offset_minutes')
            ->pluck('offset_minutes')
            ->map(fn ($n) => (int) $n)
            ->all();

        return [
            'offsets' => $offsets,
            'muted' => CalendarEventReminderMute::query()->where('event_id', $event->id)->where('user_id', $user->id)->exists(),
            'allDayHour' => (int) CalendarReminderSettings::forUser($user)->all_day_hour,
            'presets' => self::PRESETS,
        ];
    }

    public static function applyDefaults(CalendarEvent $event, User $user): void
    {
        if (! self::schemaReady()) {
            return;
        }
        $settings = CalendarReminderSettings::forUser($user, (int) $event->family_id);
        $offsets = self::normalizeOffsets($settings->default_offsets ?? []);
        if ($offsets === []) {
            return;
        }
        self::replace($event, $user, $offsets, false);
    }

    /** @param  list<int>  $offsets */
    public static function replace(CalendarEvent $event, User $user, array $offsets, bool $muted): void
    {
        $familyId = (int) ($event->family_id ?: CurrentFamily::id());
        DB::transaction(function () use ($event, $user, $offsets, $muted, $familyId) {
            CalendarEventUserReminder::query()->where('event_id', $event->id)->where('user_id', $user->id)->delete();
            foreach ($offsets as $offset) {
                CalendarEventUserReminder::query()->create([
                    'family_id' => $familyId,
                    'event_id' => $event->id,
                    'user_id' => $user->id,
                    'offset_minutes' => $offset,
                ]);
            }
            $mute = CalendarEventReminderMute::query()->where('event_id', $event->id)->where('user_id', $user->id);
            if ($muted) {
                CalendarEventReminderMute::query()->firstOrCreate([
                    'event_id' => $event->id,
                    'user_id' => $user->id,
                ], ['family_id' => $familyId]);
            } else {
                $mute->delete();
            }
        });
        CalendarReminderPlanner::cancelPendingForUserEvent((int) $event->id, (int) $user->id);
        CalendarReminderPlanner::planEvent($event->fresh() ?? $event);
    }

    public static function referenceInstant(CalendarEvent $event, string $occurrenceStart, int $allDayHour, string $timezone): CarbonImmutable
    {
        if ($event->start_time) {
            return CarbonImmutable::parse($occurrenceStart.' '.substr((string) $event->start_time, 0, 5), $timezone);
        }
        $hour = max(0, min(23, $allDayHour));

        return CarbonImmutable::parse(sprintf('%s %02d:00:00', $occurrenceStart, $hour), $timezone);
    }

    public static function fireAt(CalendarEvent $event, string $occurrenceStart, int $offsetMinutes, int $allDayHour, string $timezone): CarbonImmutable
    {
        return self::referenceInstant($event, $occurrenceStart, $allDayHour, $timezone)
            ->subMinutes($offsetMinutes)
            ->utc();
    }

    public static function stillAllowed(User $user, CalendarEvent $event, ShareAccess $access, int $familyId): bool
    {
        return $user->families()->whereKey($familyId)->exists()
            && $access->canView($user, $event);
    }

    public static function familyZone(int $familyId): string
    {
        return FamilyClock::zone($familyId);
    }
}
