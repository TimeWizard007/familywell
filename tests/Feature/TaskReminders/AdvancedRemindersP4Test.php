<?php

/**
 * FW-003 P4: advanced reminder config persistence, confirm actions, push metadata.
 */

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\PushAlert;
use Modules\TaskReminders\ReminderRule;
use Modules\TaskReminders\ReminderSnooze;
use Modules\Tasks\Task;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

require_once dirname(__DIR__, 2).'/Support/task-reminders.php';

it('persists advanced reminder configuration and reloads it on serialize', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Advanced',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
    ]);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->patch("/m/tasks/tasks/{$task->id}", [
            'title' => 'Advanced',
            'due_date' => '2026-12-10',
            'due_time' => '17:00',
            'remind_offset_minutes' => 30,
            'remind_advanced' => true,
            'remind_notify_at_due' => true,
            'remind_repeat_every_minutes' => 15,
            'remind_repeat_max' => 3,
            'remind_overdue_every_minutes' => 10,
            'remind_overdue_max' => 2,
        ])
        ->assertRedirect();

    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->first();
    expect($rule->offset_minutes)->toBe(30)
        ->and($rule->notify_at_due)->toBeTrue()
        ->and($rule->repeat_every_minutes)->toBe(15)
        ->and($rule->repeat_max)->toBe(3)
        ->and($rule->overdue_every_minutes)->toBe(10)
        ->and($rule->overdue_max)->toBe(2);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->get("/m/tasks/lists/{$list->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('tasks.0.remind_offset_minutes', 30)
            ->where('tasks.0.remind_notify_at_due', true)
            ->where('tasks.0.remind_repeat_every_minutes', 15)
            ->where('tasks.0.remind_repeat_max', 3)
            ->where('tasks.0.remind_overdue_every_minutes', 10)
            ->where('tasks.0.remind_overdue_max', 2)
        );
});

it('keeps legacy single-offset saves on simple defaults', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Simple',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
    ]);
    ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->update([
        'notify_at_due' => true,
        'repeat_every_minutes' => 15,
        'repeat_max' => 3,
        'overdue_every_minutes' => 10,
        'overdue_max' => 2,
    ]);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->patch("/m/tasks/tasks/{$task->id}", [
            'title' => 'Simple',
            'due_date' => '2026-12-10',
            'due_time' => '17:00',
            'remind_offset_minutes' => 15,
        ])
        ->assertRedirect();

    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->first();
    expect($rule->offset_minutes)->toBe(15)
        ->and($rule->notify_at_due)->toBeFalse()
        ->and($rule->repeat_every_minutes)->toBeNull()
        ->and($rule->repeat_max)->toBe(1)
        ->and($rule->overdue_max)->toBe(0);
});

it('rejects invalid advanced reminder fields', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Bad',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
    ]);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->from("/m/tasks/lists/{$list->id}")
        ->patch("/m/tasks/tasks/{$task->id}", [
            'title' => 'Bad',
            'due_date' => '2026-12-10',
            'due_time' => '17:00',
            'remind_offset_minutes' => 30,
            'remind_advanced' => true,
            'remind_repeat_every_minutes' => 0,
            'remind_repeat_max' => 3,
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('remind_repeat_every_minutes');
});

it('shows a confirm page for push actions without mutating on GET', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Confirm',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->get('/m/task-reminders/action?a=snooze_15&task='.$task->id.'&occ='.urlencode($key))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('task-reminders/confirm')
            ->where('ok', true)
            ->where('taskId', $task->id)
            ->where('action', 'snooze_15')
        );

    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse();

    Carbon::setTestNow();
});

it('performs snooze and mark-done only on confirmed POST', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Act',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->post('/m/task-reminders/action', [
            'action' => 'snooze_15',
            'task_id' => $task->id,
            'occurrence_key' => $key,
        ])
        ->assertRedirect('/m/tasks/lists/'.$list->id);

    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->where('user_id', $users[0]->id)->exists())->toBeTrue();
    $task->refresh();
    expect($task->due_date->toDateString())->toBe('2026-12-10')->and($task->due_time)->toBe('17:00');

    $done = addRemindedTask($users[0], $list, [
        'title' => 'Finish',
        'due_date' => '2026-12-10',
        'due_time' => '18:00',
        'remind_offset_minutes' => 0,
    ]);
    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->post('/m/task-reminders/action', [
            'action' => 'mark_done',
            'task_id' => $done->id,
        ])
        ->assertRedirect('/m/tasks/lists/'.$list->id);
    expect($done->fresh()->done)->toBeTrue();

    Carbon::setTestNow();
});

it('rejects stale confirm actions and unauthenticated access', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Stale',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->get('/m/task-reminders/action?a=snooze_15&task='.$task->id.'&occ=1999-01-01T00:00')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('ok', false)->where('reason', 'stale'));

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->from('/m/tasks')
        ->post('/m/task-reminders/action', [
            'action' => 'snooze_15',
            'task_id' => $task->id,
            'occurrence_key' => '1999-01-01T00:00',
        ])
        ->assertRedirect()
        ->assertSessionHasErrors('occurrence_key');

    auth()->logout();
    get('/m/task-reminders/action?a=snooze_15&task='.$task->id)->assertRedirect();
});

it('attaches reminder action metadata on tick deliveries for in-app and push', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 17:05:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Meta',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
        'assigned_to' => $users[0]->id,
    ]);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class, function (PushAlert $n) use ($task) {
        return $n->data['kind'] === 'task_reminder'
            && (int) $n->data['taskId'] === (int) $task->id
            && count($n->actions) === 2
            && $n->actions[0]['action'] === 'snooze_15'
            && $n->actions[1]['action'] === 'mark_done';
    });

    Carbon::setTestNow();
});
