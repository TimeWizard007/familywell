<?php

/**
 * FW-003 P5.1: CSRF protection on reminder mutation endpoints.
 * Enables VerifyCsrfToken for real (Laravel skips CSRF while env=testing).
 */

use Illuminate\Support\Carbon;
use Modules\TaskReminders\ReminderRule;
use Modules\TaskReminders\ReminderSnooze;

use function Pest\Laravel\actingAs;

require_once dirname(__DIR__, 2).'/Support/task-reminders.php';

/**
 * Switch out of `testing` so VerifyCsrfToken::runningUnitTests() is false,
 * then prove middleware is actually enforcing 419.
 */
function enableReminderCsrf(): void
{
    app()->detectEnvironment(fn () => 'local');
    expect(app()->environment())->toBe('local')
        ->and(app()->runningUnitTests())->toBeFalse();

    test()->post('/m/task-reminders/action', [
        'action' => 'mark_done',
        'task_id' => 1,
    ])->assertStatus(419);
}

it('rejects missing or invalid CSRF tokens on reminder mutations and accepts a valid token', function () {
    // Build fixtures while CSRF is still skipped (env=testing).
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'CSRF task',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
        'assigned_to' => $users[0]->id,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);
    $token = 'p51-csrf-token';

    enableReminderCsrf();

    $as = fn () => actingAs($users[0])->withSession([
        'active_family_id' => $familyId,
        '_token' => $token,
    ]);

    // Confirm POST — missing token
    $as()->post('/m/task-reminders/action', [
        'action' => 'snooze_15',
        'task_id' => $task->id,
        'occurrence_key' => $key,
    ])->assertStatus(419);

    // Confirm POST — invalid token
    $as()->post('/m/task-reminders/action', [
        '_token' => 'not-the-session-token',
        'action' => 'snooze_15',
        'task_id' => $task->id,
        'occurrence_key' => $key,
    ])->assertStatus(419);

    // Snooze JSON — missing token
    $as()->postJson("/m/task-reminders/tasks/{$task->id}/snooze", [
        'minutes' => 15,
        'occurrence_key' => $key,
    ])->assertStatus(419);

    // Settings — invalid token
    $as()->patch('/m/task-reminders/settings', [
        '_token' => 'bad',
        'send_hour' => 10,
    ])->assertStatus(419);

    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse();

    // Valid token accepted
    $as()->post('/m/task-reminders/action', [
        '_token' => $token,
        'action' => 'snooze_15',
        'task_id' => $task->id,
        'occurrence_key' => $key,
    ])->assertRedirect('/m/tasks/lists/'.$list->id);

    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->where('user_id', $users[0]->id)->exists())->toBeTrue();

    $as()->delete("/m/task-reminders/tasks/{$task->id}/snooze", [
        '_token' => $token,
        'occurrence_key' => $key,
    ])->assertOk();

    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse();

    $as()->patch('/m/task-reminders/settings', [
        '_token' => $token,
        'send_hour' => 11,
    ])->assertRedirect();

    Carbon::setTestNow();
});

it('never mutates reminder state on GET confirm while CSRF middleware is enabled', function () {
    [, $users, $list] = tickFamily();
    $familyId = $users[0]->families()->first()->id;
    Carbon::setTestNow('2026-12-10 16:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'GET safe',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 15,
    ]);
    $key = ReminderRule::effectiveOccurrenceKey($task);
    $done = (bool) $task->done;

    enableReminderCsrf();

    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->get('/m/task-reminders/action?a=snooze_15&task='.$task->id.'&occ='.urlencode((string) $key))
        ->assertOk();
    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->get('/m/task-reminders/action?a=mark_done&task='.$task->id.'&occ='.urlencode((string) $key))
        ->assertOk();

    expect(ReminderSnooze::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse()
        ->and($task->fresh()->done)->toBe($done);

    // CSRF still rejects mutations after the GETs (middleware remains enabled).
    actingAs($users[0])->withSession(['active_family_id' => $familyId])
        ->post('/m/task-reminders/action', [
            'action' => 'mark_done',
            'task_id' => $task->id,
        ])->assertStatus(419);

    Carbon::setTestNow();
});
