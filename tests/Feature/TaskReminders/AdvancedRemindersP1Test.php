<?php

/**
 * FW-003 P1: schema, config defaults, ledger backfill, snooze persistence.
 * Tick delivery behaviour is intentionally unchanged (still reminded_for).
 */

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Modules\Notifications\PushAlert;
use Modules\TaskReminders\ReminderDelivery;
use Modules\TaskReminders\ReminderRecipientState;
use Modules\TaskReminders\ReminderRule;
use Modules\TaskReminders\ReminderSnooze;

use function Pest\Laravel\actingAs;

require_once dirname(__DIR__, 2).'/Support/task-reminders.php';

it('migrates advanced reminder tables and columns', function () {
    test()->artisan('modules:migrate')->assertExitCode(0);

    expect(Schema::hasColumns('task_reminders_rules', [
        'repeat_every_minutes',
        'repeat_max',
        'notify_at_due',
        'overdue_every_minutes',
        'overdue_max',
    ]))->toBeTrue()
        ->and(Schema::hasTable('task_reminders_deliveries'))->toBeTrue()
        ->and(Schema::hasTable('task_reminders_recipient_states'))->toBeTrue()
        ->and(Schema::hasTable('task_reminders_snoozes'))->toBeTrue();
});

it('defaults new offsets to single-reminder behaviour and maps offset 0 to notify_at_due', function () {
    [, $users, $list] = tickFamily();

    $timed = addRemindedTask($users[0], $list, [
        'title' => 'Pre',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);
    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $timed->id)->first();
    expect($rule->offset_minutes)->toBe(15)
        ->and($rule->notify_at_due)->toBeFalse()
        ->and($rule->repeat_max)->toBe(1)
        ->and($rule->repeat_every_minutes)->toBeNull()
        ->and($rule->overdue_max)->toBe(0)
        ->and($rule->overdue_every_minutes)->toBeNull();

    $atDue = addRemindedTask($users[0], $list, [
        'title' => 'At due',
        'due_date' => '2026-12-11',
        'due_time' => '09:00',
        'remind_offset_minutes' => 0,
    ]);
    $dueRule = ReminderRule::withoutGlobalScopes()->where('task_id', $atDue->id)->first();
    expect($dueRule->offset_minutes)->toBe(0)
        ->and($dueRule->notify_at_due)->toBeTrue()
        ->and($dueRule->repeat_max)->toBe(1);
});

it('backfills reminded_for into the delivery ledger as sent without inventing recipient rows', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Already sent',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);
    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->first();
    $key = '2026-12-10T17:00';
    $rule->forceFill(['reminded_for' => $key, 'last_sent_at' => '2026-12-10 16:45:00'])->save();

    // Re-run backfill migration body (idempotent).
    $migration = require base_path('modules/task_reminders/database/migrations/2026_12_01_100400_backfill_task_reminders_deliveries_from_reminded_for.php');
    $migration->up();
    $migration->up();

    $delivery = ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->first();
    expect($delivery)->not->toBeNull()
        ->and($delivery->occurrence_key)->toBe($key)
        ->and($delivery->series)->toBe(ReminderDelivery::SERIES_PRE)
        ->and($delivery->seq)->toBe(0)
        ->and($delivery->user_id)->toBeNull()
        ->and($delivery->status)->toBe(ReminderDelivery::STATUS_SENT)
        ->and($delivery->delivery_key)->toBe($task->id.'|'.$key.'|pre|0')
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->count())->toBe(1)
        ->and(ReminderRecipientState::withoutGlobalScopes()->count())->toBe(0);

    // offset 0 historical → due series
    $atDue = addRemindedTask($users[0], $list, [
        'title' => 'Was at due',
        'due_date' => '2026-12-12',
        'remind_offset_minutes' => 0,
    ]);
    $dueRule = ReminderRule::withoutGlobalScopes()->where('task_id', $atDue->id)->first();
    expect($dueRule->notify_at_due)->toBeTrue();
    $dueKey = ReminderRule::occurrenceKey($atDue->due_date, null);
    $dueRule->forceFill(['reminded_for' => $dueKey, 'last_sent_at' => now()])->save();
    $migration->up();
    $dueDelivery = ReminderDelivery::withoutGlobalScopes()->where('task_id', $atDue->id)->first();
    expect($dueDelivery->series)->toBe(ReminderDelivery::SERIES_DUE)
        ->and($dueDelivery->status)->toBe(ReminderDelivery::STATUS_SENT);
});

