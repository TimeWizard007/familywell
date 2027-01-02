<?php

use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Modules\Calendar\CalendarEvent;
use Modules\Calendar\CalendarEventUserReminder;
use Modules\Calendar\CalendarFeed;
use Modules\Calendar\CalendarReminderDelivery;
use Modules\Calendar\CalendarReminders;
use Modules\Notifications\NotificationCategories;
use Modules\Notifications\PushAlert;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/helpers.php';

afterEach(function () {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
});

it('registers calendar reminders as their own push category', function () {
    calendarFamily();

    expect(NotificationCategories::ids())->toContain('calendar_reminders');
});

it('does not subscribe viewers just because they can see the event', function () {
    [, $users] = calendarFamily();
    $event = trip($users[0]);

    expect(CalendarEventUserReminder::query()->where('event_id', $event->id)->count())->toBe(0);

    actingAs($users[1])->get("/m/calendar/events/{$event->id}")
        ->assertOk()
        ->assertInertia(fn ($p) => $p->where('reminders.offsets', []));
});

it('lets a viewer set and mute only their own reminders', function () {
    [, $users] = calendarFamily();
    $event = trip($users[0]);

    actingAs($users[0])->patch("/m/calendar/events/{$event->id}/reminders", [
        'offsets' => [0, 60, 1440],
        'muted' => false,
    ])->assertRedirect();

    actingAs($users[1])->patch("/m/calendar/events/{$event->id}/reminders", [
        'offsets' => [15],
        'muted' => true,
    ])->assertRedirect();

    expect(CalendarReminders::payload($event, $users[0])['offsets'])->toBe([0, 60, 1440])
        ->and(CalendarReminders::payload($event, $users[0])['muted'])->toBeFalse()
        ->and(CalendarReminders::payload($event, $users[1])['offsets'])->toBe([15])
        ->and(CalendarReminders::payload($event, $users[1])['muted'])->toBeTrue();
});

it('rejects reminder changes from someone who cannot view the event', function () {
    [$family, $users] = calendarFamily();
    $event = trip($users[0]);
    actingAs($users[0])->patch("/shares/calendar_event/{$event->id}/visibility", ['visibility' => 'private'])->assertRedirect();

    actingAs($users[1])->patch("/m/calendar/events/{$event->id}/reminders", [
        'offsets' => [30],
    ])->assertForbidden();
});

it('does not activate creator reminder defaults unless they are confirmed', function () {
    [, $users] = calendarFamily();
    actingAs($users[0])->patch('/m/calendar/reminder-settings', [
        'default_offsets' => [60],
        'all_day_hour' => 9,
    ])->assertRedirect();

    actingAs($users[0])->post('/m/calendar/events', [
        'title' => 'Dentist',
        'start_date' => '2026-07-20',
        'end_date' => '2026-07-20',
        'start_time' => '10:00',
        'end_time' => '11:00',
    ])->assertSessionHasNoErrors();

    $event = CalendarEvent::query()->where('title', 'Dentist')->firstOrFail();
    expect(CalendarReminders::payload($event, $users[0])['offsets'])->toBe([])
        ->and(CalendarReminders::payload($event, $users[1])['offsets'])->toBe([]);

    actingAs($users[0])->post('/m/calendar/events', [
        'title' => 'Dentist confirmed',
        'start_date' => '2026-07-20',
        'end_date' => '2026-07-20',
        'start_time' => '10:00',
        'end_time' => '11:00',
        'personal_offsets' => [60],
    ])->assertSessionHasNoErrors();

    $confirmed = CalendarEvent::query()->where('title', 'Dentist confirmed')->firstOrFail();
    expect(CalendarReminders::payload($confirmed, $users[0])['offsets'])->toBe([60])
        ->and(CalendarReminders::payload($confirmed, $users[1])['offsets'])->toBe([]);
});

it('sends a timed reminder once to the subscriber and not to other viewers', function () {
    Notification::fake();
    [$family, $users] = calendarFamily();
    $family->forceFill(['timezone' => 'Europe/Warsaw'])->save();
    FamilyClock::forget($family->id);
    freezeAt('2026-07-17 08:00:00', 'Europe/Warsaw');

    $event = trip($users[0], [
        'title' => 'Swim',
        'start_date' => '2026-07-17',
        'end_date' => '2026-07-17',
        'start_time' => '09:00',
        'end_time' => '10:00',
    ]);
    actingAs($users[0])->patch("/m/calendar/events/{$event->id}/reminders", ['offsets' => [60]])->assertRedirect();

    Notification::fake();
    freezeAt('2026-07-17 08:00:00', 'Europe/Warsaw');
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class, fn ($n) => $n->category === 'calendar_reminders');
    Notification::assertNotSentTo($users[1], PushAlert::class);

    Notification::fake();
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
    expect(CalendarReminderDelivery::withoutGlobalScopes()->where('event_id', $event->id)->where('status', 'sent')->count())->toBe(1);
});

