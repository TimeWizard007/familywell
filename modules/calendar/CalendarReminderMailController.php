<?php

namespace Modules\Calendar;

use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CalendarReminderMailController
{
    public function __invoke(Request $request, ShareAccess $access, ModuleRegistry $modules): JsonResponse
    {
        abort_if($request->headers->has('X-Forwarded-For') || $request->headers->has('X-Forwarded-Host') || $request->headers->has('X-Forwarded-Proto'), 404);
        $data = $request->validate([
            'delivery_id' => ['required', 'integer'],
            'user_id' => ['required', 'integer'],
            'timestamp' => ['required', 'integer'],
            'signature' => ['required', 'string'],
        ]);
        abort_unless(abs(time() - (int) $data['timestamp']) <= 120, 403);
        $expected = CalendarReminderMail::sign((int) $data['delivery_id'], (int) $data['user_id'], (int) $data['timestamp']);
        abort_unless(hash_equals($expected, (string) $data['signature']), 403);

        $delivery = CalendarReminderDelivery::withoutGlobalScopes()->find($data['delivery_id']);
        abort_unless($delivery && (int) $delivery->user_id === (int) $data['user_id'], 404);
        $familyId = (int) $delivery->family_id;
        abort_unless($modules->isEnabled('calendar', $familyId), 404);
        CurrentFamily::set($familyId);
        $event = CalendarEvent::withoutGlobalScopes()->find($delivery->event_id);
        $user = User::whereKey($delivery->user_id)->first();
        abort_unless($event && ! $event->trashed() && $user && CalendarReminders::stillAllowed($user, $event, $access, $familyId), 404);
        abort_unless($user->hasVerifiedEmail(), 422);

        $offset = 0;
        if ($delivery->shared_reminder_id) {
            $offset = (int) CalendarEventSharedReminder::withoutGlobalScopes()->whereKey($delivery->shared_reminder_id)->value('offset_minutes');
        } elseif ($delivery->reminder_id) {
            $offset = (int) CalendarEventUserReminder::withoutGlobalScopes()->whereKey($delivery->reminder_id)->value('offset_minutes');
        }
        CalendarReminderMail::deliverLocal($user->email, CalendarReminderMail::content($user, $event, $delivery, $offset));

        return response()->json(['ok' => true]);
    }
}
