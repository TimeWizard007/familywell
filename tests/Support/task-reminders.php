<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Collection;
use Modules\Tasks\Task;
use Modules\Tasks\TaskList;

use function Pest\Laravel\actingAs;

/**
 * Shared fixtures for TaskReminders feature tests (P3 tick + P4 edge cases).
 *
 * @return array{0: Family, 1: Collection<int, User>|array<int, User>, 2: TaskList}
 */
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