it('uses the per-user all-day hour and family timezone', function () {
    Notification::fake();
    [$family, $users] = calendarFamily();
    $family->forceFill(['timezone' => 'Europe/Warsaw'])->save();
    FamilyClock::forget($family->id);
    freezeAt('2026-07-18 06:00:00', 'Europe/Warsaw');
    actingAs($users[0])->patch('/m/calendar/reminder-settings', ['all_day_hour' => 7])->assertRedirect();

    $event = trip($users[0], [
        'title' => 'Holiday',
        'start_date' => '2026-07-18',
        'end_date' => '2026-07-18',
    ]);
    actingAs($users[0])->patch("/m/calendar/events/{$event->id}/reminders", ['offsets' => [0]])->assertRedirect();

    Notification::fake();
    freezeAt('2026-07-18 06:59:00', 'Europe/Warsaw');
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();

    freezeAt('2026-07-18 07:00:00', 'Europe/Warsaw');
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);
});

it('fires a weekly occurrence and skips a missing monthly day', function () {
    Notification::fake();
    [$family, $users] = calendarFamily();
    $family->forceFill(['timezone' => 'UTC'])->save();
    FamilyClock::forget($family->id);
    freezeAt('2026-07-13 16:00:00', 'UTC');

    $weekly = trip($users[0], [
        'title' => 'Practice',
        'start_date' => '2026-07-06',
        'end_date' => '2026-07-06',
        'start_time' => '17:00',
        'end_time' => '18:00',
        'repeat' => 'weekly',
    ]);
    actingAs($users[0])->patch("/m/calendar/events/{$weekly->id}/reminders", ['offsets' => [0]])->assertRedirect();

    Notification::fake();
    freezeAt('2026-07-13 17:00:00', 'UTC');
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);
    expect(CalendarReminderDelivery::withoutGlobalScopes()->where('occurrence_key', '2026-07-13')->where('status', 'sent')->exists())->toBeTrue();

    $monthly = trip($users[0], [
        'title' => 'Month end',
        'start_date' => '2026-01-31',
        'end_date' => '2026-01-31',
        'repeat' => 'monthly',
    ]);
    actingAs($users[0])->patch("/m/calendar/events/{$monthly->id}/reminders", ['offsets' => [0]])->assertRedirect();
    expect(CalendarReminderDelivery::withoutGlobalScopes()->where('event_id', $monthly->id)->where('occurrence_key', '2026-02-31')->exists())->toBeFalse();
});

it('keeps all-day 09:00 across the Warsaw spring DST jump', function () {
    [$family, $users] = calendarFamily();
    $family->forceFill(['timezone' => 'Europe/Warsaw'])->save();
    FamilyClock::forget($family->id);
    $event = trip($users[0], [
        'title' => 'DST day',
        'start_date' => '2026-03-29',
        'end_date' => '2026-03-29',
    ]);
    $fire = CalendarReminders::fireAt($event, '2026-03-29', 0, 9, 'Europe/Warsaw');
    expect($fire->timezone('Europe/Warsaw')->format('Y-m-d H:i'))->toBe('2026-03-29 09:00')
        ->and($fire->utc()->format('H:i'))->toBe('07:00');
});

it('does not send a historical reminder added after the fire time', function () {
    Notification::fake();
    [$family, $users] = calendarFamily();
    $family->forceFill(['timezone' => 'UTC'])->save();
    FamilyClock::forget($family->id);
    freezeAt('2026-07-17 12:00:00', 'UTC');

    $event = trip($users[0], [
        'title' => 'Already started',
        'start_date' => '2026-07-17',
        'end_date' => '2026-07-17',
        'start_time' => '09:00',
        'end_time' => '10:00',
    ]);
    actingAs($users[0])->patch("/m/calendar/events/{$event->id}/reminders", ['offsets' => [0]])->assertRedirect();
    Notification::fake();
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
});

it('replans after a reschedule and cancels after trash', function () {
    Notification::fake();
    [$family, $users] = calendarFamily();
    $family->forceFill(['timezone' => 'UTC'])->save();
    FamilyClock::forget($family->id);
    freezeAt('2026-07-17 08:00:00', 'UTC');

    $event = trip($users[0], [
        'title' => 'Move me',
        'start_date' => '2026-07-17',
        'end_date' => '2026-07-17',
        'start_time' => '10:00',
        'end_time' => '11:00',
    ]);
    actingAs($users[0])->patch("/m/calendar/events/{$event->id}/reminders", ['offsets' => [0]])->assertRedirect();
    expect(CalendarReminderDelivery::withoutGlobalScopes()->where('event_id', $event->id)->where('status', 'pending')->exists())->toBeTrue();

    actingAs($users[0])->patch("/m/calendar/events/{$event->id}", [
        'start_time' => '15:00',
        'end_time' => '16:00',
    ])->assertSessionHasNoErrors();

    $pending = CalendarReminderDelivery::withoutGlobalScopes()->where('event_id', $event->id)->where('status', 'pending')->first();
    expect($pending)->not->toBeNull()
        ->and(CarbonImmutable::parse($pending->fire_at)->utc()->format('H:i'))->toBe('15:00');

    actingAs($users[0])->delete("/m/calendar/events/{$event->id}")->assertRedirect();
    expect(CalendarReminderDelivery::withoutGlobalScopes()->where('event_id', $event->id)->where('status', 'pending')->count())->toBe(0);

    Notification::fake();
    freezeAt('2026-07-17 15:00:00', 'UTC');
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
});

