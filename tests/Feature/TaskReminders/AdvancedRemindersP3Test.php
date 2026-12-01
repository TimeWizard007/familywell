<?php

/**
 * FW-003 P3: authenticated snooze endpoints, payload, lifecycle and security.
 */

use App\Support\Modules\ModuleRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Modules\Notifications\PushAlert;
use Modules\RecurringTodos\RecurringRule;
use Modules\TaskReminders\ReminderDelivery;
use Modules\TaskReminders\ReminderRecipientState;
use Modules\TaskReminders\ReminderRule;
use Modules\TaskReminders\ReminderSnooze;
use Modules\Tasks\Task;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\postJson;

require_once dirname(__DIR__, 2).'/Support/task-reminders.php';

function snoozeUrl(Task $task): string
{
    return "/m/task-reminders/tasks/{$task->id}/snooze";
}

it('accepts every supported snooze duration and defaults to 15 minutes', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 16:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Durations',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);

    actingAs($users[0])->withSession(['active_family_id' => $users[0]->families()->first()->id]);

    foreach (ReminderSnooze::DURATIONS as $minutes) {
        Carbon::setTestNow('2026-12-10 16:00:00');
        postJson(snoozeUrl($task), ['minutes' => $minutes, 'occurrence_key' => $key])
            ->assertOk()
            ->assertJsonPath('reminder_snooze.active', true)
            ->assertJsonPath('reminder_snooze.duration_minutes', $minutes)
            ->assertJsonPath('reminder_snooze.can_cancel', true);

        $snooze = ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->where('user_id', $users[0]->id)->first();
        expect($snooze->until_at->equalTo(CarbonImmutable::parse('2026-12-10 16:00:00', 'UTC')->addMinutes($minutes)))->toBeTrue();
    }

    Carbon::setTestNow('2026-12-10 16:00:00');
    postJson(snoozeUrl($task), ['occurrence_key' => $key])
        ->assertOk()
        ->assertJsonPath('reminder_snooze.duration_minutes', ReminderSnooze::DEFAULT_DURATION);

    Carbon::setTestNow();
});

it('rejects invalid snooze durations', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Bad',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);
    $familyId = $users[0]->families()->first()->id;

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 7])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['minutes']);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 0])
        ->assertStatus(422);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 'abc'])
        ->assertStatus(422);
});

it('allows snooze before, at and after due without changing due date or time', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Anytime',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 60,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);

    foreach (['2026-12-10 15:00:00', '2026-12-10 17:00:00', '2026-12-10 18:30:00'] as $when) {
        Carbon::setTestNow($when);
        actingAs($users[0])->withSession(['active_family_id' => $familyId])
            ->postJson(snoozeUrl($task), ['minutes' => 15, 'occurrence_key' => $key])
            ->assertOk();

        $task->refresh();
        expect($task->due_date->toDateString())->toBe('2026-12-10')
            ->and($task->due_time)->toBe('17:00');
    }

    Carbon::setTestNow();
});

it('last write wins for repeated snooze and cancels parallel pending wakes', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Repeat',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 30, 'occurrence_key' => $key])
        ->assertOk();

    // Simulate a wake already materialised as pending, then re-snooze.
    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->first();
    ReminderDelivery::withoutGlobalScopes()->create([
        'family_id' => $rule->family_id,
        'task_id' => $task->id,
        'rule_id' => $rule->id,
        'occurrence_key' => $key,
        'series' => ReminderDelivery::SERIES_SNOOZE,
        'seq' => 0,
        'user_id' => $users[0]->id,
        'delivery_key' => ReminderDelivery::makeKey((int) $task->id, $key, 'snooze', 0, (int) $users[0]->id),
        'fire_at' => '2026-12-10 16:30:00',
        'status' => ReminderDelivery::STATUS_PENDING,
    ]);

    Carbon::setTestNow('2026-12-10 16:05:00');
    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 10, 'occurrence_key' => $key])
        ->assertOk()
        ->assertJsonPath('reminder_snooze.duration_minutes', 10);

    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->where('user_id', $users[0]->id)->count())->toBe(1)
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'snooze')->where('status', 'pending')->count())->toBe(0)
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'snooze')->where('status', 'cancelled')->count())->toBe(1);

    Carbon::setTestNow();
});

