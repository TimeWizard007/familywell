<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Modules\RecurringTodos\RecurringRule;
use Modules\TaskReminders\ReminderRule;
use Modules\TaskReminders\ReminderSettings;
use Modules\Tasks\Task;
use Modules\Tasks\TaskList;

use function Pest\Laravel\actingAs;

function remindersFamily(array $extra = []): array
{
    $users = User::factory()->count(2)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id]);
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

    return [$family, $users];
}

it('persists one reminder offset per list task and exposes it on serialize', function () {
    [, $users] = remindersFamily();
    actingAs($users[0])->post('/m/tasks/lists', ['name' => 'Chores']);
    $list = TaskList::withoutGlobalScopes()->first();

    actingAs($users[0])->post("/m/tasks/lists/{$list->id}/tasks", [
        'title' => 'Bins out',
        'due_date' => '2026-12-10',
        'due_time' => '17:30',
        'remind_offset_minutes' => 15,
    ])->assertRedirect();

    $task = Task::withoutGlobalScopes()->first();
    $rule = ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->first();
    expect($rule->offset_minutes)->toBe(15)
        ->and($rule->reminded_for)->toBeNull();

    actingAs($users[0])->get("/m/tasks/lists/{$list->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('tasks/list')
        ->where('tasks.0.remind_offset_minutes', 15)
        ->where('tasks.0.remind_send_hour', 9));
});

it('clears the reminder when offset is null or the due date is cleared', function () {
    [, $users] = remindersFamily();
    actingAs($users[0])->post('/m/tasks/lists', ['name' => 'Chores']);
    $list = TaskList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/tasks/lists/{$list->id}/tasks", [
        'title' => 'Call',
        'due_date' => '2026-12-11',
        'remind_offset_minutes' => 1440,
    ]);
    $task = Task::withoutGlobalScopes()->first();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeTrue();

    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", [
        'title' => 'Call',
        'due_date' => '2026-12-11',
        'remind_offset_minutes' => null,
    ])->assertRedirect();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse();

    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", [
        'title' => 'Call',
        'due_date' => '2026-12-11',
        'remind_offset_minutes' => 60,
    ]);
    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", [
        'title' => 'Call',
        'due_date' => null,
    ])->assertRedirect();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->exists())->toBeFalse();
});

it('rejects an offset over 30 days and leaves the rule alone when the field is omitted', function () {
    [, $users] = remindersFamily();
    actingAs($users[0])->post('/m/tasks/lists', ['name' => 'Chores']);
    $list = TaskList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/tasks/lists/{$list->id}/tasks", [
        'title' => 'Tax',
        'due_date' => '2026-12-12',
        'remind_offset_minutes' => 30,
    ]);
    $task = Task::withoutGlobalScopes()->first();

    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", [
        'title' => 'Tax',
        'due_date' => '2026-12-12',
        'remind_offset_minutes' => ReminderRule::MAX_OFFSET + 1,
    ])->assertSessionHasErrors('remind_offset_minutes');
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('offset_minutes'))->toBe(30);

    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", [
        'title' => 'Tax return',
        'due_date' => '2026-12-12',
    ])->assertRedirect();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('offset_minutes'))->toBe(30)
        ->and($task->fresh()->title)->toBe('Tax return');
});

it('defaults a missing due date to today when a reminder is set', function () {
    [, $users] = remindersFamily();
    actingAs($users[0])->post('/m/tasks/lists', ['name' => 'Chores']);
    $list = TaskList::withoutGlobalScopes()->first();

    actingAs($users[0])->post("/m/tasks/lists/{$list->id}/tasks", [
        'title' => 'Undated',
        'remind_offset_minutes' => 0,
    ])->assertRedirect();

    $task = Task::withoutGlobalScopes()->first();
    expect($task->due_date)->not->toBeNull()
        ->and(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('offset_minutes'))->toBe(0);
});