it('still stamps reminded_for after a successful ledger send (observability mirror)', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 16:50:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Bins',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))
        ->toBe('2026-12-10T17:00')
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('status', 'sent')->count())
        ->toBe(1);

    Carbon::setTestNow();
});

it('stores per-user snooze without changing task due date or time', function () {
    [, $users, $list] = tickFamily();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Call',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);
    $now = CarbonImmutable::parse('2026-12-10 16:00:00', 'UTC');
    // activeFor() compares until_at with wall-clock now, so the assertion has to sit inside the snooze window.
    Carbon::setTestNow($now);

    $snooze = ReminderSnooze::setFor($task, $users[0], $key, 15, $now);
    expect($snooze->duration_minutes)->toBe(15)
        ->and($snooze->until_at->equalTo($now->addMinutes(15)))->toBeTrue()
        ->and(ReminderSnooze::activeFor($task->id, $users[0]->id, $key))->not->toBeNull()
        ->and(ReminderSnooze::activeFor($task->id, $users[1]->id, $key))->toBeNull();

    $task->refresh();
    expect($task->due_date->toDateString())->toBe('2026-12-10')
        ->and($task->due_time)->toBe('17:00');

    // Last write wins across devices for the same user.
    ReminderSnooze::setFor($task, $users[0], $key, 30, $now);
    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->where('user_id', $users[0]->id)->count())->toBe(1)
        ->and(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->value('duration_minutes'))->toBe(30);

    expect(ReminderSnooze::validDuration(15))->toBeTrue()
        ->and(ReminderSnooze::validDuration(7))->toBeFalse()
        ->and(ReminderSnooze::validDuration(ReminderSnooze::DEFAULT_DURATION))->toBeTrue();

    Carbon::setTestNow();
});

it('rejects invalid advanced config helpers', function () {
    expect(ReminderRule::validRepeatEvery(null))->toBeTrue()
        ->and(ReminderRule::validRepeatEvery(0))->toBeFalse()
        ->and(ReminderRule::validRepeatEvery(60))->toBeTrue()
        ->and(ReminderRule::validRepeatMax(1))->toBeTrue()
        ->and(ReminderRule::validRepeatMax(0))->toBeFalse()
        ->and(ReminderRule::validRepeatMax(ReminderRule::MAX_REPEAT_COUNT + 1))->toBeFalse()
        ->and(ReminderRule::validOverdueMax(0))->toBeTrue()
        ->and(ReminderRule::validOverdueMax(-1))->toBeFalse();
});

it('builds delivery keys that separate shared slots from per-user snooze wakes', function () {
    expect(ReminderDelivery::makeKey(9, '2026-12-10T17:00', 'pre', 0))->toBe('9|2026-12-10T17:00|pre|0')
        ->and(ReminderDelivery::makeKey(9, '2026-12-10T17:00', 'snooze', 0, 42))->toBe('9|2026-12-10T17:00|snooze|0|u42');
});

it('preserves occurrence identity helpers used by recurring tasks', function () {
    [$family, $users, $list] = tickFamily(['recurring_todos']);
    $family->forceFill(['timezone' => 'UTC'])->save();
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Weekly',
        'due_date' => '2026-12-01',
        'due_time' => '17:00',
        'remind_offset_minutes' => 1440,
        'recurrence' => 'weekly',
    ]);
    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", ['done' => true])->assertRedirect();
    $effective = ReminderRule::effectiveDue($task->fresh());
    expect($effective)->not->toBeNull()
        ->and(ReminderRule::occurrenceKey($effective['date'], $effective['time']))
        ->toBe(ReminderRule::effectiveOccurrenceKey($task->fresh()));
});
