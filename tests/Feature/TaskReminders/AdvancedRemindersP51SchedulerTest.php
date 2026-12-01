<?php

/**
 * FW-003 P5.1: exact end-to-end scheduler series for one authorized recipient.
 *
 * Due 15:00 → pre 14:15 / 14:30 / 14:45 → due 15:00 → overdue 15:15 / 15:30 / 15:45
 * = exactly seven scheduled notifications. Repeated ticks must not duplicate.
 * Limits stop further fires. Completion cancels remaining pending slots.
 */

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\PushAlert;
use Modules\TaskReminders\ReminderDelivery;
use Modules\TaskReminders\ReminderRule;

use function Pest\Laravel\actingAs;

require_once dirname(__DIR__, 2).'/Support/task-reminders.php';

it('delivers exactly seven scheduled notifications for the 15:00 series without duplicates', function () {
    [, $users, $list] = tickFamily();
    $assignee = $users[0];
    $other = $users[1];

    Carbon::setTestNow('2026-12-10 13:00:00');
    $task = addRemindedTask($assignee, $list, [
        'title' => 'Exact series',
        'due_date' => '2026-12-10',
        'due_time' => '15:00',
        'remind_offset_minutes' => 45,
        'assigned_to' => $assignee->id,
    ]);
    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->firstOrFail();
    $rule->forceFill([
        'offset_minutes' => 45,
        'repeat_every_minutes' => 15,
        'repeat_max' => 3,
        'notify_at_due' => true,
        'overdue_every_minutes' => 15,
        'overdue_max' => 3,
    ])->save();

    // Materialise the full plan before the first fire.
    test()->artisan('task-reminders:tick')->assertSuccessful();
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'pre')->count())->toBe(3)
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'due')->count())->toBe(1)
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'overdue')->count())->toBe(3);

    $fires = [
        ['2026-12-10 14:15:00', 'pre', 0],
        ['2026-12-10 14:30:00', 'pre', 1],
        ['2026-12-10 14:45:00', 'pre', 2],
        ['2026-12-10 15:00:00', 'due', 0],
        ['2026-12-10 15:15:00', 'overdue', 0],
        ['2026-12-10 15:30:00', 'overdue', 1],
        ['2026-12-10 15:45:00', 'overdue', 2],
    ];

    $sent = 0;
    foreach ($fires as [$at, $series, $seq]) {
        Notification::fake();
        Carbon::setTestNow($at);
        test()->artisan('task-reminders:tick')->assertSuccessful();
        Notification::assertSentTo($assignee, PushAlert::class, fn (PushAlert $n) => str_contains($n->title, 'Exact series'));
        Notification::assertNotSentTo($other, PushAlert::class);
        expect(ReminderDelivery::withoutGlobalScopes()
            ->where('task_id', $task->id)
            ->where('series', $series)
            ->where('seq', $seq)
            ->value('status'))->toBe(ReminderDelivery::STATUS_SENT);
        $sent++;

        // Immediate re-tick must not duplicate.
        Notification::fake();
        test()->artisan('task-reminders:tick')->assertSuccessful();
        Notification::assertNothingSent();
    }

    expect($sent)->toBe(7)
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('status', 'sent')->count())->toBe(7)
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('status', 'pending')->count())->toBe(0);

    // Past configured limits: no additional scheduled notifications.
    Notification::fake();
    Carbon::setTestNow('2026-12-10 16:00:00');
    test()->artisan('task-reminders:tick')->assertSuccessful();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('series', 'overdue')->count())->toBe(3);

    Carbon::setTestNow();
});

it('cancels remaining scheduled notifications when the task is completed mid-series', function () {
    [, $users, $list] = tickFamily();
    $assignee = $users[0];

    Carbon::setTestNow('2026-12-10 13:00:00');
    $task = addRemindedTask($assignee, $list, [
        'title' => 'Complete mid series',
        'due_date' => '2026-12-10',
        'due_time' => '15:00',
        'remind_offset_minutes' => 45,
        'assigned_to' => $assignee->id,
    ]);
    ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->firstOrFail()->forceFill([
        'offset_minutes' => 45,
        'repeat_every_minutes' => 15,
        'repeat_max' => 3,
        'notify_at_due' => true,
        'overdue_every_minutes' => 15,
        'overdue_max' => 3,
    ])->save();

    test()->artisan('task-reminders:tick')->assertSuccessful();

    foreach (['2026-12-10 14:15:00', '2026-12-10 14:30:00', '2026-12-10 14:45:00', '2026-12-10 15:00:00'] as $at) {
        Notification::fake();
        Carbon::setTestNow($at);
        test()->artisan('task-reminders:tick')->assertSuccessful();
        Notification::assertSentTo($assignee, PushAlert::class);
    }

    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('status', 'sent')->count())->toBe(4)
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('status', 'pending')->count())->toBe(3);

    actingAs($assignee)->patch("/m/tasks/tasks/{$task->id}", ['done' => true])->assertRedirect();

    Notification::fake();
    foreach (['2026-12-10 15:15:00', '2026-12-10 15:30:00', '2026-12-10 15:45:00', '2026-12-10 16:00:00'] as $at) {
        Carbon::setTestNow($at);
        test()->artisan('task-reminders:tick')->assertSuccessful();
    }
    Notification::assertNothingSent();
    expect(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('status', 'pending')->count())->toBe(0)
        ->and(ReminderDelivery::withoutGlobalScopes()->where('task_id', $task->id)->where('status', 'sent')->count())->toBe(4);

    Carbon::setTestNow();
});
