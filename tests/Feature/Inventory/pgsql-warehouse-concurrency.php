<?php

// Isolated PostgreSQL 16 warehouse concurrency checks. Throwaway database only.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryLocationTree;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryReceipts;
use Modules\Inventory\InventoryShoppingOccurrence;
use Modules\Inventory\InventoryStock;
use Modules\Inventory\InventoryWarehouse;
use Modules\Inventory\InventoryWarehouseCatalog;
use Modules\Shopping\Quantity;
use Modules\Shopping\ShoppingList;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$case = $argv[2] ?? '';
$stateFile = sys_get_temp_dir().'/fw010-p2-concurrency.json';
$failed = 0;

function reconnect(): void
{
    DB::purge();
    DB::reconnect();
}

function bootFamily(): array
{
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('modules:migrate');
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    CurrentFamily::set($family->id);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    InventoryLocation::ensureDefaults($family->id);

    return [$family, $user];
}

function runPair(string $case): array
{
    $a = proc_open([PHP_BINARY, __FILE__, 'a', $case], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pa);
    $b = proc_open([PHP_BINARY, __FILE__, 'b', $case], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pb);
    $outA = stream_get_contents($pa[1]).stream_get_contents($pa[2]);
    $outB = stream_get_contents($pb[1]).stream_get_contents($pb[2]);
    fclose($pa[1]);
    fclose($pa[2]);
    fclose($pb[1]);
    fclose($pb[2]);

    return [proc_close($a), proc_close($b), trim($outA."\n".$outB)];
}

function check(bool $ok, string $label, string $detail = ''): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL').' '.$label.($detail !== '' ? ' '.$detail : '')."\n";
    if (! $ok) {
        $failed++;
    }
}

