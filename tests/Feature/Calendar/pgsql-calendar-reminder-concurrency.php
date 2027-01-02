<?php

// Isolated PostgreSQL 16 Calendar reminder claim checks. Throwaway database only.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Modules\Calendar\CalendarEvent;
use Modules\Calendar\CalendarReminderDelivery;
use Modules\Calendar\CalendarReminderRecipientState;
use Modules\Calendar\CalendarReminders;
use Modules\Calendar\CalendarSharedReminders;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

function check(string $name, bool $ok): void
{
    echo ($ok ? 'PASS' : 'FAIL')." {$name}\n";
    if (! $ok) {
        exit(1);
    }
}

$role = $argv[1] ?? 'parent';
if ($role === 'child') {
    $frozen = CarbonImmutable::parse('2026-07-17 09:00:00', 'UTC');
    CarbonImmutable::setTestNow($frozen);
    Carbon::setTestNow($frozen);
    Artisan::call('calendar-reminders:tick');
    exit(0);
}

Artisan::call('migrate:fresh', ['--force' => true]);
Artisan::call('modules:migrate');
$users = User::factory()->count(2)->create();
$family = Family::factory()->create(['owner_id' => $users[0]->id, 'timezone' => 'UTC']);
foreach ($users as $i => $u) {
    $family->members()->attach($u, ['role' => $i === 0 ? 'admin' : 'member']);
}
CurrentFamily::set($family->id);
app(ModuleRegistry::class)->enable('calendar', $family->id);
app(ModuleRegistry::class)->enable('tasks', $family->id);
app(ModuleRegistry::class)->enable('contacts', $family->id);

$frozen = CarbonImmutable::parse('2026-07-17 09:00:00', 'UTC');
CarbonImmutable::setTestNow($frozen);
Carbon::setTestNow($frozen);
$event = CalendarEvent::createFor($users[0], CalendarEvent::validated([
    'title' => 'Concurrent',
    'start_date' => '2026-07-17',
    'end_date' => '2026-07-17',
    'start_time' => '09:00',
    'end_time' => '10:00',
]));
CalendarReminders::replace($event, $users[0], [0], false);

$php = PHP_BINARY;
$script = __FILE__;
$procs = [];
for ($i = 0; $i < 2; $i++) {
    $procs[] = proc_open([$php, $script, 'child'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $pipesList[] = $pipes;
}
foreach ($procs as $i => $proc) {
    stream_get_contents($pipesList[$i][1]);
    stream_get_contents($pipesList[$i][2]);
    proc_close($proc);
}

$sent = CalendarReminderDelivery::withoutGlobalScopes()->where('event_id', $event->id)->where('status', 'sent')->count();
$rows = CalendarReminderDelivery::withoutGlobalScopes()->where('event_id', $event->id)->count();
$notes = $users[0]->notifications()->count();
check('one delivery row', $rows === 1);
check('one sent delivery', $sent === 1);
check('one in-app notice', $notes === 1);

$shared = CalendarEvent::createFor($users[0], CalendarEvent::validated([
    'title' => 'Concurrent shared',
    'start_date' => '2026-07-17',
    'end_date' => '2026-07-17',
    'start_time' => '09:00',
    'end_time' => '10:00',
]));
CalendarSharedReminders::replace($shared, $users[0], [[
    'offset' => 0,
    'recipient_mode' => 'family',
    'channels' => ['in_app' => true, 'push' => false, 'email' => false],
]]);

$procs = [];
$pipesList = [];
for ($i = 0; $i < 2; $i++) {
    $procs[] = proc_open([$php, $script, 'child'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $pipesList[] = $pipes;
}
foreach ($procs as $i => $proc) {
    stream_get_contents($pipesList[$i][1]);
    stream_get_contents($pipesList[$i][2]);
    proc_close($proc);
}

$sharedSent = CalendarReminderDelivery::withoutGlobalScopes()->where('event_id', $shared->id)->where('status', 'sent')->count();
$sharedRows = CalendarReminderDelivery::withoutGlobalScopes()->where('event_id', $shared->id)->count();
$sharedInApp = CalendarReminderRecipientState::withoutGlobalScopes()
    ->whereIn('delivery_id', CalendarReminderDelivery::withoutGlobalScopes()->where('event_id', $shared->id)->pluck('id'))
    ->where('in_app_status', 'persisted')
    ->count();
check('one shared delivery per recipient', $sharedRows === 2 && $sharedSent === 2);
check('one shared in-app notice per recipient', $sharedInApp === 2);
echo "CONCURRENCY_PASS count=1\n";
