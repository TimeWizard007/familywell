<?php

namespace Modules\TaskReminders;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Family date-only reminder hour (PATCH /m/task-reminders/settings). */
class ReminderSettingsController
{
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'send_hour' => ['required', 'integer', 'between:0,23'],
        ]);
        ReminderSettings::current()->fill($data)->save();

        return back();
    }
}
