<?php

namespace Modules\Calendar;

use App\Models\Family;
use App\Models\User;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class CalendarSharedReminders
{
    public const MAX_PER_EVENT = 5;

    /** @return array{shared: list<array<string, mixed>>, sharedMuted: bool, canConfigure: bool} */
    public static function payload(CalendarEvent $event, User $user): array
    {
        if (! CalendarReminders::schemaReady() || ! self::schemaReady()) {
            return ['shared' => [], 'sharedMuted' => false, 'canConfigure' => false];
        }
        $rows = CalendarEventSharedReminder::query()->where('event_id', $event->id)->orderBy('offset_minutes')->get();

        return [
            'shared' => $rows->map(fn (CalendarEventSharedReminder $row) => [
                'id' => $row->id,
                'offset' => (int) $row->offset_minutes,
                'recipientMode' => $row->recipient_mode,
                'recipientIds' => $row->recipients()->pluck('user_id')->map(fn ($id) => (int) $id)->all(),
                'channels' => [
                    'in_app' => (bool) $row->channel_in_app,
                    'push' => (bool) $row->channel_push,
                    'email' => (bool) $row->channel_email,
                ],
            ])->values()->all(),
            'sharedMuted' => CalendarEventSharedReminderMute::query()->where('event_id', $event->id)->where('user_id', $user->id)->exists(),
            'canConfigure' => app(ShareAccess::class)->canEdit($user, $event) || (int) $event->created_by === (int) $user->id,
        ];
    }

    public static function schemaReady(): bool
    {
        return Schema::hasTable('calendar_event_shared_reminders');
    }

    public static function replace(CalendarEvent $event, User $actor, mixed $raw): void
    {
        if (! self::schemaReady()) {
            return;
        }
        $items = self::validated($event, $actor, $raw);
        $familyId = (int) ($event->family_id ?: CurrentFamily::id());
        DB::transaction(function () use ($event, $actor, $items, $familyId) {
            CalendarEventSharedReminder::query()->where('event_id', $event->id)->delete();
            foreach ($items as $item) {
                $row = CalendarEventSharedReminder::query()->create([
                    'family_id' => $familyId,
                    'event_id' => $event->id,
                    'created_by' => $actor->id,
                    'offset_minutes' => $item['offset'],
                    'recipient_mode' => $item['recipient_mode'],
                    'channel_in_app' => $item['channels']['in_app'],
                    'channel_push' => $item['channels']['push'],
                    'channel_email' => $item['channels']['email'],
                ]);
                foreach ($item['recipient_ids'] as $id) {
                    CalendarEventSharedReminderRecipient::query()->create([
                        'family_id' => $familyId,
                        'shared_reminder_id' => $row->id,
                        'user_id' => $id,
                    ]);
                }
            }
        });
        CalendarReminderPlanner::cancelPendingForEvent((int) $event->id);
        CalendarReminderPlanner::planEvent($event->fresh() ?? $event);
    }

    public static function mute(CalendarEvent $event, User $user, bool $muted): void
    {
        if (! self::schemaReady()) {
            return;
        }
        $familyId = (int) ($event->family_id ?: CurrentFamily::id());
        if ($muted) {
            CalendarEventSharedReminderMute::query()->firstOrCreate(
                ['event_id' => $event->id, 'user_id' => $user->id],
                ['family_id' => $familyId],
            );
        } else {
            CalendarEventSharedReminderMute::query()->where('event_id', $event->id)->where('user_id', $user->id)->delete();
        }
        CalendarReminderPlanner::cancelPendingForUserEvent((int) $event->id, (int) $user->id);
        CalendarReminderPlanner::planEvent($event->fresh() ?? $event);
    }

    /** @return list<int> */
    public static function eligibleRecipientIds(CalendarEvent $event, CalendarEventSharedReminder $reminder): array
    {
        $access = app(ShareAccess::class);
        $family = Family::find($event->family_id);
        if (! $family) {
            return [];
        }
        $ownerId = (int) $event->created_by;
        $members = $family->members()->get();
        $wanted = match ($reminder->recipient_mode) {
            CalendarEventSharedReminder::MODE_ME => [$ownerId],
            CalendarEventSharedReminder::MODE_FAMILY => $members->pluck('id')->map(fn ($id) => (int) $id)->all(),
            default => $reminder->recipients()->pluck('user_id')->map(fn ($id) => (int) $id)->all(),
        };
        if ($event->visibility() === CalendarEventVisibility::PRIVATE) {
            $wanted = array_values(array_intersect($wanted, [$ownerId]));
        }
        $out = [];
        foreach ($members as $member) {
            if (! in_array((int) $member->id, $wanted, true)) {
                continue;
            }
            if ($access->canView($member, $event)) {
                $out[] = (int) $member->id;
            }
        }

        return $out;
    }

    /**
     * @return list<array{offset: int, recipient_mode: string, recipient_ids: list<int>, channels: array{in_app: bool, push: bool, email: bool}}>
     */
    private static function validated(CalendarEvent $event, User $actor, mixed $raw): array
    {
        if ($raw === null) {
            return [];
        }
        if (! is_array($raw)) {
            throw ValidationException::withMessages(['shared_reminders' => 'shared_reminders']);
        }
        if (count($raw) > self::MAX_PER_EVENT) {
            throw ValidationException::withMessages(['shared_reminders' => 'shared_reminders']);
        }
        $out = [];
        $seen = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages(['shared_reminders' => 'shared_reminders']);
            }
            $offset = $item['offset'] ?? $item['offset_minutes'] ?? null;
            if (! is_numeric($offset) || (int) $offset != $offset || (int) $offset < 0 || (int) $offset > CalendarReminders::MAX_OFFSET) {
                throw ValidationException::withMessages(['shared_reminders' => 'shared_reminders']);
            }
            $mode = (string) ($item['recipient_mode'] ?? $item['recipientMode'] ?? CalendarEventSharedReminder::MODE_ME);
            if (! in_array($mode, [CalendarEventSharedReminder::MODE_ME, CalendarEventSharedReminder::MODE_FAMILY, CalendarEventSharedReminder::MODE_SELECTED], true)) {
                throw ValidationException::withMessages(['shared_reminders' => 'shared_reminders']);
            }
            if ($event->visibility() === CalendarEventVisibility::PRIVATE) {
                $mode = CalendarEventSharedReminder::MODE_ME;
            }
            $channels = $item['channels'] ?? [];
            $normalized = [
                'in_app' => (bool) ($channels['in_app'] ?? true),
                'push' => (bool) ($channels['push'] ?? true),
                'email' => (bool) ($channels['email'] ?? false),
            ];
            if (! $normalized['in_app'] && ! $normalized['push'] && ! $normalized['email']) {
                throw ValidationException::withMessages(['shared_reminders' => 'shared_reminders']);
            }
            $ids = [];
            if ($mode === CalendarEventSharedReminder::MODE_SELECTED) {
                $rawIds = $item['recipient_ids'] ?? $item['recipientIds'] ?? [];
                if (! is_array($rawIds)) {
                    throw ValidationException::withMessages(['shared_reminders' => 'shared_reminders']);
                }
                $family = Family::find(CurrentFamily::id() ?: $event->family_id);
                $allowed = $family ? $family->members()->pluck('users.id')->map(fn ($id) => (int) $id)->all() : [];
                foreach ($rawIds as $id) {
                    $id = (int) $id;
                    if (! in_array($id, $allowed, true)) {
                        throw ValidationException::withMessages(['shared_reminders' => 'shared_reminders']);
                    }
                    $ids[$id] = $id;
                }
                $ids[(int) $actor->id] = (int) $actor->id;
                $ids = array_values($ids);
            }
            $key = (int) $offset.':'.$mode;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = [
                'offset' => (int) $offset,
                'recipient_mode' => $mode,
                'recipient_ids' => $ids,
                'channels' => $normalized,
            ];
        }

        return $out;
    }
}
