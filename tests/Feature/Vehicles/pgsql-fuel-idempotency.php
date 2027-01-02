<?php

// Isolated PostgreSQL concurrent fill-key check. Throwaway database only.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Modules\Vehicles\FuelFillIdempotency;
use Modules\Vehicles\Vehicle;
use Modules\Vehicles\VehicleFuelEntry;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$stateFile = sys_get_temp_dir().'/fw015-p3a-fuel.json';

if ($role === 'parent') {
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('modules:migrate');
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id, 'timezone' => 'Europe/Bucharest']);
    $family->members()->attach($user, ['role' => 'admin']);
    CurrentFamily::set($family->id);
    app(ModuleRegistry::class)->enable('vehicles', $family->id);
    $vehicle = Vehicle::createFor($user, ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);
    file_put_contents($stateFile, json_encode([
        'user_id' => $user->id,
        'family_id' => $family->id,
        'vehicle_id' => $vehicle->id,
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
    $count = VehicleFuelEntry::query()->where('idempotency_key', 'concurrent-fill')->count();
    echo "count={$count}\n{$outA}\n{$outB}\n";
    exit($count === 1 ? 0 : 1);
}

$state = json_decode((string) file_get_contents($stateFile), true);
CurrentFamily::set((int) $state['family_id']);
$user = User::query()->findOrFail($state['user_id']);
$vehicle = Vehicle::query()->findOrFail($state['vehicle_id']);
$filledOn = FamilyClock::today();
FuelFillIdempotency::run('concurrent-fill', [
    'vehicle_id' => $vehicle->id,
    'filled_on' => $filledOn,
    'liters' => 20,
    'mileage' => 1100,
], $user, $vehicle, function () use ($vehicle, $user, $filledOn) {
    return $vehicle->logFuel([
        'filled_on' => $filledOn,
        'liters' => 20,
        'mileage' => 1100,
        'cost' => 80,
        'is_full_tank' => true,
    ], $user);
});
echo "child-ok\n";
