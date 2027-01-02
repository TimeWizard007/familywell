<?php

namespace Modules\Calendar;

use App\Support\Sharing\ShareAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class CalendarReminderController
{
    public function __construct(private ShareAccess $access) {}

    public function updateEvent(Request $request, CalendarEvent $event): RedirectResponse
    {
        abort_unless($this->access->canView($request->user(), $event), 403);
        $data = $request->validate([
            'offsets' => ['sometimes', 'array', 'max:'.CalendarReminders::MAX_PER_EVENT],
            'muted' => ['sometimes', 'boolean'],
            'shared_reminders' => ['sometimes', 'array', 'max:'.CalendarSharedReminders::MAX_PER_EVENT],
            'shared_muted' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('offsets', $data) || array_key_exists('muted', $data)) {
            $offsets = array_key_exists('offsets', $data)
                ? CalendarReminders::validatedOffsets($data['offsets'])
                : CalendarReminders::payload($event, $request->user())['offsets'];
            $muted = array_key_exists('muted', $data) ? (bool) $data['muted'] : CalendarReminders::payload($event, $request->user())['muted'];
            CalendarReminders::replace($event, $request->user(), $offsets, $muted);
        }
        if (array_key_exists('shared_reminders', $data)) {
            abort_unless($this->access->canEdit($request->user(), $event) || (int) $event->created_by === (int) $request->user()->id, 403);
            CalendarSharedReminders::replace($event, $request->user(), $data['shared_reminders']);
        }
        if (array_key_exists('shared_muted', $data)) {
            CalendarSharedReminders::mute($event, $request->user(), (bool) $data['shared_muted']);
        }

        return back();
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'all_day_hour' => ['sometimes', 'integer', 'min:0', 'max:23'],
            'default_offsets' => ['sometimes', 'array', 'max:'.CalendarReminders::MAX_PER_EVENT],
            'muted' => ['sometimes', 'boolean'],
            'channel_in_app' => ['sometimes', 'boolean'],
            'channel_push' => ['sometimes', 'boolean'],
            'channel_email' => ['sometimes', 'boolean'],
        ]);
        CalendarReminderSettings::merge($request->user(), $data);

        return back();
    }
}