it('cancels an active snooze so scheduled reminders resume for that user', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:20:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Cancel me',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
        'assigned_to' => $users[0]->id,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 60, 'occurrence_key' => $key])
        ->assertOk();

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->deleteJson(snoozeUrl($task), ['occurrence_key' => $key])
        ->assertOk()
        ->assertJsonPath('reminder_snooze.active', false)
        ->assertJsonPath('reminder_snooze.can_cancel', false);

    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse();

    Carbon::setTestNow('2026-12-10 16:31:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);

    Carbon::setTestNow();
});

it('synchronises snooze across devices via last-write-wins on the same user row', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Devices',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 5, 'occurrence_key' => $key])->assertOk();
    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 60, 'occurrence_key' => $key])->assertOk();

    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->where('user_id', $users[0]->id)->count())->toBe(1)
        ->and(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->value('duration_minutes'))->toBe(60);

    Carbon::setTestNow();
});

it('keeps snooze per-user so other recipients still get scheduled reminders', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:20:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Shared list',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 60, 'occurrence_key' => $key])->assertOk();

    Carbon::setTestNow('2026-12-10 16:31:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNotSentTo($users[0], PushAlert::class);
    Notification::assertSentTo($users[1], PushAlert::class);
    expect(ReminderRecipientState::withoutGlobalScopes()->where('user_id', $users[0]->id)->value('status'))
        ->toBe('suppressed');

    Carbon::setTestNow();
});

it('isolates snooze actions across families and rejects cross-family task ids', function () {
    Carbon::setTestNow('2026-12-10 16:00:00');
    [$familyA, $usersA, $listA] = tickFamily();
    $taskA = addRemindedTask($usersA[0], $listA, [
        'title' => 'A',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ], $familyA->id);

    [$familyB, $usersB, $listB] = tickFamily();
    $taskB = addRemindedTask($usersB[0], $listB, [
        'title' => 'B',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ], $familyB->id);

    actingAs($usersA[0])->withSession(['active_family_id' => $familyA->id])
        ->postJson(snoozeUrl($taskB), ['minutes' => 15])
        ->assertNotFound();

    actingAs($usersB[0])->withSession(['active_family_id' => $familyB->id])
        ->postJson(snoozeUrl($taskA), ['minutes' => 15])
        ->assertNotFound();

    actingAs($usersA[0])->withSession(['active_family_id' => $familyA->id])
        ->postJson(snoozeUrl($taskA), ['minutes' => 15])
        ->assertOk();

    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $taskA->id)->where('user_id', $usersA[0]->id)->exists())->toBeTrue()
        ->and(ReminderSnooze::withoutGlobalScopes()->where('task_id', $taskB->id)->exists())->toBeFalse();

    Carbon::setTestNow();
});

it('ignores client-supplied user identity and always snoozes the authenticated user', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Auth user',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 15, 'user_id' => $users[1]->id])
        ->assertOk();

    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->where('user_id', $users[0]->id)->exists())->toBeTrue()
        ->and(ReminderSnooze::withoutGlobalScopes()->where('user_id', $users[1]->id)->exists())->toBeFalse();

    Carbon::setTestNow();
});

it('rejects stale occurrence keys and completed or deleted tasks', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Stale',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 15, 'occurrence_key' => '1999-01-01T00:00'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['occurrence_key']);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->patch("/m/tasks/tasks/{$task->id}", ['done' => true])
        ->assertRedirect();

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 15])
        ->assertStatus(422);

    $gone = addRemindedTask($users[0], $list, [
        'title' => 'Gone',
        'due_date' => '2026-12-10',
        'due_time' => '18:00',
        'remind_offset_minutes' => 15,
    ]);
    actingAs($users[0])->withSession(['active_family_id' => $familyId])->delete("/m/tasks/tasks/{$gone->id}");
    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($gone), ['minutes' => 15])
        ->assertNotFound();

    Carbon::setTestNow();
});

it('clears snooze on completion and does not wake after access is revoked', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Complete',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
        'assigned_to' => $users[1]->id,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);

    actingAs($users[1])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 15, 'occurrence_key' => $key])
        ->assertOk();

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->patch("/m/tasks/tasks/{$task->id}", ['done' => true])
        ->assertRedirect();

    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse();

    // Fresh open task: snooze then revoke list access for the snoozing user.
    $task2 = addRemindedTask($users[0], $list, [
        'title' => 'Revoke',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
        'assigned_to' => $users[1]->id,
    ]);
    $key2 = ReminderRule::effectiveOccurrenceKey($task2);
    actingAs($users[1])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task2), ['minutes' => 5, 'occurrence_key' => $key2])
        ->assertOk();

    // Force until_at into the past and revoke access.
    ReminderSnooze::withoutGlobalScopes()->where('task_id', $task2->id)->update(['until_at' => '2026-12-10 16:00:00']);
    $list->setVisibility('private');

    Carbon::setTestNow('2026-12-10 16:10:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task2->id)->where('series', 'snooze')->where('status', 'cancelled')->count())
        ->toBeGreaterThan(0);

    Carbon::setTestNow();
});

