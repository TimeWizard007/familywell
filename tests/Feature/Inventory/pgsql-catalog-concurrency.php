<?php

// Isolated PostgreSQL 16 checks for catalog constraints and concurrent barcode registration.
// Run only against a throwaway database. Not part of the sqlite Pest suite.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\InventoryBarcodes;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryUnit;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

Artisan::call('migrate:fresh', ['--force' => true]);
Artisan::call('modules:migrate');

$user = User::factory()->create();
$family = Family::factory()->create(['owner_id' => $user->id]);
$family->members()->attach($user, ['role' => 'admin']);
CurrentFamily::set($family->id);
app(ModuleRegistry::class)->enable('inventory', $family->id);
InventoryUnit::ensureDefaults($family->id);

$product = InventoryProduct::create([
    'name' => 'Milk',
    'stock_unit_id' => InventoryUnit::forKey('pieces', $family->id)->id,
    'public_id' => 'aaaaaaaaaaaaaaaa',
]);
$other = InventoryProduct::create([
    'name' => 'Soap',
    'stock_unit_id' => InventoryUnit::forKey('pieces', $family->id)->id,
    'public_id' => 'bbbbbbbbbbbbbbbb',
]);

$failed = false;
try {
    DB::table('inventory_product_packages')->insert([
        'family_id' => $family->id,
        'product_id' => $product->id,
        'name' => 'Bad',
        'purchase_unit_id' => InventoryUnit::forKey('packs', $family->id)->id,
        'stock_quantity' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    echo "FAIL package check allowed zero\n";
    $failed = true;
} catch (Throwable $e) {
    echo "PASS package conversion must be positive\n";
}

$cfg = config('database.connections.pgsql');
$dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $cfg['host'], $cfg['port'], $cfg['database']);
$a = new PDO($dsn, $cfg['username'], $cfg['password']);
$b = new PDO($dsn, $cfg['username'], $cfg['password']);
$a->beginTransaction();
$b->exec("SET lock_timeout = '1500ms'");
$sql = 'INSERT INTO inventory_product_barcodes (family_id, product_id, code_raw, format, gtin14, created_at, updated_at) VALUES (?, ?, ?, ?, ?, NOW(), NOW())';
$a->prepare($sql)->execute([$family->id, $product->id, '036000291452', 'upca', '00036000291452']);
$blocked = false;
try {
    $b->prepare($sql)->execute([$family->id, $other->id, '0036000291452', 'ean13', '00036000291452']);
} catch (Throwable $e) {
    $blocked = true;
}
$a->commit();
$retryFailed = false;
try {
    $b->prepare($sql)->execute([$family->id, $other->id, '0036000291452', 'ean13', '00036000291452']);
} catch (Throwable $e) {
    $retryFailed = true;
}
$count = (int) DB::table('inventory_product_barcodes')->where('gtin14', '00036000291452')->count();
if ($blocked && $retryFailed && $count === 1) {
    echo "PASS concurrent duplicate barcode registration kept one family row\n";
} else {
    echo 'FAIL concurrent duplicate barcode registration count='.$count.' blocked='.($blocked ? '1' : '0').' retryFailed='.($retryFailed ? '1' : '0')."\n";
    $failed = true;
}

try {
    InventoryBarcodes::register($other, '036000291452', 'upca');
    echo "FAIL application allowed a second equivalent GTIN\n";
    $failed = true;
} catch (Throwable $e) {
    echo "PASS application rejects equivalent GTIN after the race\n";
}

exit($failed ? 1 : 0);
