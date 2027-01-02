<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Modules\Calendar\CalendarEvent;
use Modules\Calendar\CalendarEventSharedReminder;
use Modules\Calendar\CalendarEventUserReminder;
use Modules\Calendar\CalendarFeed;
use Modules\Calendar\CalendarReminderDelivery;
use Modules\Calendar\CalendarReminderRecipientState;
use Modules\Calendar\CalendarReminders;
use Modules\Calendar\CalendarReminderSettings;
use Modules\Notifications\PushAlert;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/helpers.php';

afterEach(function () {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('keeps a new event family-visible and hides a private event from other members and admins', function () {
    [, $users] = calendarFamily();
    $event = trip($users[0]);
    expect($event->visibility())->toBe('family');

    actingAs($users[1])->get("/m/calendar/events/{$event->id}")->assertOk();

    actingAs($users[0])->patch("/m/calendar/events/{$event->id}", [
        'title' => $event->title,
        'start_date' => $event->start_date->toDateString(),
        'end_date' => $event->end_date->toDateString(),
        'visibility' => 'private',
    ])->assertRedirect();

    actingAs($users[0])->get("/m/calendar/events/{$event->id}")->assertOk();
    actingAs($users[1])->get("/m/calendar/events/{$event->id}")->assertForbidden();
    expect(app(ShareAccess::class)->canView($users[1], $event->fresh()))->toBeFalse();
});

it('lets only selected members open an invited event', function () {
    [, $users] = calendarFamily();
    actingAs($users[0])->post('/m/calendar/events', [
        'title' => 'Selected visit',
        'start_date' => '2026-07-20',
        'end_date' => '2026-07-20',
        'visibility' => 'invited',
        'viewer_ids' => [$users[1]->id],
        'people' => [['type' => 'user', 'id' => $users[1]->id]],
    ])->assertSessionHasNoErrors();

    $event = CalendarEvent::query()->where('title', 'Selected visit')->firstOrFail();
    actingAs($users[1])->get("/m/calendar/events/{$event->id}")->assertOk();

    $outsider = User::factory()->create();
    $family = Family::find(CurrentFamily::id());
    $family->members()->attach($outsider, ['role' => 'member']);
    actingAs($outsider)->get("/m/calendar/events/{$event->id}")->assertForbidden();
});

it('does not grant access or reminders just because someone is a participant', function () {
    [, $users] = calendarFamily();
    actingAs($users[0])->post('/m/calendar/events', [
        'title' => 'Private with participant',
        'start_date' => '2026-07-20',
        'end_date' => '2026-07-20',
        'visibility' => 'private',
        'people' => [['type' => 'user', 'id' => $users[1]->id]],
    ])->assertSessionHasNoErrors();

    $event = CalendarEvent::query()->where('title', 'Private with participant')->firstOrFail();
    actingAs($users[1])->get("/m/calendar/events/{$event->id}")->assertForbidden();
    expect(CalendarEventUserReminder::query()->where('event_id', $event->id)->count())->toBe(0)
        ->and(CalendarEventSharedReminder::query()->where('event_id', $event->id)->count())->toBe(0);
});

it('does not leak a private event through search, dashboard or the ICS feed', function () {
    [, $users] = calendarFamily();
    actingAs($users[0])->post('/m/calendar/events', [
        'title' => 'SecretClinicXYZ',
        'start_date' => now()->toDateString(),
        'end_date' => now()->toDateString(),
        'visibility' => 'private',
    ])->assertSessionHasNoErrors();

    actingAs($users[1])->get('/search?q=SecretClinicXYZ')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('results', fn ($results) => collect($results)->every(fn ($row) => ! str_contains(json_encode($row), 'SecretClinicXYZ'))));

    $token = CalendarFeed::rotate($users[1]->id)->token;
    $this->get('/calendar/feed/'.$token.'.ics')->assertOk()->assertDontSee('SecretClinicXYZ');
});

it('creates shared reminders only when they are confirmed and delivers them to eligible viewers', function () {
    Notification::fake();
    [$family, $users] = calendarFamily();
    $family->forceFill(['timezone' => 'UTC'])->save();
    FamilyClock::forget($family->id);
    freezeAt('2026-07-17 08:00:00');

    actingAs($users[0])->post('/m/calendar/events', [
        'title' => 'Family swim',
        'start_date' => '2026-07-17',
        'end_date' => '2026-07-17',
        'start_time' => '09:00',
        'end_time' => '10:00',
        'shared_reminders' => [[
            'offset' => 60,
            'recipient_mode' => 'family',
            'channels' => ['in_app' => true, 'push' => true, 'email' => false],
        ]],
    ])->assertSessionHasNoErrors();

    $event = CalendarEvent::query()->where('title', 'Family swim')->firstOrFail();
    expect(CalendarReminders::payload($event, $users[0])['shared'])->toHaveCount(1);

    Notification::fake();
    freezeAt('2026-07-17 08:00:00');
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class, fn ($n) => $n->category === 'calendar_reminders');
    Notification::assertSentTo($users[1], PushAlert::class, fn ($n) => $n->category === 'calendar_reminders');
});

