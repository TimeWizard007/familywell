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
            'offsets' => ['present', 'array', 'max:'.CalendarReminders::MAX_PER_EVENT],
            'muted' => ['sometimes', 'boolean'],
        ]);
        $offsets = CalendarReminders::validatedOffsets($data['offsets']);
        $muted = array_key_exists('muted', $data) ? (bool) $data['muted'] : CalendarReminders::payload($event, $request->user())['muted'];
        CalendarReminders::replace($event, $request->user(), $offsets, $muted);

        return back();
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'all_day_hour' => ['sometimes', 'integer', 'min:0', 'max:23'],
            'default_offsets' => ['sometimes', 'array', 'max:'.CalendarReminders::MAX_PER_EVENT],
            'muted' => ['sometimes', 'boolean'],
        ]);
        CalendarReminderSettings::merge($request->user(), $data);

        return back();
    }
}
