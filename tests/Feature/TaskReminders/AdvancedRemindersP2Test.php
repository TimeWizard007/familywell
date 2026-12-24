<?php

/**
 * FW-003 P2: delivery engine — ledger materialisation, series, catch-up, snooze suppress/coalesce.
 */

use Carbon\CarbonImmutable;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\PushAlert;
use Modules\TaskReminders\DeliveryPlanner;
use Modules\TaskReminders\ReminderDelivery;
use Modules\TaskReminders\ReminderRecipientState;
use Modules\TaskReminders\ReminderRule;
use Modules\TaskReminders\ReminderSettings;
use Modules\TaskReminders\ReminderSnooze;

use function Pest\Laravel\actingAs;

require_once dirname(__DIR__, 2).'/Support/task-reminders.php';

it('does not re-send a migrated reminded_for occurrence (ledger sent, no recipient rows)', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Already reminded',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);
    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->first();
    $key = '2026-12-10T17:00';
    $rule->forceFill(['reminded_for' => $key, 'last_sent_at' => '2026-12-10 16:45:00'])->save();

    $migration = require base_path('modules/task_reminders/database/migrations/2026_12_01_100400_backfill_task_reminders_deliveries_from_reminded_for.php');
    $migration->up();

    Carbon::setTestNow('2026-12-10 16:50:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('status', 'sent')->count())->toBe(1)
        ->and(ReminderRecipientState::withoutGlobalScopes()->count())->toBe(0);

    Carbon::setTestNow();
});

it('fires pre-due, exact-due and overdue in sequence and respects max counts', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Series',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
    ]);
    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->first();
    $rule->forceFill([
        'offset_minutes' => 30,
        'repeat_every_minutes' => 15,
        'repeat_max' => 2,
        'notify_at_due' => true,
        'overdue_every_minutes' => 10,
        'overdue_max' => 2,
    ])->save();

    // Pre seq0 at 16:30
    Carbon::setTestNow('2026-12-10 16:31:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class, fn ($n) => str_contains($n->title, 'Series'));
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'pre')->where('seq', 0)->value('status'))
        ->toBe('sent');

    // Pre seq1 at 16:45
    Notification::fake();
    Carbon::setTestNow('2026-12-10 16:46:00');
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'pre')->where('seq', 1)->value('status'))
        ->toBe('sent');

    // Due at 17:00
    Notification::fake();
    Carbon::setTestNow('2026-12-10 17:01:00');
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'due')->value('status'))
        ->toBe('sent');

    // Overdue seq0 at 17:10, seq1 at 17:20 — then no more
    Notification::fake();
    Carbon::setTestNow('2026-12-10 17:11:00');
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);

    Notification::fake();
    Carbon::setTestNow('2026-12-10 17:21:00');
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);

    Notification::fake();
    Carbon::setTestNow('2026-12-10 17:31:00');
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();

    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'overdue')->count())->toBe(2)
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'pre')->count())->toBe(2);

    Carbon::setTestNow();
});

it('coalesces overlapping pre and due identities into one send for the same fire minute', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Overlap',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);
    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->first();
    $fire = CarbonImmutable::parse('2026-12-10 17:00:00', 'UTC');
    $pre = ReminderDelivery::withoutGlobalScopes()->create([
        'family_id' => $rule->family_id,
        'task_id' => $task->id,
        'rule_id' => $rule->id,
        'occurrence_key' => '2026-12-10T17:00',
        'series' => ReminderDelivery::SERIES_PRE,
        'seq' => 0,
        'user_id' => null,
        'delivery_key' => ReminderDelivery::makeKey((int) $task->id, '2026-12-10T17:00', 'pre', 0).'-overlap',
        'fire_at' => $fire,
        'status' => ReminderDelivery::STATUS_PENDING,
    ]);
    $due = ReminderDelivery::withoutGlobalScopes()->create([
        'family_id' => $rule->family_id,
        'task_id' => $task->id,
        'rule_id' => $rule->id,
        'occurrence_key' => '2026-12-10T17:00',
        'series' => ReminderDelivery::SERIES_DUE,
        'seq' => 0,
        'user_id' => null,
        'delivery_key' => ReminderDelivery::makeKey((int) $task->id, '2026-12-10T17:00', 'due', 0).'-overlap',
        'fire_at' => $fire,
        'status' => ReminderDelivery::STATUS_PENDING,
    ]);

    [$winners, $losers] = DeliveryPlanner::partitionOverlapping(collect([$pre, $due]));
    expect($winners)->toHaveCount(1)
        ->and($winners->first()->series)->toBe('due')
        ->and($losers)->toHaveCount(1)
        ->and($losers->first()->series)->toBe('pre');
});