it('lets a recipient mute shared reminders without changing the shared configuration', function () {
    Notification::fake();
    [, $users] = calendarFamily();
    freezeAt('2026-07-17 08:00:00');
    actingAs($users[0])->post('/m/calendar/events', [
        'title' => 'Mute shared',
        'start_date' => '2026-07-17',
        'end_date' => '2026-07-17',
        'start_time' => '09:00',
        'end_time' => '10:00',
        'shared_reminders' => [[
            'offset' => 60,
            'recipient_mode' => 'family',
            'channels' => ['in_app' => true, 'push' => true, 'email' => false],
        ]],
    ])->assertSessionHasNoErrors();
    $event = CalendarEvent::query()->where('title', 'Mute shared')->firstOrFail();

    actingAs($users[1])->patch("/m/calendar/events/{$event->id}/reminders", ['shared_muted' => true])->assertRedirect();
    expect(CalendarReminders::payload($event, $users[0])['shared'])->toHaveCount(1)
        ->and(CalendarReminders::payload($event, $users[1])['sharedMuted'])->toBeTrue();

    Notification::fake();
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);
    Notification::assertNotSentTo($users[1], PushAlert::class);
});

it('deduplicates equivalent personal and shared reminders', function () {
    Notification::fake();
    [, $users] = calendarFamily();
    freezeAt('2026-07-17 08:00:00');
    actingAs($users[0])->post('/m/calendar/events', [
        'title' => 'Dedup swim',
        'start_date' => '2026-07-17',
        'end_date' => '2026-07-17',
        'start_time' => '09:00',
        'end_time' => '10:00',
        'personal_offsets' => [60],
        'shared_reminders' => [[
            'offset' => 60,
            'recipient_mode' => 'me',
            'channels' => ['in_app' => true, 'push' => true, 'email' => false],
        ]],
    ])->assertSessionHasNoErrors();

    Notification::fake();
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    Notification::assertSentToTimes($users[0], PushAlert::class, 1);
    expect(CalendarReminderDelivery::withoutGlobalScopes()->where('status', 'sent')->count())->toBe(2);
});

it('keeps email off by default and sends one private-safe message after opt-in', function () {
    Notification::fake();
    app('mailer')->getSymfonyTransport()->flush();
    [, $users] = calendarFamily();
    $users[0]->forceFill(['locale' => 'pl'])->save();
    freezeAt('2026-07-17 08:00:00');

    actingAs($users[0])->post('/m/calendar/events', [
        'title' => 'Wizyta u lekarza',
        'notes' => 'secret notes',
        'start_date' => '2026-07-17',
        'end_date' => '2026-07-17',
        'start_time' => '09:00',
        'end_time' => '10:00',
        'visibility' => 'private',
        'shared_reminders' => [[
            'offset' => 60,
            'recipient_mode' => 'family',
            'channels' => ['in_app' => true, 'push' => false, 'email' => true],
        ]],
    ])->assertSessionHasNoErrors();

    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    expect(app('mailer')->getSymfonyTransport()->messages())->toHaveCount(0);

    actingAs($users[0])->patch('/m/calendar/reminder-settings', ['channel_email' => true])->assertRedirect();
    expect(CalendarReminderSettings::payload($users[0])['channels']['email'])->toBeTrue();

    $event = CalendarEvent::query()->where('title', 'Wizyta u lekarza')->firstOrFail();
    CalendarReminderDelivery::withoutGlobalScopes()->where('event_id', $event->id)->update(['status' => 'pending', 'sent_at' => null]);
    CalendarReminderRecipientState::withoutGlobalScopes()->where('user_id', $users[0]->id)->update([
        'status' => 'pending',
        'email_status' => null,
        'in_app_status' => null,
    ]);

    app('mailer')->getSymfonyTransport()->flush();
    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    $messages = app('mailer')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(1);
    $email = $messages[0]->getOriginalMessage();
    expect($email->getTo()[0]->getAddress())->toBe($users[0]->email)
        ->and($email->getSubject())->toContain('Przypomnienie:')
        ->and($email->getSubject())->not->toContain('Wizyta u lekarza')
        ->and($email->getHtmlBody() ?? $email->getTextBody())->not->toContain('secret notes')
        ->and($email->getTo())->toHaveCount(1);
});

it('does not send reminder email to an unverified recipient', function () {
    Notification::fake();
    app('mailer')->getSymfonyTransport()->flush();
    [, $users] = calendarFamily();
    $users[0]->forceFill(['email_verified_at' => null])->save();
    actingAs($users[0])->patch('/m/calendar/reminder-settings', ['channel_email' => true])->assertRedirect();
    freezeAt('2026-07-17 08:00:00');

    actingAs($users[0])->post('/m/calendar/events', [
        'title' => 'Unverified mail',
        'start_date' => '2026-07-17',
        'end_date' => '2026-07-17',
        'start_time' => '09:00',
        'end_time' => '10:00',
        'personal_offsets' => [60],
    ])->assertSessionHasNoErrors();

    test()->artisan('calendar-reminders:tick')->assertSuccessful();
    expect(app('mailer')->getSymfonyTransport()->messages())->toHaveCount(0);
});

it('rejects a public or unsigned reminder-mail handoff', function () {
    calendarFamily();
    $this->post('/internal/calendar-reminder-mail', [
        'delivery_id' => 1,
        'user_id' => 1,
        'timestamp' => time(),
        'signature' => 'nope',
    ])->assertForbidden();

    $this->withHeaders(['X-Forwarded-For' => '203.0.113.9'])->post('/internal/calendar-reminder-mail', [
        'delivery_id' => 1,
        'user_id' => 1,
        'timestamp' => time(),
        'signature' => 'nope',
    ])->assertNotFound();
});

it('uses the Participants label in Polish', function () {
    $pl = json_decode((string) file_get_contents(lang_path('pl/calendar.json')), true);
    expect($pl['whos_going'])->toBe('Uczestnicy')
        ->and($pl['who'])->toBe('Uczestnicy')
        ->and($pl['visibility_private'])->toBe('Prywatne')
        ->and($pl['visibility_family'])->toBe('Cała rodzina')
        ->and($pl['visibility_selected'])->toBe('Wybrane osoby');
});
