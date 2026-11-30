<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\Notify;
use Modules\Notifications\PushAlert;
use Modules\RecurringTodos\RecurringRule;
use Modules\TaskReminders\ReminderRule;
use Modules\TaskReminders\ReminderSettings;
use Modules\Tasks\Task;
use Modules\Tasks\TaskList;

use function Pest\Laravel\actingAs;

function tickFamily(array $extra = [], string $tz = 'UTC'): array
{
    $users = User::factory()->count(2)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id, 'timezone' => $tz]);
    foreach ($users as $i => $u) {
        $family->members()->attach($u, ['role' => $i === 0 ? 'admin' : 'member']);
    }
    session(['active_family_id' => $family->id]);
    test()->artisan('modules:migrate')->assertExitCode(0);
    $reg = app(ModuleRegistry::class);
    $reg->enable('tasks', $family->id);
    $reg->enable('task_reminders', $family->id);
    foreach ($extra as $m) {
        $reg->enable($m, $family->id);
    }
    actingAs($users[0])->withSession(['active_family_id' => $family->id])->post('/m/tasks/lists', ['name' => 'Chores']);
    $list = TaskList::withoutGlobalScopes()->where('family_id', $family->id)->first();

    return [$family, $users, $list];
}

function addRemindedTask(User $user, TaskList $list, array $attrs, ?int $familyId = null): Task
{
    $session = $familyId ? ['active_family_id' => $familyId] : [];
    actingAs($user)->withSession($session)->post("/m/tasks/lists/{$list->id}/tasks", $attrs)->assertRedirect();

    return Task::withoutGlobalScopes()->latest('id')->first();
}

it('sends a timed reminder inside the catch-up window and stamps the ledger', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 16:50:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Bins out',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();

    Notification::assertSentTo($users[0], PushAlert::class, fn (PushAlert $n) => str_contains($n->title, 'Bins out'));
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))
        ->toBe('2026-12-10T17:00');

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();

    Carbon::setTestNow();
});

it('uses the family send_hour for date-only reminders', function () {
    [$family, $users, $list] = tickFamily();
    ReminderSettings::withoutGlobalScopes()->create(['family_id' => $family->id, 'send_hour' => 9]);
    Carbon::setTestNow(Carbon::parse('2026-12-10 09:05:00', 'UTC'));
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Tax',
        'due_date' => '2026-12-10',
        'remind_offset_minutes' => 0,
    ]);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class, fn (PushAlert $n) => str_contains($n->title, 'Tax'));
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))
        ->toBe('2026-12-10');

    Carbon::setTestNow();
});

it('does not send before fire_at or after the 24h catch-up window', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Later',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);

    Notification::fake();
    Carbon::setTestNow('2026-12-10 16:59:00');
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBeNull();

    Carbon::setTestNow('2026-12-11 17:01:00');
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBeNull();

    Carbon::setTestNow();
});

it('skips completed non-recurring and soft-deleted tasks', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 17:05:00');

    $done = addRemindedTask($users[0], $list, [
        'title' => 'Done one',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);
    actingAs($users[0])->patch("/m/tasks/tasks/{$done->id}", ['done' => true]);

    $gone = addRemindedTask($users[0], $list, [
        'title' => 'Trash me',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);
    actingAs($users[0])->delete("/m/tasks/tasks/{$gone->id}");

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();

    Carbon::setTestNow();
});

it('reminds for the next recurring occurrence while done, and does not re-send after the tick rolls due_date', function () {
    [$family, $users, $list] = tickFamily(['recurring_todos']);
    $family->forceFill(['timezone' => 'UTC'])->save();
    Carbon::setTestNow('2026-12-07 17:00:00');

    $task = addRemindedTask($users[0], $list, [
        'title' => 'Bins',
        'due_date' => '2026-12-07',
        'due_time' => '18:00',
        'remind_offset_minutes' => 1440,
        'recurrence' => 'daily',
    ]);
    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", ['done' => true])->assertRedirect();
    $next = RecurringRule::withoutGlobalScopes()->where('task_id', $task->id)->first()->next_occurrence;
    expect($next->toDateString())->toBe('2026-12-08');

    Notification::fake();
    Carbon::setTestNow('2026-12-07 18:05:00');
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class, fn (PushAlert $n) => str_contains($n->title, 'Bins'));
    $key = '2026-12-08T18:00';
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBe($key);

    Carbon::setTestNow('2026-12-08 10:00:00');
    test()->artisan('recurring-todos:tick')->assertSuccessful();
    $task->refresh();
    expect($task->done)->toBeFalse()->and($task->due_date->toDateString())->toBe('2026-12-08');

    Notification::fake();
    Carbon::setTestNow('2026-12-08 18:05:00');
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBe($key);

    Carbon::setTestNow();
});

it('notifies only the assignee when set, and nobody after access is revoked', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 17:05:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'For Bob',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
        'assigned_to' => $users[1]->id,
    ]);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[1], PushAlert::class, fn (PushAlert $n) => str_contains($n->title, 'For Bob'));
    Notification::assertNotSentTo($users[0], PushAlert::class);

    ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->update(['reminded_for' => null, 'last_sent_at' => null]);
    $list->setVisibility('private');

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))
        ->toBe('2026-12-10T17:00');

    Carbon::setTestNow();
});