if ($role !== 'parent') {
    $state = json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR);
    CurrentFamily::set($state['family_id']);
    reconnect();
    $userId = (int) $state['user_id'];
    try {
        match ($case) {
            'create-warehouse' => InventoryWarehouse::query()->create([
                'name' => 'Race '.$role,
                'position' => 10,
                'is_default' => false,
            ]),
            'default-warehouse' => InventoryWarehouseCatalog::setDefault(InventoryWarehouse::query()->findOrFail($role === 'a' ? $state['home_id'] : $state['cabin_id'])),
            'create-location' => InventoryLocation::query()->create([
                'key' => 'race_'.$role,
                'name' => 'Race '.$role,
                'icon' => 'map-pin',
                'is_default' => false,
                'position' => 50,
                'warehouse_id' => $state['home_id'],
                'depth' => 1,
            ]),
            'archive-vs-receipt' => $role === 'a'
                ? (function () use ($state) {
                    InventoryWarehouseCatalog::lockFamilyWarehouses((int) $state['family_id']);
                    $w = InventoryWarehouse::query()->findOrFail($state['cabin_id']);
                    InventoryWarehouseCatalog::assertCanArchive($w);
                    $w->update(['archived_at' => now()]);
                })()
                : InventoryStock::operate(InventoryProduct::query()->findOrFail($state['product_id']), 'receipt', [
                    'quantity' => '1',
                    'location_id' => $state['rack_id'],
                    'idempotency_key' => 'avr-'.$role,
                ], $userId),
            'warehouse-archive-vs-transfer' => $role === 'a'
                ? (function () use ($state) {
                    InventoryWarehouseCatalog::lockFamilyWarehouses((int) $state['family_id']);
                    $w = InventoryWarehouse::query()->findOrFail($state['cabin_id']);
                    InventoryWarehouseCatalog::assertCanArchive($w);
                    $w->update(['archived_at' => now(), 'is_default' => false]);
                })()
                : InventoryStock::operate(InventoryProduct::query()->findOrFail($state['product_id']), 'transfer', [
                    'quantity' => '1',
                    'from_location_id' => $state['fridge_id'],
                    'to_location_id' => $state['rack_id'],
                    'batch_id' => $state['batch_id'],
                    'idempotency_key' => 'wavt-'.$role,
                ], $userId),
            'archive-vs-transfer' => $role === 'a'
                ? (function () use ($state) {
                    DB::transaction(function () use ($state) {
                        $warehouseId = (int) InventoryLocation::query()->where('id', $state['rack_id'])->value('warehouse_id');
                        DB::table('inventory_warehouses')->where('id', $warehouseId)->lockForUpdate()->first();
                        $loc = InventoryLocation::query()->where('id', $state['rack_id'])->lockForUpdate()->firstOrFail();
                        InventoryLocationTree::assertCanArchive($loc);
                        $loc->update(['archived_at' => now()]);
                    });
                })()
                : InventoryStock::operate(InventoryProduct::query()->findOrFail($state['product_id']), 'transfer', [
                    'quantity' => '1',
                    'from_location_id' => $state['fridge_id'],
                    'to_location_id' => $state['rack_id'],
                    'batch_id' => $state['batch_id'],
                    'idempotency_key' => 'avt-'.$role,
                ], $userId),
            'opposite-transfer' => InventoryStock::operate(InventoryProduct::query()->findOrFail($state['product_id']), 'transfer', [
                'quantity' => '1',
                'from_location_id' => $role === 'a' ? $state['fridge_id'] : $state['rack_id'],
                'to_location_id' => $role === 'a' ? $state['rack_id'] : $state['fridge_id'],
                'batch_id' => $state['batch_id'],
                'idempotency_key' => 'opp-'.$role,
            ], $userId),
            'final-transfer' => InventoryStock::operate(InventoryProduct::query()->findOrFail($state['product_id']), 'transfer', [
                'quantity' => '1',
                'from_location_id' => $state['fridge_id'],
                'to_location_id' => $state['rack_id'],
                'batch_id' => $state['batch_id'],
                'idempotency_key' => 'fin-'.$role,
            ], $userId),
            'dup-transfer' => InventoryStock::operate(InventoryProduct::query()->findOrFail($state['product_id']), 'transfer', [
                'quantity' => '1',
                'from_location_id' => $state['fridge_id'],
                'to_location_id' => $state['rack_id'],
                'batch_id' => $state['batch_id'],
                'idempotency_key' => 'dup-transfer',
            ], $userId),
            'transfer-vs-reverse' => $role === 'a'
                ? InventoryStock::operate(InventoryProduct::query()->findOrFail($state['product_id']), 'transfer', [
                    'quantity' => '1',
                    'from_location_id' => $state['fridge_id'],
                    'to_location_id' => $state['rack_id'],
                    'batch_id' => $state['batch_id'],
                    'idempotency_key' => 'tvr-t',
                ], $userId)
                : InventoryStock::operate(InventoryProduct::query()->findOrFail($state['product_id']), 'reverse', [
                    'movement_id' => $state['movement_id'],
                    'idempotency_key' => 'tvr-r',
                ], $userId),
            'shop-vs-location-archive' => $role === 'a'
                ? (function () use ($state) {
                    DB::transaction(function () use ($state) {
                        $warehouseId = (int) InventoryLocation::query()->where('id', $state['rack_id'])->value('warehouse_id');
                        DB::table('inventory_warehouses')->where('id', $warehouseId)->lockForUpdate()->first();
                        $loc = InventoryLocation::query()->where('id', $state['rack_id'])->lockForUpdate()->firstOrFail();
                        InventoryLocationTree::assertCanArchive($loc);
                        $loc->update(['archived_at' => now()]);
                    });
                })()
                : InventoryReceipts::receive(
                    InventoryShoppingOccurrence::query()->findOrFail($state['occurrence_id']),
                    ['quantity' => '2', 'location_id' => $state['rack_id'], 'idempotency_key' => 'shop-loc'],
                    $userId,
                ),
            'shop-vs-warehouse-archive' => $role === 'a'
                ? (function () use ($state) {
                    InventoryWarehouseCatalog::lockFamilyWarehouses((int) $state['family_id']);
                    $w = InventoryWarehouse::query()->findOrFail($state['cabin_id']);
                    InventoryWarehouseCatalog::assertCanArchive($w);
                    $w->update(['archived_at' => now(), 'is_default' => false]);
                })()
                : InventoryReceipts::receive(
                    InventoryShoppingOccurrence::query()->findOrFail($state['occurrence_id']),
                    ['quantity' => '2', 'location_id' => $state['rack_id'], 'idempotency_key' => 'shop-wh'],
                    $userId,
                ),
            default => throw new RuntimeException('unknown case'),
        };
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage()."\n");
        exit(1);
    }
}

$cases = [
    'create-warehouse',
    'default-warehouse',
    'create-location',
    'archive-vs-receipt',
    'warehouse-archive-vs-transfer',
    'archive-vs-transfer',
    'opposite-transfer',
    'final-transfer',
    'dup-transfer',
    'transfer-vs-reverse',
    'shop-vs-location-archive',
    'shop-vs-warehouse-archive',
];

