<?php

// Isolated shared Open Food Facts budget across independent PHP processes.
// Throwaway database only. Does not contact the public OFF API.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryOff;
use Modules\Inventory\InventorySetting;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$worker = $argv[1] ?? null;
if ($worker !== null) {
    Http::fake(['world.openfoodfacts.org/*' => Http::response(['status' => 'failure', 'result' => ['id' => 'product_not_found']], 200)]);
    CurrentFamily::set((int) $worker);
    InventorySetting::current((int) $worker)->update(['off_enabled' => true]);
    $ok = 0;
    $blocked = 0;
    for ($i = 0; $i < 8; $i++) {
        try {
            $result = InventoryOff::suggest('3017620422003', 'ean13', true);
            if (($result['kind'] ?? '') === 'unavailable') {
                $blocked++;
            } else {
                $ok++;
            }
        } catch (Throwable) {
            $blocked++;
        }
    }
    echo json_encode(['ok' => $ok, 'blocked' => $blocked, 'sent' => count(Http::recorded())], JSON_THROW_ON_ERROR), "\n";
    exit(0);
}

Artisan::call('migrate:fresh', ['--force' => true]);
Artisan::call('modules:migrate');

$user = User::factory()->create();
$family = Family::factory()->create(['owner_id' => $user->id]);
$family->members()->attach($user, ['role' => 'admin']);
CurrentFamily::set($family->id);
app(ModuleRegistry::class)->enable('inventory', $family->id);
InventoryLocation::ensureDefaults($family->id);
InventorySetting::current($family->id)->update(['off_enabled' => true]);
Cache::store(InventoryOff::sharedCacheStore())->flush();

$php = PHP_BINARY;
$script = __FILE__;
$cmd = escapeshellarg($php).' '.escapeshellarg($script).' '.escapeshellarg((string) $family->id);
$procs = [];
$pipes = [];
for ($i = 0; $i < 2; $i++) {
    $procs[$i] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
}
$ok = 0;
$sent = 0;
$blocked = 0;
foreach ($procs as $i => $proc) {
    $out = stream_get_contents($pipes[$i][1]);
    $err = stream_get_contents($pipes[$i][2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        fwrite(STDERR, "worker {$i} failed: {$err}\n{$out}\n");
        exit(1);
    }
    $row = json_decode(trim($out), true);
    $ok += (int) ($row['ok'] ?? 0);
    $blocked += (int) ($row['blocked'] ?? 0);
    $sent += (int) ($row['sent'] ?? 0);
}

$pass = $sent <= InventoryOff::RATE_PER_MINUTE && $ok <= InventoryOff::RATE_PER_MINUTE && ($ok + $blocked) === 16;
echo ($pass ? 'PASS' : 'FAIL')." shared OFF budget ok={$ok} blocked={$blocked} sent={$sent}\n";
exit($pass ? 0 : 1);