it('ignores reminders when the module is disabled', function () {
    [$family, $users] = remindersFamily();
    actingAs($users[0])->post('/m/tasks/lists', ['name' => 'Chores']);
    $list = TaskList::withoutGlobalScopes()->first();
    app(ModuleRegistry::class)->disable('task_reminders', $family->id);

    actingAs($users[0])->post("/m/tasks/lists/{$list->id}/tasks", [
        'title' => 'Quiet',
        'due_date' => '2026-12-13',
        'remind_offset_minutes' => 15,
    ])->assertRedirect();

    expect(ReminderRule::withoutGlobalScopes()->count())->toBe(0);

    actingAs($users[0])->get("/m/tasks/lists/{$list->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->missing('tasks.0.remind_offset_minutes'));
});

it('updates the family date-only send hour', function () {
    [, $users] = remindersFamily();

    actingAs($users[0])->patch('/m/task-reminders/settings', ['send_hour' => 18])->assertRedirect();
    expect(ReminderSettings::withoutGlobalScopes()->value('send_hour'))->toBe(18);

    actingAs($users[0])->patch('/m/task-reminders/settings', ['send_hour' => 25])->assertSessionHasErrors('send_hour');
});

it('clears the ledger when the due changes, offset changes, or the task is reopened', function () {
    [, $users] = remindersFamily();
    actingAs($users[0])->post('/m/tasks/lists', ['name' => 'Chores']);
    $list = TaskList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/tasks/lists/{$list->id}/tasks", [
        'title' => 'Pay rent',
        'due_date' => '2026-12-14',
        'due_time' => '09:00',
        'remind_offset_minutes' => 60,
    ]);
    $task = Task::withoutGlobalScopes()->first();
    ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->update([
        'reminded_for' => '2026-12-14T09:00',
        'last_sent_at' => now(),
    ]);

    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", [
        'title' => 'Pay rent',
        'due_date' => '2026-12-15',
        'due_time' => '09:00',
    ])->assertRedirect();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBeNull();

    ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->update(['reminded_for' => '2026-12-15T09:00']);
    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", [
        'title' => 'Pay rent',
        'due_date' => '2026-12-15',
        'due_time' => '09:00',
        'remind_offset_minutes' => 120,
    ])->assertRedirect();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBeNull()
        ->and(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('offset_minutes'))->toBe(120);

    ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->update(['reminded_for' => '2026-12-15T09:00']);
    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", ['done' => true])->assertRedirect();
    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", ['done' => false])->assertRedirect();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBeNull();
});

it('uses next_occurrence as the effective due when a recurring task is done', function () {
    [, $users] = remindersFamily(['recurring_todos']);
    actingAs($users[0])->post('/m/tasks/lists', ['name' => 'Chores']);
    $list = TaskList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/tasks/lists/{$list->id}/tasks", [
        'title' => 'Bins',
        'due_date' => '2026-12-01',
        'due_time' => '17:00',
        'remind_offset_minutes' => 1440,
        'recurrence' => 'weekly',
    ]);
    $task = Task::withoutGlobalScopes()->first();
    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", ['done' => true])->assertRedirect();

    $next = RecurringRule::withoutGlobalScopes()->where('task_id', $task->id)->first()->next_occurrence;
    $effective = ReminderRule::effectiveDue($task->fresh());
    expect($effective)->not->toBeNull()
        ->and($effective['date']->toDateString())->toBe($next->toDateString())
        ->and($effective['time'])->toBe('17:00')
        ->and(ReminderRule::occurrenceKey($effective['date'], $effective['time']))->toBe($next->toDateString().'T17:00');
});

it('enables task_reminders for families that already have tasks on migrate', function () {
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    // Pretend Tasks was on before this addon shipped.
    test()->artisan('modules:migrate')->assertExitCode(0);
    DB::table('family_modules')->where(['family_id' => $family->id, 'module_id' => 'task_reminders'])->delete();
    DB::table('family_modules')->updateOrInsert(
        ['family_id' => $family->id, 'module_id' => 'tasks'],
        ['enabled' => true],
    );

    // Re-run the enable-with-tasks migration body.
    $migration = require base_path('modules/task_reminders/database/migrations/2026_11_30_120200_enable_task_reminders_with_tasks.php');
    $migration->up();

    expect(DB::table('family_modules')->where([
        'family_id' => $family->id,
        'module_id' => 'task_reminders',
        'enabled' => true,
    ])->exists())->toBeTrue();
});