foreach ($cases as $case) {
    [$family, $user] = bootFamily();
    $home = InventoryWarehouse::query()->where('is_default', true)->firstOrFail();
    $cabin = InventoryWarehouse::query()->create(['name' => 'Cabin', 'position' => 1, 'is_default' => false]);
    $rack = InventoryLocation::query()->create([
        'key' => 'rack',
        'name' => 'Rack',
        'icon' => 'map-pin',
        'is_default' => false,
        'position' => 40,
        'warehouse_id' => $cabin->id,
        'depth' => 1,
    ]);
    $item = InventoryItem::create(['name' => 'Milk', 'quantity' => 0, 'unit' => 'L', 'location' => 'fridge']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    InventoryStock::operate($product, 'receipt', [
        'quantity' => $case === 'final-transfer' ? '1' : '2',
        'location_id' => $fridge->id,
        'idempotency_key' => 'seed-'.$case,
    ], $user->id);
    if (in_array($case, ['opposite-transfer'], true)) {
        InventoryStock::operate($product->fresh(), 'receipt', [
            'quantity' => '2',
            'location_id' => $rack->id,
            'idempotency_key' => 'seed-rack-'.$case,
        ], $user->id);
    }
    $batchId = (int) DB::table('inventory_balances')->where('product_id', $product->id)->where('location_id', $fridge->id)->value('batch_id');
    $movementId = InventoryMovement::query()->where('product_id', $product->id)->orderByDesc('id')->value('id');
    if ($case === 'transfer-vs-reverse') {
        InventoryStock::operate($product->fresh(), 'transfer', [
            'quantity' => '1',
            'from_location_id' => $fridge->id,
            'to_location_id' => $rack->id,
            'batch_id' => $batchId,
            'idempotency_key' => 'seed-transfer-'.$case,
        ], $user->id);
        $movementId = InventoryMovement::query()->where('idempotency_key', 'seed-transfer-'.$case)->value('id');
    }
    $occurrenceId = null;
    if (str_starts_with($case, 'shop-vs-')) {
        $list = ShoppingList::create(['name' => 'Weekly', 'created_by' => $user->id]);
        $shop = $list->items()->create([
            'name' => 'Milk',
            'created_by' => $user->id,
            'inventory_product_id' => $product->id,
            'quantity_mode' => Quantity::STRUCTURED,
            'quantity_amount' => '2',
            'quantity_unit' => 'L',
            'quantity' => '2 L',
        ]);
        $item->forceFill(['shopping_item_id' => $shop->id, 'product_id' => $product->id])->save();
        DB::transaction(function () use ($shop) {
            $locked = $shop->newQuery()->whereKey($shop->id)->lockForUpdate()->firstOrFail();
            $locked->update(['bought' => true]);
        });
        $shop->settleBought(false, $user);
        $occurrenceId = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->value('id');
        $item->forceFill(['shopping_item_id' => null])->save();
    }
    file_put_contents($stateFile, json_encode([
        'family_id' => $family->id,
        'user_id' => $user->id,
        'product_id' => $product->id,
        'home_id' => $home->id,
        'cabin_id' => $cabin->id,
        'fridge_id' => $fridge->id,
        'rack_id' => $rack->id,
        'batch_id' => $batchId,
        'movement_id' => $movementId,
        'occurrence_id' => $occurrenceId,
    ]));
    [$ea, $eb, $out] = runPair($case);
    CurrentFamily::set($family->id);
    reconnect();
    $defaults = InventoryWarehouse::query()->where('is_default', true)->whereNull('archived_at')->count();
    $neg = DB::table('inventory_balances')->where('product_id', $product->id)->where('quantity', '<', 0)->exists();
    $orphans = DB::table('inventory_locations')->where('family_id', $family->id)->whereNull('warehouse_id')->count();
    $recon = InventoryStock::reconstruct($product->fresh());
    $sum = '0';
    foreach (DB::table('inventory_balances')->where('product_id', $product->id)->pluck('quantity') as $qty) {
        $sum = bcadd($sum, (string) $qty, 6);
    }
    $ok = $defaults === 1 && ! $neg && $orphans === 0 && $recon['match'] && ! str_contains($out, 'deadlock') && ! str_contains($out, '40P01');
    if ($case === 'create-warehouse') {
        $ok = $ok && $ea === 0 && $eb === 0 && InventoryWarehouse::query()->count() === 4;
    }
    if ($case === 'dup-transfer') {
        $ok = $ok && InventoryMovement::query()->where('idempotency_key', 'dup-transfer')->count() === 1;
    }
    if ($case === 'final-transfer') {
        $ok = $ok && (($ea === 0) xor ($eb === 0)) && bccomp($sum, '1', 6) === 0;
    }
    if ($case === 'transfer-vs-reverse') {
        $ok = $ok && bccomp($sum, '2', 6) === 0;
    }
    if (str_starts_with($case, 'shop-vs-') || str_contains($case, 'archive-vs-')) {
        $rackArchived = InventoryLocation::query()->where('id', $rack->id)->whereNotNull('archived_at')->exists();
        $cabinArchived = InventoryWarehouse::query()->where('id', $cabin->id)->whereNotNull('archived_at')->exists();
        $rackQty = (string) (DB::table('inventory_balances')->where('product_id', $product->id)->where('location_id', $rack->id)->sum('quantity') ?: '0');
        $ok = $ok && ! ($rackArchived && bccomp($rackQty, '0', 6) === 1) && ! ($cabinArchived && bccomp($rackQty, '0', 6) === 1);
    }
    check($ok, $case, 'exits='.$ea.'/'.$eb.' defaults='.$defaults.' sum='.$sum.($out !== '' ? ' notes='.substr(preg_replace('/\s+/', ' ', $out), 0, 160) : ''));
}

echo $failed ? "RESULT fail\n" : "RESULT pass\n";
exit($failed ? 1 : 0);
