<?php

namespace Modules\Calendar;

use App\Models\User;
use App\Support\Sharing\ShareAccess;

final class CalendarEventExtras
{
    /** @param  array<string, mixed>  $input */
    public static function apply(CalendarEvent $event, User $user, array $input, bool $creating): void
    {
        $access = app(ShareAccess::class);
        if (array_key_exists('personal_offsets', $input) || array_key_exists('offsets', $input)) {
            abort_unless($access->canView($user, $event), 403);
            $offsets = CalendarReminders::validatedOffsets($input['personal_offsets'] ?? $input['offsets'] ?? []);
            $muted = array_key_exists('muted', $input) ? (bool) $input['muted'] : CalendarReminders::payload($event, $user)['muted'];
            CalendarReminders::replace($event, $user, $offsets, $muted);
        }
        if (array_key_exists('shared_reminders', $input)) {
            abort_unless($access->canEdit($user, $event) || (int) $event->created_by === (int) $user->id, 403);
            CalendarSharedReminders::replace($event, $user, $input['shared_reminders']);
        }
        if (array_key_exists('shared_muted', $input)) {
            abort_unless($access->canView($user, $event), 403);
            CalendarSharedReminders::mute($event, $user, (bool) $input['shared_muted']);
        }
        unset($creating);
    }
}
