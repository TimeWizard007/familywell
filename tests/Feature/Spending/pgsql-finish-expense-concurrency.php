<?php

// Isolated PostgreSQL finish-expense idempotency. Throwaway database only.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Modules\Shopping\ShoppingList;
use Modules\Spending\Spend;
use Modules\Spending\SpendCategory;
use Modules\Spending\SpendEvent;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$stateFile = sys_get_temp_dir().'/home6-finish-expense-concurrency.json';

if ($role === 'parent') {
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('modules:migrate');
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id, 'timezone' => 'Europe/Bucharest']);
    $family->members()->attach($user, ['role' => 'admin']);
    CurrentFamily::set($family->id);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    app(ModuleRegistry::class)->enable('spending', $family->id);
    SpendCategory::ensureDefaults();
    $list = ShoppingList::createFor($user, ['name' => 'Race list', 'store' => 'Costco']);
    $event = SpendEvent::others($user);
    file_put_contents($stateFile, json_encode([
        'user_id' => $user->id,
        'family_id' => $family->id,
        'event_id' => $event->id,
        'list_id' => $list->id,
        'today' => FamilyClock::today(),
        'currency' => $event->currency,
    ]));

    $procs = [];
    $pipes = [];
    for ($i = 0; $i < 2; $i++) {
        $procs[$i] = proc_open(PHP_BINARY.' '.__FILE__.' worker', [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    }
    $codes = [];
    for ($i = 0; $i < 2; $i++) {
        $codes[] = trim(stream_get_contents($pipes[$i][1]).' '.stream_get_contents($pipes[$i][2]));
        fclose($pipes[$i][1]);
        fclose($pipes[$i][2]);
        proc_close($procs[$i]);
    }
    CurrentFamily::set($family->id);
    $count = Spend::query()->count();
    echo $count === 1 ? "CONCURRENCY_PASS count=1\n" : 'CONCURRENCY_FAIL count='.$count.' codes='.implode(',', $codes)."\n";
    exit($count === 1 ? 0 : 1);
}

$state = json_decode((string) file_get_contents($stateFile), true);
$user = User::query()->findOrFail($state['user_id']);
CurrentFamily::set($state['family_id']);
auth()->login($user);

$request = Request::create('/m/spending/finish-expense', 'POST', [
    'idempotency_key' => 'finish:race:same',
    'event_id' => $state['event_id'],
    'amount' => 11.5,
    'currency' => $state['currency'],
    'category' => 'food',
    'store' => 'Costco',
    'spent_at' => $state['today'],
    'shopping_list_id' => $state['list_id'],
    'add_anyway' => true,
]);
$request->headers->set('Accept', 'application/json');
$request->setLaravelSession(app('session.store'));
$request->session()->put('active_family_id', $state['family_id']);
$request->setUserResolver(fn () => $user);
app()->instance('request', $request);
$response = app()->handle($request);
echo $response->getStatusCode();
