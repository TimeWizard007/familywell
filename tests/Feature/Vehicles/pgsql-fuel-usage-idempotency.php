<?php

// Isolated PostgreSQL concurrent usage-key check. Throwaway database only.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Modules\Vehicles\FuelCard;
use Modules\Vehicles\FuelCardPeriods;
use Modules\Vehicles\FuelCardUsageEntry;
use Modules\Vehicles\FuelCardUsageIdempotency;
use Modules\Vehicles\FuelCardUsageService;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$stateFile = sys_get_temp_dir().'/fw016-p2-usage.json';

if ($role === 'parent') {
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('modules:migrate');
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id, 'timezone' => 'Europe/Bucharest']);
    $family->members()->attach($user, ['role' => 'admin']);
    CurrentFamily::set($family->id);
    app(ModuleRegistry::class)->enable('vehicles', $family->id);
    app(ModuleRegistry::class)->enable('spending', $family->id);
    $card = FuelCard::create([
        'name' => 'Concurrent',
        'icon' => 'fuel',
        'color' => '#2F6B44',
        'currency' => 'EUR',
        'volume_unit' => 'l',
        'funding_source' => 'personal',
        'billing_start_day' => 1,
        'money_limit_minor' => 10000,
        'created_by' => $user->id,
        'visibility' => 'family',
    ]);
    FuelCardPeriods::ensureCurrent($card);
    file_put_contents($stateFile, json_encode([
        'user_id' => $user->id,
        'family_id' => $family->id,
        'card_id' => $card->id,
    ]));
    $php = PHP_BINARY;
    $script = __FILE__;
    $a = proc_open([$php, $script, 'child'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesA);
    $b = proc_open([$php, $script, 'child'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipesB);
    $outA = stream_get_contents($pipesA[1]).stream_get_contents($pipesA[2]);
    $outB = stream_get_contents($pipesB[1]).stream_get_contents($pipesB[2]);
    proc_close($a);
    proc_close($b);
    CurrentFamily::set($family->id);
    $count = FuelCardUsageEntry::query()->where('idempotency_key', 'concurrent-usage')->count();
    echo "count={$count}\n{$outA}\n{$outB}\n";
    exit($count === 1 ? 0 : 1);
}

$state = json_decode((string) file_get_contents($stateFile), true);
CurrentFamily::set((int) $state['family_id']);
$user = User::query()->findOrFail($state['user_id']);
$card = FuelCard::query()->findOrFail($state['card_id']);
$usedOn = FamilyClock::today();
FuelCardUsageIdempotency::run('concurrent-usage', [
    'fuel_card_id' => $card->id,
    'used_on' => $usedOn,
    'cost' => '12',
], $user, $card, function () use ($card, $user, $usedOn) {
    return FuelCardUsageService::create($card, [
        'used_on' => $usedOn,
        'cost' => '12',
    ], $user);
});
echo "child-ok\n";