it('skips already-sent deliveries on repeated scheduler ticks', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 17:05:00');
    addRemindedTask($users[0], $list, [
        'title' => 'Once',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();

    Carbon::setTestNow();
});

it('retries only failed recipients after a partial send failure', function () {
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

    $failUserId = (int) $users[1]->id;
    $calls = 0;
    Notification::partialMock()->shouldReceive('send')->andReturnUsing(function ($notables) use (&$calls, $failUserId) {
        $calls++;
        $user = collect($notables)->first();
        if ($user && (int) $user->id === $failUserId) {
            throw new RuntimeException('fail one');
        }
    });

    test()->artisan('task-reminders:tick')->assertSuccessful();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBeNull();

    $states = ReminderRecipientState::withoutGlobalScopes()
        ->whereIn('user_id', [$users[0]->id, $users[1]->id])
        ->pluck('status', 'user_id');
    expect($states[$users[0]->id])->toBe('sent')
        ->and($states[$users[1]->id])->toBe('pending');

    // Retry: only the failed recipient is attempted again.
    $calls = 0;
    $this->app->forgetInstance(ChannelManager::class);
    Notification::clearResolvedInstances();
    Notification::partialMock()->shouldReceive('send')->andReturnUsing(function () use (&$calls) {
        $calls++;
    });
    test()->artisan('task-reminders:tick')->assertSuccessful();
    expect($calls)->toBe(1)
        ->and(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))
        ->toBe('2026-12-10T17:00')
        ->and(ReminderRecipientState::withoutGlobalScopes()->where('user_id', $users[1]->id)->value('status'))
        ->toBe('sent');

    Carbon::setTestNow();
});

it('catch-up after downtime sends only the latest pending fire per series', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Catchup',
        'due_date' => '2026-12-10',
        'due_time' => '12:00',
        'remind_offset_minutes' => 60,
    ]);
    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->first();
    $rule->forceFill([
        'offset_minutes' => 60,
        'repeat_every_minutes' => 20,
        'repeat_max' => 3,
        'notify_at_due' => false,
    ])->save();

    // Downtime: jump to after all three pre fires (11:00, 11:20, 11:40) but within 24h of latest.
    Carbon::setTestNow('2026-12-10 11:45:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();

    $sent = Notification::sent($users[0], PushAlert::class);
    expect($sent)->toHaveCount(1);

    $pre = ReminderDelivery::withoutGlobalScopes()
        ->where('task_id', $task->id)
        ->where('series', 'pre')
        ->orderBy('seq')
        ->get(['seq', 'status']);
    expect($pre->pluck('status')->all())->toBe(['skipped', 'skipped', 'sent']);

    Carbon::setTestNow();
});

it('suppresses scheduled sends while snoozed and coalesces into one wake at expiry', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Snooze me',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
        'assigned_to' => $users[0]->id,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);
    $now = CarbonImmutable::parse('2026-12-10 16:20:00', 'UTC');
    ReminderSnooze::setFor($task, $users[0], $key, 15, $now); // until 16:35

    // Pre would fire at 16:30 — suppressed for this user.
    Carbon::setTestNow('2026-12-10 16:31:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
    expect(ReminderRecipientState::withoutGlobalScopes()->where('user_id', $users[0]->id)->value('status'))
        ->toBe('suppressed');

    // At expiry: one snooze wake.
    Carbon::setTestNow('2026-12-10 16:36:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class, fn ($n) => str_contains($n->title, 'Snooze me'));
    expect(ReminderDelivery::withoutGlobalScopes()->where('series', 'snooze')->where('status', 'sent')->count())->toBe(1)
        ->and(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse();

    Carbon::setTestNow();
});

it('coalesces a scheduled due fire into the snooze wake on the expiry tick', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Due and snooze',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
        'assigned_to' => $users[0]->id,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);
    // Snooze ends exactly at due — without blockingFor the due series would also buzz.
    ReminderSnooze::setFor($task, $users[0], $key, 15, CarbonImmutable::parse('2026-12-10 16:45:00', 'UTC'));

    Carbon::setTestNow('2026-12-10 17:00:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    expect(Notification::sent($users[0], PushAlert::class))->toHaveCount(1)
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'snooze')->value('status'))
        ->toBe('sent')
        ->and(ReminderRecipientState::withoutGlobalScopes()
            ->where('user_id', $users[0]->id)
            ->where('status', 'suppressed')
            ->exists())->toBeTrue()
        ->and(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse();

    Carbon::setTestNow();
});

it('drops a stale snooze outside the catch-up window without inventing skipped wakes', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Stale snooze',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
        'assigned_to' => $users[0]->id,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);
    ReminderSnooze::setFor($task, $users[0], $key, 15, CarbonImmutable::parse('2026-12-08 12:00:00', 'UTC'));

    Carbon::setTestNow('2026-12-10 16:50:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse()
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'snooze')->count())
        ->toBe(0);

    Carbon::setTestNow();
});

it('snoozes only the acting user when multiple recipients exist', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 16:31:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Family chore',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);
    ReminderSnooze::setFor($task, $users[0], $key, 30, CarbonImmutable::parse('2026-12-10 16:20:00', 'UTC'));

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNotSentTo($users[0], PushAlert::class);
    Notification::assertSentTo($users[1], PushAlert::class, fn ($n) => str_contains($n->title, 'Family chore'));

    Carbon::setTestNow();
});

