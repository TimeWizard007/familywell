<?php

// Isolated PostgreSQL 16 P5 asset-receipt concurrency. Throwaway database only.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryLocationTree;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryPurchases;
use Modules\Inventory\InventoryReceipts;
use Modules\Inventory\InventoryShoppingOccurrence;
use Modules\Inventory\InventoryStock;
use Modules\Inventory\InventoryTracking;
use Modules\Inventory\InventoryWarehouse;
use Modules\Inventory\InventoryWarehouseCatalog;
use Modules\Shopping\Quantity;
use Modules\Shopping\ShoppingItem;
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
$stateFile = sys_get_temp_dir().'/fw010-p5-receipt.json';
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

function assetProduct(): InventoryProduct
{
    $item = InventoryItem::create(['name' => 'SSD', 'quantity' => null, 'unit' => 'pieces', 'location' => 'office']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $product->update(['tracking_mode' => 'asset', 'auto_replenish' => false]);

    return $product->fresh();
}

function buy(InventoryProduct $product, User $user, string $qty = '2'): InventoryShoppingOccurrence
{
    $list = ShoppingList::create(['name' => 'Shop', 'created_by' => $user->id]);
    $shop = ShoppingItem::create([
        'shopping_list_id' => $list->id,
        'name' => $product->name,
        'created_by' => $user->id,
        'inventory_product_id' => $product->id,
        'quantity_mode' => Quantity::STRUCTURED,
        'quantity_amount' => $qty,
        'quantity_unit' => 'pcs',
        'quantity' => $qty.' pcs',
        'bought' => true,
        'bought_at' => now(),
    ]);
    InventoryPurchases::recordPurchase($shop->fresh());

    return InventoryShoppingOccurrence::query()->where('shopping_item_id', $shop->id)->firstOrFail();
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
    $occurrence = InventoryShoppingOccurrence::query()->findOrFail($state['occurrence_id']);
    $product = InventoryProduct::query()->findOrFail($state['product_id']);
    try {
        match ($case) {
            'concurrent-receive' => InventoryReceipts::receive($occurrence, [
                'count' => 1,
                'location_id' => $role === 'a' ? $state['office_id'] : $state['garage_id'],
                'idempotency_key' => 'recv-'.$role,
            ], $userId),
            'dup-idempotency' => InventoryReceipts::receive($occurrence, [
                'count' => 1,
                'location_id' => $state['office_id'],
                'idempotency_key' => 'same-receipt',
            ], $userId),
            'dup-serial' => InventoryReceipts::receive($occurrence, [
                'assets' => [['serial_number' => 'SAME-SERIAL']],
                'location_id' => $state['office_id'],
                'idempotency_key' => 'ser-'.$role,
            ], $userId),
            'dup-tag' => InventoryReceipts::receive($occurrence, [
                'assets' => [['asset_tag' => 'TAG-SAME']],
                'location_id' => $state['office_id'],
                'idempotency_key' => 'tag-'.$role,
            ], $userId),
            'final-qty' => InventoryReceipts::receive($occurrence, [
                'count' => 1,
                'location_id' => $state['office_id'],
                'idempotency_key' => 'final-'.$role,
            ], $userId),
            'split-warehouses' => InventoryReceipts::receive($occurrence, [
                'count' => 1,
                'location_id' => $role === 'a' ? $state['office_id'] : $state['rack_id'],
                'idempotency_key' => 'wh-'.$role,
            ], $userId),
            'receive-vs-restore' => $role === 'a'
                ? InventoryReceipts::receive($occurrence, [
                    'count' => 1,
                    'location_id' => $state['office_id'],
                    'idempotency_key' => 'vs-restore',
                ], $userId)
                : InventoryPurchases::cancelOutstanding(ShoppingItem::query()->findOrFail($state['shopping_item_id'])),
            'receive-vs-repurchase' => $role === 'a'
                ? InventoryReceipts::receive($occurrence, [
                    'count' => 1,
                    'location_id' => $state['office_id'],
                    'idempotency_key' => 'vs-rebuy',
                ], $userId)
                : (function () use ($state) {
                    $item = ShoppingItem::query()->findOrFail($state['shopping_item_id']);
                    InventoryPurchases::cancelOutstanding($item);
                    $item->forceFill(['bought' => true, 'bought_at' => now()])->save();
                    InventoryPurchases::recordPurchase($item->fresh());
                })(),
            'receive-vs-location-archive' => $role === 'a'
                ? InventoryReceipts::receive($occurrence, [
                    'count' => 1,
                    'location_id' => $state['office_id'],
                    'idempotency_key' => 'vs-loc',
                ], $userId)
                : DB::transaction(function () use ($state) {
                    $warehouseId = (int) InventoryLocation::query()->where('id', $state['office_id'])->value('warehouse_id');
                    if ($warehouseId) {
                        DB::table('inventory_warehouses')->where('id', $warehouseId)->lockForUpdate()->first();
                    }
                    $locked = InventoryLocation::query()->where('id', $state['office_id'])->lockForUpdate()->firstOrFail();
                    InventoryLocationTree::assertCanArchive($locked);
                    $locked->update(['archived_at' => now()]);
                }),
            'receive-vs-warehouse-archive' => $role === 'a'
                ? InventoryReceipts::receive($occurrence, [
                    'count' => 1,
                    'location_id' => $state['rack_id'],
                    'idempotency_key' => 'vs-wh',
                ], $userId)
                : DB::transaction(function () use ($state) {
                    InventoryWarehouseCatalog::lockFamilyWarehouses((int) $state['family_id']);
                    $fresh = InventoryWarehouse::query()->where('id', $state['cabin_id'])->lockForUpdate()->firstOrFail();
                    InventoryWarehouseCatalog::assertCanArchive($fresh);
                    $fresh->update(['archived_at' => now(), 'is_default' => false]);
                }),
            'receive-vs-product-archive' => $role === 'a'
                ? InventoryReceipts::receive($occurrence, [
                    'count' => 1,
                    'location_id' => $state['office_id'],
                    'idempotency_key' => 'vs-prod',
                ], $userId)
                : DB::transaction(function () use ($state) {
                    $model = InventoryProduct::query()->where('id', $state['product_id'])->lockForUpdate()->firstOrFail();
                    InventoryAssets::assertNoPossessed($model);
                    $model->update(['archived_at' => now()]);
                }),
            'reverse-vs-transfer' => $role === 'a'
                ? InventoryStock::operate($product, 'reverse', [
                    'movement_id' => $state['movement_id'],
                    'idempotency_key' => 'rev-a',
                ], $userId)
                : InventoryAssets::transfer($product, [
                    'asset_ids' => [$state['asset_id']],
                    'to_location_id' => $state['garage_id'],
                    'idempotency_key' => 'mv-b',
                ], $userId),
            'dup-reverse' => InventoryStock::operate($product, 'reverse', [
                'movement_id' => $state['movement_id'],
                'idempotency_key' => 'dup-rev-'.$role,
            ], $userId),
            default => throw new RuntimeException('unknown case'),
        };
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage()."\n");
        exit(1);
    }
}