it('skips when the module is disabled', function () {
    [$family, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 17:05:00');
    addRemindedTask($users[0], $list, [
        'title' => 'Quiet',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);
    app(ModuleRegistry::class)->disable('task_reminders', $family->id);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();

    Carbon::setTestNow();
});

it('still writes in-app notifications when push is muted for tasks', function () {
    [, $users, $list] = tickFamily();
    $users[0]->forceFill(['notification_prefs' => ['tasks' => false]])->save();
    Carbon::setTestNow('2026-12-10 17:05:00');
    addRemindedTask($users[0], $list, [
        'title' => 'Muted push',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class, function (PushAlert $n, array $channels) {
        return str_contains($n->title, 'Muted push')
            && in_array('database', $channels, true)
            && count($channels) === 1;
    });

    Carbon::setTestNow();
});

it('does not stamp when Notify::tryPush fails', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 17:05:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Fail',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);

    Notification::partialMock()->shouldReceive('send')->andThrow(new RuntimeException('boom'));
    test()->artisan('task-reminders:tick')->assertSuccessful();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBeNull();

    Carbon::setTestNow();
});

it('Notify::tryPush returns false on send failure and true when there is nobody to notify', function () {
    expect(Notify::tryPush([], 'tasks', null, 't', 'b', '/'))->toBeTrue();

    Notification::partialMock()->shouldReceive('send')->once()->andThrow(new RuntimeException('boom'));
    $user = User::factory()->create();
    expect(Notify::tryPush([$user], 'tasks', null, 't', 'b', '/'))->toBeFalse();
});

it('does not stamp when a later locale group fails after an earlier group succeeded', function () {
    [, $users, $list] = tickFamily();
    $users[0]->forceFill(['locale' => 'en'])->save();
    $users[1]->forceFill(['locale' => 'de'])->save();
    Carbon::setTestNow('2026-12-10 17:05:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Partial',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);

    $calls = 0;
    Notification::partialMock()->shouldReceive('send')->andReturnUsing(function () use (&$calls) {
        $calls++;
        if ($calls >= 2) {
            throw new RuntimeException('second locale failed');
        }
    });

    test()->artisan('task-reminders:tick')->assertSuccessful();
    expect($calls)->toBeGreaterThanOrEqual(2)
        ->and(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBeNull();

    Carbon::setTestNow();
});

it('respects each family timezone independently', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-10 17:05:00', 'UTC'));

    [, $usersA, $listA] = tickFamily(tz: 'UTC');
    addRemindedTask($usersA[0], $listA, [
        'title' => 'UTC due',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);

    [, $usersB, $listB] = tickFamily(tz: 'America/Los_Angeles');
    addRemindedTask($usersB[0], $listB, [
        'title' => 'LA due',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);

    // 17:05 UTC is past 17:00 UTC, but only ~09:05 America/Los_Angeles — LA not due yet.
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($usersA[0], PushAlert::class, fn (PushAlert $n) => str_contains($n->title, 'UTC due'));
    Notification::assertNotSentTo($usersB[0], PushAlert::class);

    Carbon::setTestNow();
});

it('exposes fireAt and catch-up helpers for offset boundaries', function () {
    $fire = ReminderRule::fireAt(Carbon::parse('2026-12-10'), '17:00', 30, 9, 'UTC');
    expect($fire->toDateTimeString())->toBe('2026-12-10 16:30:00');
    expect(ReminderRule::isDue($fire, CarbonImmutable::parse('2026-12-10 16:29:00', 'UTC')))->toBeFalse()
        ->and(ReminderRule::isDue($fire, CarbonImmutable::parse('2026-12-10 16:30:00', 'UTC')))->toBeTrue()
        ->and(ReminderRule::isDue($fire, CarbonImmutable::parse('2026-12-11 16:30:00', 'UTC')))->toBeTrue()
        ->and(ReminderRule::isDue($fire, CarbonImmutable::parse('2026-12-11 16:30:01', 'UTC')))->toBeFalse();

    $dateOnly = ReminderRule::fireAt(Carbon::parse('2026-12-10'), null, 0, 9, 'Europe/Berlin');
    expect($dateOnly->timezone->getName())->toBe('Europe/Berlin')
        ->and($dateOnly->format('Y-m-d H:i'))->toBe('2026-12-10 09:00');
});

it('registers task-reminders:tick every minute with a 5-minute withoutOverlapping mutex', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($e) => str_contains($e->command ?? '', 'task-reminders:tick'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(5);
});

it('keeps processing later rules when one rule throws, and restores CurrentFamily', function () {
    Carbon::setTestNow('2026-12-10 17:05:00');

    // Broken family first (lower rule id): invalid timezone → Carbon throws inside process().
    [$brokenFamily, $brokenUsers, $brokenList] = tickFamily(tz: 'UTC');
    $boom = addRemindedTask($brokenUsers[0], $brokenList, [
        'title' => 'Boom',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);
    $brokenFamily->forceFill(['timezone' => 'Not/ARealZone'])->save();
    \App\Support\Tenancy\FamilyClock::forget((int) $brokenFamily->id);

    [$okFamily, $okUsers, $okList] = tickFamily(tz: 'UTC');
    $survivor = addRemindedTask($okUsers[0], $okList, [
        'title' => 'Survivor',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);
    // boom was created first → lower rule id → processed before survivor.

    CurrentFamily::set(424242);
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();

    Notification::assertSentTo($okUsers[0], PushAlert::class, fn (PushAlert $n) => str_contains($n->title, 'Survivor'));
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $survivor->id)->value('reminded_for'))->toBe('2026-12-10T17:00')
        ->and(ReminderRule::withoutGlobalScopes()->where('task_id', $boom->id)->value('reminded_for'))->toBeNull()
        ->and(CurrentFamily::id())->toBe(424242);

    CurrentFamily::forget();
    Carbon::setTestNow();
});

it('Notify::push still swallows send failures like before tryPush existed', function () {
    Notification::partialMock()->shouldReceive('send')->once()->andThrow(new RuntimeException('boom'));
    $user = User::factory()->create();
    expect(fn () => Notify::push([$user], 'tasks', null, 't', 'b', '/'))->not->toThrow(Throwable::class);
});
