<?php

/**
 * P4 final validation: DST / timezone edges, recurrence interactions, family zone changes.
 * Reuses TickRemindersTest helpers (tickFamily / addRemindedTask) — no duplicate fixture setup.
 */

use App\Support\Tenancy\FamilyClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\PushAlert;
use Modules\RecurringTodos\RecurringRule;
use Modules\TaskReminders\ReminderRule;
use Modules\Tasks\Task;

use function Pest\Laravel\actingAs;

require_once dirname(__DIR__, 2).'/Support/task-reminders.php';

it('follows PHP DateTime semantics for Europe/Warsaw spring-forward and fall-back due times', function () {
    $tz = 'Europe/Warsaw';

    // 2026-03-29: clocks jump 02:00 → 03:00. Nonexistent 02:30 folds forward to 03:30 CEST.
    $springGap = ReminderRule::fireAt(Carbon::parse('2026-03-29'), '02:30', 0, 9, $tz);
    expect($springGap->timezone->getName())->toBe($tz)
        ->and($springGap->format('Y-m-d H:i P'))->toBe('2026-03-29 03:30 +02:00');

    // Same wall after the jump is a real CEST instant (identical to the folded gap).
    $springReal = ReminderRule::fireAt(Carbon::parse('2026-03-29'), '03:30', 0, 9, $tz);
    expect($springReal->equalTo($springGap))->toBeTrue();

    // Offset that crosses the spring gap uses absolute minutes (03:30 − 90m → 01:00 CET).
    $acrossGap = ReminderRule::fireAt(Carbon::parse('2026-03-29'), '03:30', 90, 9, $tz);
    expect($acrossGap->format('Y-m-d H:i P'))->toBe('2026-03-29 01:00 +01:00');

    // 2026-10-25: clocks fall back 03:00 → 02:00. Ambiguous 02:30 resolves to the later (CET) occurrence.
    $fall = ReminderRule::fireAt(Carbon::parse('2026-10-25'), '02:30', 0, 9, $tz);
    expect($fall->format('Y-m-d H:i P'))->toBe('2026-10-25 02:30 +01:00');

    // Midnight-crossing offset stays on the previous local calendar day.
    $preMidnight = ReminderRule::fireAt(Carbon::parse('2026-03-30'), '00:30', 60, 9, $tz);
    expect($preMidnight->format('Y-m-d H:i'))->toBe('2026-03-29 23:30');
});

it('fires a Warsaw timed reminder across the spring DST boundary at the folded instant', function () {
    [, $users, $list] = tickFamily(tz: 'Europe/Warsaw');
    // Due stored as 02:30 (nonexistent) → fireAt folds to 03:30 CEST. Tick at 03:35 local.
    Carbon::setTestNow(Carbon::parse('2026-03-29 03:35:00', 'Europe/Warsaw')->utc());
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Spring gap',
        'due_date' => '2026-03-29',
        'due_time' => '02:30',
        'remind_offset_minutes' => 0,
    ]);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class, fn ($n) => str_contains($n->title, 'Spring gap'));
    // Ledger key keeps the stored wall time (02:30), not the folded instant.
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))
        ->toBe('2026-03-29T02:30');

    Carbon::setTestNow();
});

it('fires a Warsaw fall-back ambiguous due at the CET occurrence PHP picks', function () {
    [, $users, $list] = tickFamily(tz: 'Europe/Warsaw');
    // Ambiguous 02:30 → CET (+01). Before that instant (still on CEST side of the overlap) → not due yet.
    Carbon::setTestNow(Carbon::parse('2026-10-25 02:15:00', 'Europe/Warsaw')->utc());
    // Force the earlier (CEST) reading of "02:15" by pinning via UTC: 00:15 UTC = 02:15 CEST.
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-25 00:15:00', 'UTC'));
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Fall back',
        'due_date' => '2026-10-25',
        'due_time' => '02:30',
        'remind_offset_minutes' => 0,
    ]);

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();

    // 01:35 UTC = 02:35 CET — past the PHP-chosen ambiguous due.
    Carbon::setTestNow(CarbonImmutable::parse('2026-10-25 01:35:00', 'UTC'));
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class, fn ($n) => str_contains($n->title, 'Fall back'));
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))
        ->toBe('2026-10-25T02:30');

    Carbon::setTestNow();
});