it('supports snooze against the next recurring occurrence while done', function () {
    [$family, $users, $list] = tickFamily(['recurring_todos']);
    $family->forceFill(['timezone' => 'UTC'])->save();
    $familyId = $family->id;
    Carbon::setTestNow('2026-12-07 17:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Recurring',
        'due_date' => '2026-12-07',
        'due_time' => '18:00',
        'remind_offset_minutes' => 60,
        'recurrence' => 'daily',
    ]);
    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->patch("/m/tasks/tasks/{$task->id}", ['done' => true])
        ->assertRedirect();

    $next = RecurringRule::withoutGlobalScopes()->where('task_id', $task->id)->value('next_occurrence');
    expect(Carbon::parse($next)->toDateString())->toBe('2026-12-08');
    $key = ReminderRule::effectiveOccurrenceKey($task->fresh());
    expect($key)->toBe('2026-12-08T18:00');

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 15, 'occurrence_key' => $key])
        ->assertOk()
        ->assertJsonPath('reminder_snooze.occurrence_key', $key);

    $task->refresh();
    expect($task->due_date->toDateString())->toBe('2026-12-07')
        ->and($task->due_time)->toBe('18:00');

    Carbon::setTestNow();
});

it('blocks snooze when the module is disabled and still respects muted push on wake', function () {
    [$family, $users, $list] = tickFamily();
    $familyId = $family->id;
    Carbon::setTestNow('2026-12-10 16:20:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Module',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
        'assigned_to' => $users[0]->id,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);

    app(ModuleRegistry::class)->disable('task_reminders', $familyId);
    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 15, 'occurrence_key' => $key])
        ->assertNotFound();

    app(ModuleRegistry::class)->enable('task_reminders', $familyId);
    $users[0]->forceFill(['notification_prefs' => ['tasks' => false]])->save();
    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 5, 'occurrence_key' => $key])
        ->assertOk();

    ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->update(['until_at' => '2026-12-10 16:20:00']);
    Carbon::setTestNow('2026-12-10 16:25:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class, function (PushAlert $n, array $channels) {
        return in_array('database', $channels, true) && count($channels) === 1;
    });

    Carbon::setTestNow();
});

it('exposes snooze state and actions on task.serialize for the P4 UI', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Payload',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->get("/m/tasks/lists/{$list->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('tasks.0.reminder_snooze', fn (AssertableInertia $s) => $s
                ->where('durations', ReminderSnooze::DURATIONS)
                ->where('default_duration', 15)
                ->where('can_snooze', true)
                ->where('active', false)
                ->where('can_cancel', false)
                ->etc()
            )
        );

    $key = ReminderRule::effectiveOccurrenceKey($task);
    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 15, 'occurrence_key' => $key])
        ->assertOk();

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->get("/m/tasks/lists/{$list->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('tasks.0.reminder_snooze.active', true)
            ->where('tasks.0.reminder_snooze.can_cancel', true)
            ->where('tasks.0.reminder_snooze.duration_minutes', 15)
        );

    Carbon::setTestNow();
});

it('coalesces suppressed scheduled reminders into one snooze wake via the HTTP-set snooze', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:20:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Wake',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
        'assigned_to' => $users[0]->id,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->postJson(snoozeUrl($task), ['minutes' => 15, 'occurrence_key' => $key])
        ->assertOk();

    Carbon::setTestNow('2026-12-10 16:31:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();

    Carbon::setTestNow('2026-12-10 16:36:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);
    expect(ReminderDelivery::withoutGlobalScopes()->where('series', 'snooze')->where('status', 'sent')->count())->toBe(1)
        ->and(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse();

    Carbon::setTestNow();
});

it('rejects unauthenticated snooze requests', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Auth',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);

    auth()->logout();
    postJson(snoozeUrl($task), ['minutes' => 15])->assertUnauthorized();
    deleteJson(snoozeUrl($task))->assertUnauthorized();
});
