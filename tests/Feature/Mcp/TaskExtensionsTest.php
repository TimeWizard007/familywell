<?php

use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Modules\ImportantTodos\ImportantFlag;
use Modules\RecurringTodos\RecurringRule;
use Modules\TaskReminders\ReminderRule;
use Modules\Vehicles\MaintenanceTasks;
use Modules\Vehicles\Vehicle;
use Modules\Vehicles\VehicleMaintenanceHistory;

// The Tasks tools fire the same task.serialize / task.saved hooks as the web editor, and extensions add
// their parameters through task.mcp.schema — so Important and Recurring to-dos (and Vehicles' "maintenance
// task done") work over MCP without the Tasks module knowing about them.

function toolSchema(string $token, string $tool): array
{
    return collect(mcpCall($token, 'tools/list')->json('result.tools'))->firstWhere('name', $tool)['inputSchema']['properties'];
}

it('offers important + recurrence only when those modules are on, and persists them', function () {
    [$family, $users] = mcpFamily(['tasks', 'important_todos', 'recurring_todos']);
    $token = mcpConnect($users[0], $family->id, ['tasks' => 'write'])['access_token'];

    expect(toolSchema($token, 'tasks_create_task'))->toHaveKeys(['important', 'recurrence'])
        ->and(toolSchema($token, 'tasks_update_task'))->toHaveKeys(['important', 'recurrence']);

    [, $list] = mcpTool($token, 'tasks_create_list', ['name' => 'Home']);
    [, $task] = mcpTool($token, 'tasks_create_task', ['list_id' => $list['id'], 'title' => 'Bins out', 'important' => true, 'recurrence' => 'weekly', 'due_date' => '2026-10-05']);
    expect($task['important'])->toBeTrue()->and($task['recurrence'])->toBe('weekly')
        ->and(ImportantFlag::withoutGlobalScopes()->where('task_id', $task['id'])->value('important'))->toBeTrue()
        ->and(RecurringRule::withoutGlobalScopes()->where('task_id', $task['id'])->value('next_occurrence')->toDateString())->toBe('2026-10-12');

    [, $upd] = mcpTool($token, 'tasks_update_task', ['task_id' => $task['id'], 'important' => false, 'recurrence' => 'none']);
    expect($upd['important'])->toBeFalse()->and($upd['recurrence'])->toBeNull();

    [, $got] = mcpTool($token, 'tasks_get_list', ['list_id' => $list['id']]);
    expect($got['tasks'][0])->toHaveKeys(['important', 'recurrence']);
});

it('leaves the parameters out when the extensions are off', function () {
    [$family, $users] = mcpFamily(['tasks']);
    // Enabling tasks also default-enables task_reminders; opt out to assert schema without addons.
    app(ModuleRegistry::class)->disable('task_reminders', $family->id);
    $token = mcpConnect($users[0], $family->id, ['tasks' => 'write'])['access_token'];

    expect(toolSchema($token, 'tasks_create_task'))
        ->not->toHaveKey('important')
        ->not->toHaveKey('recurrence')
        ->not->toHaveKey('remind_offset_minutes');
});

it('offers remind_offset_minutes when task_reminders is on, and persists it', function () {
    [$family, $users] = mcpFamily(['tasks', 'task_reminders']);
    $token = mcpConnect($users[0], $family->id, ['tasks' => 'write'])['access_token'];

    expect(toolSchema($token, 'tasks_create_task'))->toHaveKey('remind_offset_minutes')
        ->and(toolSchema($token, 'tasks_update_task'))->toHaveKey('remind_offset_minutes');

    [, $list] = mcpTool($token, 'tasks_create_list', ['name' => 'Home']);
    [, $task] = mcpTool($token, 'tasks_create_task', [
        'list_id' => $list['id'],
        'title' => 'Bins out',
        'due_date' => '2026-12-20',
        'due_time' => '17:00',
        'remind_offset_minutes' => 30,
    ]);
    expect($task['remind_offset_minutes'])->toBe(30)
        ->and(ReminderRule::withoutGlobalScopes()->where('task_id', $task['id'])->value('offset_minutes'))->toBe(30);

    [, $upd] = mcpTool($token, 'tasks_update_task', ['task_id' => $task['id'], 'remind_offset_minutes' => null]);
    expect($upd['remind_offset_minutes'])->toBeNull()
        ->and(ReminderRule::withoutGlobalScopes()->where('task_id', $task['id'])->exists())->toBeFalse();
});

it('completes a car service when its reminder task is ticked off over MCP', function () {
    [$family, $users] = mcpFamily(['tasks', 'vehicles', 'spending']);
    CurrentFamily::set($family->id);
    $car = Vehicle::create(['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 150000]);
    $oil = $car->maintenanceSchedules()->create(['name' => 'Oil & filter', 'type' => 'oil_change', 'interval_km' => 15000, 'last_performed_mileage' => 134000, 'last_performed_at' => '2025-01-01']);
    MaintenanceTasks::ensureForDue($oil, $car, $users[0]);
    $taskId = $oil->fresh()->open_task_id;
    expect($taskId)->not->toBeNull();

    $token = mcpConnect($users[0], $family->id, ['tasks' => 'write'])['access_token'];
    mcpTool($token, 'tasks_update_task', ['task_id' => $taskId, 'done' => true]);

    expect(VehicleMaintenanceHistory::withoutGlobalScopes()->where('schedule_id', $oil->id)->count())->toBe(1)
        ->and($oil->fresh()->open_task_id)->toBeNull();
});