it('recomputes fire_at after the family timezone changes', function () {
    [$family, $users, $list] = tickFamily(tz: 'Europe/Warsaw');
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-10 16:05:00', 'UTC'));
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Zone move',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
    ]);

    // 16:05 UTC = 17:05 Warsaw → due in Warsaw.
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[0], PushAlert::class);

    ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->update([
        'reminded_for' => null,
        'last_sent_at' => null,
    ]);

    $family->forceFill(['timezone' => 'America/Los_Angeles'])->save();
    FamilyClock::forget((int) $family->id);

    // Same UTC instant is morning in LA — not past 17:00 local.
    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBeNull();

    Carbon::setTestNow();
});

it('keeps every recurring_todos interval advance unchanged alongside reminders', function () {
    $anchor = Carbon::parse('2026-01-15');
    foreach (RecurringRule::INTERVALS as $interval) {
        expect(RecurringRule::valid($interval))->toBeTrue();
        $next = RecurringRule::advance($anchor, $interval);
        expect($next)->toBeInstanceOf(Carbon::class)
            ->and($next->gt($anchor))->toBeTrue();
    }
    expect(RecurringRule::advance($anchor, '2:week')->toDateString())->toBe('2026-01-29')
        ->and(RecurringRule::advance(Carbon::parse('2026-01-31'), 'monthly')->toDateString())->toBe('2026-02-28');
});

it('uses the overdue open due for incomplete recurring tasks, not next_occurrence', function () {
    [, $users, $list] = tickFamily(['recurring_todos']);
    Carbon::setTestNow('2026-12-10 12:00:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Overdue recurring',
        'due_date' => '2026-12-01',
        'due_time' => '09:00',
        'remind_offset_minutes' => 0,
        'recurrence' => 'weekly',
    ]);
    expect($task->done)->toBeFalse();
    $rule = RecurringRule::withoutGlobalScopes()->where('task_id', $task->id)->first();
    expect($rule)->not->toBeNull()
        ->and(ReminderRule::effectiveOccurrenceKey($task))->toBe('2026-12-01T09:00')
        ->and(ReminderRule::effectiveOccurrenceKey($task))->not->toBe($rule->next_occurrence->toDateString().'T09:00');

    Carbon::setTestNow();
});

it('re-arms after reassignment keeps the new assignee as the only recipient', function () {
    [, $users, $list] = tickFamily();
    Carbon::setTestNow('2026-12-10 17:05:00');
    $task = addRemindedTask($users[0], $list, [
        'title' => 'Hand off',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'remind_offset_minutes' => 0,
        'assigned_to' => $users[0]->id,
    ]);

    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", [
        'title' => 'Hand off',
        'due_date' => '2026-12-10',
        'due_time' => '17:00',
        'assigned_to' => $users[1]->id,
    ])->assertRedirect();

    Notification::fake();
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertSentTo($users[1], PushAlert::class, fn ($n) => str_contains($n->title, 'Hand off'));
    Notification::assertNotSentTo($users[0], PushAlert::class);

    Carbon::setTestNow();
});

it('upgrade enablement does not invent reminder rows for pre-existing tasks', function () {
    // Mirrors a v1.3.0-invite.2 family that already had Tasks: companion module turns on,
    // but no ReminderRule is created until the user sets remind_offset_minutes.
    [$family, $users, $list] = tickFamily();
    // Simulate "old" tasks created without a reminder field: delete any rules the POST helper might have left,
    // then create a dated task with no remind_offset_minutes.
    ReminderRule::withoutGlobalScopes()->delete();
    actingAs($users[0])->post("/m/tasks/lists/{$list->id}/tasks", [
        'title' => 'Legacy chore',
        'due_date' => '2026-12-20',
        'due_time' => '10:00',
    ])->assertRedirect();
    $task = Task::withoutGlobalScopes()->where('title', 'Legacy chore')->first();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse();

    // Re-run enable-with-tasks (idempotent upgrade path).
    $migration = require base_path('modules/task_reminders/database/migrations/2026_11_30_120200_enable_task_reminders_with_tasks.php');
    $migration->up();

    expect(DB::table('family_modules')->where([
        'family_id' => $family->id,
        'module_id' => 'task_reminders',
        'enabled' => true,
    ])->exists())->toBeTrue()
        ->and(ReminderRule::withoutGlobalScopes()->count())->toBe(0);

    Notification::fake();
    Carbon::setTestNow('2026-12-20 10:05:00');
    test()->artisan('task-reminders:tick')->assertSuccessful();
    Notification::assertNothingSent();

    Carbon::setTestNow();
});