it('does not notify a muted subscriber and still sends calendar change notices', function () {
    Notification::fake();
    [, $users] = calendarFamily();
    $event = trip($users[0], [
        'title' => 'Muted',
        'start_date' => '2026-07-17',
        'end_date' => '2026-07-17',
        'start_time' => '10:00',
        'end_time' => '11:00',
    ]);
    actingAs($users[1])->patch("/m/calendar/events/{$event->id}/reminders", [
        'offsets' => [0],
        'muted' => true,
    ])->assertRedirect();

    Notification::fake();
    freezeAt('2026-07-17 10:00:00', 'UTC');
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertNotSentTo($users[1], PushAlert::class, fn ($n) => $n->category === 'calendar_reminders');

    Notification::fake();
    actingAs($users[0])->patch("/m/calendar/events/{$event->id}", ['title' => 'Renamed'])->assertSessionHasNoErrors();
    Notification::assertSentTo($users[1], PushAlert::class, fn ($n) => $n->category === 'calendar');
});

it('revalidates authorization before delivery', function () {
    Notification::fake();
    [$family, $users] = calendarFamily();
    $family->forceFill(['timezone' => 'UTC'])->save();
    FamilyClock::forget($family->id);
    freezeAt('2026-07-17 08:00:00', 'UTC');

    $event = trip($users[0], [
        'title' => 'Private later',
        'start_date' => '2026-07-17',
        'end_date' => '2026-07-17',
        'start_time' => '10:00',
        'end_time' => '11:00',
    ]);
    actingAs($users[1])->patch("/m/calendar/events/{$event->id}/reminders", ['offsets' => [0]])->assertRedirect();
    actingAs($users[0])->patch("/shares/calendar_event/{$event->id}/visibility", ['visibility' => 'private'])->assertRedirect();

    Notification::fake();
    freezeAt('2026-07-17 10:00:00', 'UTC');
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertNotSentTo($users[1], PushAlert::class, fn ($n) => $n->category === 'calendar_reminders');
    expect(CalendarReminderDelivery::withoutGlobalScopes()->where('event_id', $event->id)->where('user_id', $users[1]->id)->where('status', 'cancelled')->exists())->toBeTrue();
});

it('delivers an all-day reminder at 09:00 Warsaw after the spring DST jump', function () {
    Notification::fake();
    [$family, $users] = calendarFamily();
    $family->forceFill(['timezone' => 'Europe/Warsaw'])->save();
    FamilyClock::forget($family->id);
    freezeAt('2026-03-29 08:00:00', 'Europe/Warsaw');

    $event = trip($users[0], [
        'title' => 'DST holiday',
        'start_date' => '2026-03-29',
        'end_date' => '2026-03-29',
    ]);
    actingAs($users[0])->patch("/m/calendar/events/{$event->id}/reminders", ['offsets' => [0]])->assertRedirect();

    Notification::fake();
    freezeAt('2026-03-29 08:59:00', 'Europe/Warsaw');
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();

    freezeAt('2026-03-29 09:00:00', 'Europe/Warsaw');
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class, fn ($n) => $n->category === 'calendar_reminders');
});

it('writes one in-app reminder notice', function () {
    [$family, $users] = calendarFamily();
    $family->forceFill(['timezone' => 'UTC'])->save();
    FamilyClock::forget($family->id);
    freezeAt('2026-07-17 09:00:00', 'UTC');

    $event = trip($users[0], [
        'title' => 'In app',
        'start_date' => '2026-07-17',
        'end_date' => '2026-07-17',
        'start_time' => '09:00',
        'end_time' => '10:00',
    ]);
    actingAs($users[0])->patch("/m/calendar/events/{$event->id}/reminders", ['offsets' => [0]])->assertRedirect();
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    test()->artisan('calendar-reminders:tick')->assertSuccessful();

    $notes = $users[0]->notifications()->get()->filter(fn ($n) => ($n->data['category'] ?? null) === 'calendar_reminders');
    expect($notes)->toHaveCount(1);
});

it('leaves the ICS feed without VALARM', function () {
    [, $users] = calendarFamily();
    $event = trip($users[0]);
    actingAs($users[0])->patch("/m/calendar/events/{$event->id}/reminders", ['offsets' => [60]])->assertRedirect();
    actingAs($users[0])->post('/m/calendar/feed')->assertRedirect();
    $token = CalendarFeed::where('user_id', $users[0]->id)->value('token');
    auth()->logout();
    CurrentFamily::forget();
    $ics = $this->get("/calendar/feed/{$token}.ics")->assertOk()->getContent();
    expect($ics)->not->toContain('VALARM');
});