it('isolates deliveries across families', function () {
    Carbon::setTestNow('2026-12-10 17:05:00');
    [, $usersA, $listA] = tickFamily(tz: 'UTC');
    addRemindedTask($usersA[0], $listA, [
        'title' => 'A only',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);
    [, $usersB, $listB] = tickFamily(tz: 'UTC');
    addRemindedTask($usersB[0], $listB, [
        'title' => 'B only',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($usersA[0], PushAlert::class, fn ($n) => str_contains($n->title, 'A only'));
    Notification::assertSentTo($usersB[0], PushAlert::class, fn ($n) => str_contains($n->title, 'B only'));
    expect(Notification::sent($usersA[0], PushAlert::class)->filter(fn ($n) => str_contains($n->title, 'B only')))->toHaveCount(0)
        ->and(Notification::sent($usersB[0], PushAlert::class)->filter(fn ($n) => str_contains($n->title, 'A only')))->toHaveCount(0)
        ->and(ReminderDelivery::withoutGlobalScopes()->count())->toBe(2);

    Carbon::setTestNow();
});

it('cancels pending ledger rows when a task is completed or deleted', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 16:00:00');
    $done = addRemindedTask($users[0], $list, [
        'title' => 'Finish',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);
    $gone = addRemindedTask($users[0], $list, [
        'title' => 'Delete',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);

    // Materialise pending due slots.
    test()->artisan('task-reminders:tick')->assertSuccessful();
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $done->id)->where('status', 'pending')->count())->toBe(1);

    actingAs($users[0])->patch("/m/tasks/tasks/{$done->id}", ['done' => true]);
    actingAs($users[0])->delete("/m/tasks/tasks/{$gone->id}");

    Carbon::setTestNow('2026-12-10 17:05:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $done->id)->where('status', 'pending')->count())->toBe(0)
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $gone->id)->where('status', 'pending')->count())->toBe(0);

    Carbon::setTestNow();
});

it('stops overdue series after reassignment removes the only eligible recipient', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 17:05:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Reassign',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
        'assigned_to' => $users[1]->id,
    ]);
    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->first();
    $rule->forceFill(['overdue_every_minutes' => 15, 'overdue_max' => 2, 'notify_at_due' => true])->save();

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[1], PushAlert::class);

    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", ['assigned_to' => $users[0]->id]);
    $list->setVisibility('private'); // users[0] owns; assignee lost list access if private without share — owner still sees.

    // Overdue would be due; owner remains eligible as new assignee.
    Carbon::setTestNow('2026-12-10 17:20:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);
    Notification::assertNotSentTo($users[1], PushAlert::class);

    Carbon::setTestNow();
});

it('preserves date-only send_hour behaviour through the ledger path', function () {
    [$family, $users, $list] = tickFamily();
    ReminderSettings::withoutGlobalScopes()->create(['family_id' => $family->id, 'send_hour' => 9]);
    Carbon::setTestNow(Carbon::parse('2026-12-10 09:05:00', 'UTC'));
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Date only',
        'due_date' => '2026-12-10',
        'remind_offset_minutes' => 0,
    ]);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->first()->series)->toBe('due')
        ->and(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBe('2026-12-10');

    Carbon::setTestNow();
});

it('plans slots with DeliveryPlanner respecting offset 0 → due only', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Plan',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);
    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->first();
    $dueInstant = DeliveryPlanner::dueInstant($task->due_date, '17:00', 9, 'UTC');
    $slots = DeliveryPlanner::slots($rule, $task, $dueInstant, '2026-12-10T17:00');
    expect($slots)->toHaveCount(1)
        ->and($slots[0]['series'])->toBe('due');
});

it('rematerialises cancelled ledger slots after offset change and reopen without re-sending sent identities', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 15:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Rematerialise',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 60,
    ]);

    // Materialise pending pre|0 (fire 16:00).
    test()->artisan('task-reminders:tick')->assertSuccessful();
    $pre = ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'pre')->first();
    expect($pre->status)->toBe('pending')
        ->and(CarbonImmutable::parse($pre->fire_at)->format('H:i'))->toBe('16:00');

    // Offset change cancels pending; next sync must revive with the new fire_at (15:00).
    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", [
        'title' => 'Rematerialise',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 120,
    ])->assertRedirect();
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('status', 'cancelled')->count())->toBe(1);

    Carbon::setTestNow('2026-12-10 14:50:00');
    test()->artisan('task-reminders:tick')->assertSuccessful();
    $revived = ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'pre')->first();
    expect($revived->status)->toBe('pending')
        ->and(CarbonImmutable::parse($revived->fire_at)->format('H:i'))->toBe('15:00')
        ->and($revived->delivery_key)->toBe($pre->delivery_key);

    // Send it, then reopen after complete must not revive the sent identity.
    Carbon::setTestNow('2026-12-10 15:05:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'pre')->value('status'))->toBe('sent');

    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", ['done' => true])->assertRedirect();
    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", [
        'done' => false,
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 120,
    ])->assertRedirect();

    Carbon::setTestNow('2026-12-10 15:10:00');
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'pre')->value('status'))->toBe('sent');

    Carbon::setTestNow();
});