$cases = [
    'concurrent-receive',
    'dup-idempotency',
    'dup-serial',
    'dup-tag',
    'final-qty',
    'split-warehouses',
    'receive-vs-restore',
    'receive-vs-repurchase',
    'receive-vs-location-archive',
    'receive-vs-warehouse-archive',
    'receive-vs-product-archive',
    'reverse-vs-transfer',
    'dup-reverse',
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
    $product = assetProduct();
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    $garage = InventoryLocation::where('key', 'garage')->firstOrFail();
    $qty = $case === 'final-qty' ? '1' : '2';
    $occurrence = buy($product, $user, $qty);
    $assetId = null;
    $movementId = null;
    if (in_array($case, ['reverse-vs-transfer', 'dup-reverse'], true)) {
        $result = InventoryReceipts::receive($occurrence, [
            'count' => 1,
            'location_id' => $office->id,
            'idempotency_key' => 'seed-'.$case,
        ], $user->id);
        $assetId = InventoryAsset::query()->orderBy('id')->value('id');
        $movementId = $result['movementId'];
    }
    file_put_contents($stateFile, json_encode([
        'family_id' => $family->id,
        'user_id' => $user->id,
        'product_id' => $product->id,
        'occurrence_id' => $occurrence->id,
        'shopping_item_id' => $occurrence->shopping_item_id,
        'office_id' => $office->id,
        'garage_id' => $garage->id,
        'rack_id' => $rack->id,
        'home_id' => $home->id,
        'cabin_id' => $cabin->id,
        'asset_id' => $assetId,
        'movement_id' => $movementId,
    ]));
    [$ea, $eb, $out] = runPair($case);
    CurrentFamily::set($family->id);
    reconnect();
    $fresh = InventoryProduct::query()->findOrFail($product->id);
    $recon = InventoryStock::reconstruct($fresh);
    $inv = InventoryAssets::invariant($fresh);
    $orphans = InventoryAsset::query()->where('product_id', $product->id)->whereIn('status', InventoryTracking::POSSESSED)->whereNull('location_id')->count();
    $count = InventoryAsset::query()->where('product_id', $product->id)->count();
    $anon = InventoryStock::onHand($fresh);
    $ok = $recon['match'] && $inv['ok'] && $orphans === 0 && ! str_contains($out, 'deadlock') && ! str_contains($out, '40P01');
    if ($case === 'concurrent-receive') {
        $ok = $ok && $ea === 0 && $eb === 0 && $count === 2;
    }
    if ($case === 'dup-idempotency') {
        $ok = $ok && $count === 1 && InventoryMovement::query()->where('product_id', $product->id)->where('type', 'receipt')->count() === 1;
    }
    if (in_array($case, ['dup-serial', 'dup-tag', 'final-qty'], true)) {
        $ok = $ok && (($ea === 0) xor ($eb === 0)) && $count === 1;
    }
    if ($case === 'split-warehouses') {
        $ok = $ok && $ea === 0 && $eb === 0 && $count === 2;
    }
    if ($case === 'dup-reverse') {
        $ok = $ok && (($ea === 0) xor ($eb === 0));
    }
    $occ = InventoryShoppingOccurrence::query()->find($occurrence->id);
    $received = (int) ($occ?->received_stock_quantity ?? 0);
    if (! in_array($case, ['dup-reverse', 'reverse-vs-transfer', 'receive-vs-restore', 'receive-vs-repurchase'], true)) {
        $ok = $ok && $received === (int) InventoryAsset::query()->where('product_id', $product->id)->whereIn('status', InventoryTracking::POSSESSED)->count();
    }
    check($ok, $case, 'exits='.$ea.'/'.$eb.' count='.$count.' onHand='.$anon.' occ='.$occ?->status.' recon='.($recon['match'] ? '1' : '0').' inv='.($inv['ok'] ? '1' : '0').($out !== '' ? ' notes='.substr(preg_replace('/\s+/', ' ', $out), 0, 180) : ''));
}

echo $failed === 0 ? "ALL PASS\n" : "FAILED {$failed}\n";
exit($failed === 0 ? 0 : 1);