it('enables task_reminders with tasks by default but preserves an explicit opt-out', function () {
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    test()->artisan('modules:migrate')->assertExitCode(0);
    $reg = app(ModuleRegistry::class);

    // Fresh enable of Tasks → companion turns on (no prior choice).
    DB::table('family_modules')->where('family_id', $family->id)->delete();
    $reg->enable('tasks', $family->id);
    expect($reg->isEnabled('task_reminders', $family->id))->toBeTrue();

    // Explicit opt-out survives Tasks disable/re-enable.
    $reg->disable('task_reminders', $family->id);
    $reg->disable('tasks', $family->id);
    $reg->enable('tasks', $family->id);
    expect($reg->isEnabled('tasks', $family->id))->toBeTrue()
        ->and($reg->isEnabled('task_reminders', $family->id))->toBeFalse();

    // Reminder rows survive disable/re-enable of the addon.
    $reg->enable('task_reminders', $family->id);
    actingAs($user)->withSession(['active_family_id' => $family->id])
        ->post('/m/tasks/lists', ['name' => 'Chores']);
    $list = TaskList::withoutGlobalScopes()->first();
    actingAs($user)->post("/m/tasks/lists/{$list->id}/tasks", [
        'title' => 'Keep me',
        'due_date' => '2026-12-20',
        'remind_offset_minutes' => 30,
    ]);
    $taskId = Task::withoutGlobalScopes()->value('id');
    $reg->disable('task_reminders', $family->id);
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $taskId)->value('offset_minutes'))->toBe(30);
    $reg->enable('task_reminders', $family->id);
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $taskId)->value('offset_minutes'))->toBe(30);
});

it('keeps a pre-occurrence reminder armed across recurring-todos:tick and title edits while done', function () {
    [$family, $users] = remindersFamily(['recurring_todos']);
    $family->forceFill(['timezone' => 'UTC'])->save();
    actingAs($users[0])->post('/m/tasks/lists', ['name' => 'Chores']);
    $list = TaskList::withoutGlobalScopes()->first();

    Carbon::setTestNow('2026-12-08 10:00:00');
    actingAs($users[0])->post("/m/tasks/lists/{$list->id}/tasks", [
        'title' => 'Bins',
        'due_date' => '2026-12-07',
        'due_time' => '17:30',
        'remind_offset_minutes' => 1440,
        'recurrence' => 'daily',
    ]);
    $task = Task::withoutGlobalScopes()->first();
    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", ['done' => true])->assertRedirect();

    $next = RecurringRule::withoutGlobalScopes()->where('task_id', $task->id)->first()->next_occurrence;
    $key = ReminderRule::effectiveOccurrenceKey($task->fresh());
    expect($key)->toBe($next->toDateString().'T17:30');

    // Simulate P3 having sent the day-ahead reminder for the next occurrence.
    ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->update([
        'reminded_for' => $key,
        'last_sent_at' => now(),
    ]);

    // An unrelated edit while still done must not wipe that ledger entry.
    actingAs($users[0])->patch("/m/tasks/tasks/{$task->id}", [
        'title' => 'Bins out',
        'due_date' => '2026-12-07',
        'due_time' => '17:30',
    ])->assertRedirect();
    expect(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBe($key);

    // Tick rolls due_date onto next_occurrence; effective key stays the same → not re-armed.
    test()->artisan('recurring-todos:tick')->assertSuccessful();
    $task->refresh();
    expect($task->done)->toBeFalse()
        ->and($task->due_date->toDateString())->toBe($next->toDateString())
        ->and($task->due_time)->toBe('17:30')
        ->and(ReminderRule::effectiveOccurrenceKey($task))->toBe($key)
        ->and(ReminderRule::withoutGlobalScopes()->where('task_id', $task->id)->value('reminded_for'))->toBe($key);

    Carbon::setTestNow();
});

it('uses the overdue due_date while an open occurrence is incomplete', function () {
    [, $users] = remindersFamily();
    actingAs($users[0])->post('/m/tasks/lists', ['name' => 'Chores']);
    $list = TaskList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/tasks/lists/{$list->id}/tasks", [
        'title' => 'Late',
        'due_date' => '2026-01-01',
        'due_time' => '09:00',
        'remind_offset_minutes' => 0,
    ]);
    $task = Task::withoutGlobalScopes()->first();
    expect($task->done)->toBeFalse()
        ->and(ReminderRule::effectiveOccurrenceKey($task))->toBe('2026-01-01T09:00');
});
