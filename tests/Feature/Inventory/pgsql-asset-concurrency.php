<?php

// Isolated PostgreSQL 16 asset concurrency checks. Throwaway database only.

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
use Modules\Inventory\InventoryStock;
use Modules\Inventory\InventoryTracking;
use Modules\Inventory\InventoryWarehouse;
use Modules\Inventory\InventoryWarehouseCatalog;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$case = $argv[2] ?? '';
$stateFile = sys_get_temp_dir().'/fw010-p3-concurrency.json';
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

function assetProduct(): InventoryProduct
{
    $item = InventoryItem::create(['name' => 'Laptop', 'quantity' => null, 'unit' => 'pieces', 'location' => 'office']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $product->update(['tracking_mode' => 'asset', 'auto_replenish' => false]);

    return $product->fresh();
}

if ($role !== 'parent') {
    $state = json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR);
    CurrentFamily::set($state['family_id']);
    reconnect();
    $userId = (int) $state['user_id'];
    $product = InventoryProduct::query()->findOrFail($state['product_id']);
    try {
        match ($case) {
            'concurrent-register' => InventoryAssets::register($product, [
                'location_id' => $state['office_id'],
                'serial_number' => 'REG-'.$role,
                'idempotency_key' => 'reg-'.$role,
            ], $userId),
            'dup-serial' => InventoryAssets::register($product, [
                'location_id' => $state['office_id'],
                'serial_number' => 'SAME-SERIAL',
                'idempotency_key' => 'ser-'.$role,
            ], $userId),
            'dup-tag' => InventoryAssets::register($product, [
                'location_id' => $state['office_id'],
                'asset_tag' => 'TAG-SAME',
                'idempotency_key' => 'tag-'.$role,
            ], $userId),
            'dup-register' => InventoryAssets::register($product, [
                'location_id' => $state['office_id'],
                'serial_number' => 'IDEM-1',
                'idempotency_key' => 'same-register',
            ], $userId),
            'same-asset-transfer' => InventoryAssets::transfer($product, [
                'asset_ids' => [$state['asset_id']],
                'to_location_id' => $role === 'a' ? $state['garage_id'] : $state['office_id'],
                'idempotency_key' => 'mv-'.$role,
            ], $userId),
            'opposite-transfer' => InventoryAssets::transfer($product, [
                'asset_ids' => [$role === 'a' ? $state['asset_id'] : $state['asset_b_id']],
                'to_location_id' => $role === 'a' ? $state['garage_id'] : $state['office_id'],
                'idempotency_key' => 'opp-'.$role,
            ], $userId),
            'transfer-vs-close' => $role === 'a'
                ? InventoryAssets::transfer($product, [
                    'asset_ids' => [$state['asset_id']],
                    'to_location_id' => $state['garage_id'],
                    'idempotency_key' => 'tvc-t',
                ], $userId)
                : InventoryAssets::close(InventoryAsset::query()->findOrFail($state['asset_id']), [
                    'status' => 'disposed',
                    'reason' => 'race dispose',
                    'idempotency_key' => 'tvc-c',
                ], $userId),
            'transfer-vs-reverse' => $role === 'a'
                ? InventoryAssets::transfer($product, [
                    'asset_ids' => [$state['asset_id']],
                    'to_location_id' => $state['garage_id'],
                    'idempotency_key' => 'tvr-t',
                ], $userId)
                : InventoryStock::operate($product, 'reverse', [
                    'movement_id' => $state['movement_id'],
                    'idempotency_key' => 'tvr-r',
                ], $userId),
            'register-vs-product-archive' => $role === 'a'
                ? InventoryAssets::register($product, [
                    'location_id' => $state['office_id'],
                    'idempotency_key' => 'rpa',
                ], $userId)
                : (function () use ($state) {
                    DB::transaction(function () use ($state) {
                        InventoryProduct::query()->where('id', $state['product_id'])->lockForUpdate()->first();
                        InventoryAssets::assertNoPossessed(InventoryProduct::query()->findOrFail($state['product_id']));
                        InventoryProduct::query()->where('id', $state['product_id'])->update(['archived_at' => now()]);
                    });
                })(),
            'register-vs-location-archive' => $role === 'a'
                ? InventoryAssets::register($product, [
                    'location_id' => $state['office_id'],
                    'idempotency_key' => 'rla',
                ], $userId)
                : (function () use ($state) {
                    DB::transaction(function () use ($state) {
                        $warehouseId = (int) InventoryLocation::query()->where('id', $state['office_id'])->value('warehouse_id');
                        DB::table('inventory_warehouses')->where('id', $warehouseId)->lockForUpdate()->first();
                        $loc = InventoryLocation::query()->where('id', $state['office_id'])->lockForUpdate()->firstOrFail();
                        InventoryLocationTree::assertCanArchive($loc);
                        $loc->update(['archived_at' => now()]);
                    });
                })(),
            'register-vs-warehouse-archive' => $role === 'a'
                ? InventoryAssets::register($product, [
                    'location_id' => $state['rack_id'],
                    'idempotency_key' => 'rwa',
                ], $userId)
                : (function () use ($state) {
                    InventoryWarehouseCatalog::lockFamilyWarehouses((int) $state['family_id']);
                    $w = InventoryWarehouse::query()->findOrFail($state['cabin_id']);
                    InventoryWarehouseCatalog::assertCanArchive($w);
                    $w->update(['archived_at' => now(), 'is_default' => false]);
                })(),
            'transfer-vs-location-archive' => $role === 'a'
                ? InventoryAssets::transfer($product, [
                    'asset_ids' => [$state['asset_id']],
                    'to_location_id' => $state['garage_id'],
                    'idempotency_key' => 'tla',
                ], $userId)
                : (function () use ($state) {
                    DB::transaction(function () use ($state) {
                        $warehouseId = (int) InventoryLocation::query()->where('id', $state['garage_id'])->value('warehouse_id');
                        DB::table('inventory_warehouses')->where('id', $warehouseId)->lockForUpdate()->first();
                        $loc = InventoryLocation::query()->where('id', $state['garage_id'])->lockForUpdate()->firstOrFail();
                        InventoryLocationTree::assertCanArchive($loc);
                        $loc->update(['archived_at' => now()]);
                    });
                })(),
            'transfer-vs-warehouse-archive' => $role === 'a'
                ? InventoryAssets::transfer($product, [
                    'asset_ids' => [$state['asset_id']],
                    'to_location_id' => $state['rack_id'],
                    'idempotency_key' => 'twa',
                ], $userId)
                : (function () use ($state) {
                    InventoryWarehouseCatalog::lockFamilyWarehouses((int) $state['family_id']);
                    $w = InventoryWarehouse::query()->findOrFail($state['cabin_id']);
                    InventoryWarehouseCatalog::assertCanArchive($w);
                    $w->update(['archived_at' => now(), 'is_default' => false]);
                })(),
            'generic-vs-register' => $role === 'a'
                ? InventoryStock::operate($product, 'receipt', [
                    'quantity' => '1',
                    'location_id' => $state['office_id'],
                    'idempotency_key' => 'generic',
                ], $userId)
                : InventoryAssets::register($product, [
                    'location_id' => $state['office_id'],
                    'idempotency_key' => 'asset-reg',
                ], $userId),
            'mode-vs-register' => $role === 'a'
                ? (function () use ($state) {
                    DB::transaction(function () use ($state) {
                        $product = InventoryProduct::query()->where('id', $state['product_id'])->lockForUpdate()->firstOrFail();
                        InventoryTracking::assertCanConvert($product, 'consumable');
                        $product->update(['tracking_mode' => 'consumable']);
                    });
                })()
                : InventoryAssets::register($product, [
                    'location_id' => $state['office_id'],
                    'idempotency_key' => 'mode-reg',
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
    'concurrent-register',
    'dup-serial',
    'dup-tag',
    'dup-register',
    'same-asset-transfer',
    'opposite-transfer',
    'transfer-vs-close',
    'transfer-vs-reverse',
    'register-vs-product-archive',
    'register-vs-location-archive',
    'register-vs-warehouse-archive',
    'transfer-vs-location-archive',
    'transfer-vs-warehouse-archive',
    'generic-vs-register',
    'mode-vs-register',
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
    $assetId = null;
    $assetB = null;
    $movementId = null;
    if (in_array($case, ['same-asset-transfer', 'transfer-vs-close', 'transfer-vs-reverse', 'transfer-vs-location-archive', 'transfer-vs-warehouse-archive', 'opposite-transfer'], true)) {
        InventoryAssets::register($product, [
            'location_id' => $office->id,
            'idempotency_key' => 'seed-a-'.$case,
        ], $user->id);
        $assetId = InventoryAsset::query()->orderBy('id')->value('id');
        $movementId = InventoryMovement::query()->where('product_id', $product->id)->orderByDesc('id')->value('id');
    }
    if ($case === 'opposite-transfer') {
        InventoryAssets::register($product->fresh(), [
            'location_id' => $garage->id,
            'idempotency_key' => 'seed-b-'.$case,
        ], $user->id);
        $assetB = InventoryAsset::query()->orderByDesc('id')->value('id');
    }
    if ($case === 'transfer-vs-reverse') {
        InventoryAssets::transfer($product->fresh(), [
            'asset_ids' => [$assetId],
            'to_location_id' => $garage->id,
            'idempotency_key' => 'seed-transfer-'.$case,
        ], $user->id);
        $movementId = InventoryMovement::query()->where('idempotency_key', 'seed-transfer-'.$case)->value('id');
        InventoryAssets::transfer($product->fresh(), [
            'asset_ids' => [$assetId],
            'to_location_id' => $office->id,
            'idempotency_key' => 'seed-back-'.$case,
        ], $user->id);
    }
    file_put_contents($stateFile, json_encode([
        'family_id' => $family->id,
        'user_id' => $user->id,
        'product_id' => $product->id,
        'office_id' => $office->id,
        'garage_id' => $garage->id,
        'rack_id' => $rack->id,
        'cabin_id' => $cabin->id,
        'home_id' => $home->id,
        'asset_id' => $assetId,
        'asset_b_id' => $assetB,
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
    $ok = $recon['match'] && $inv['ok'] && $orphans === 0 && ! str_contains($out, 'deadlock') && ! str_contains($out, '40P01');
    if ($case === 'concurrent-register') {
        $ok = $ok && $ea === 0 && $eb === 0 && $count === 2;
    }
    if (in_array($case, ['dup-serial', 'dup-tag'], true)) {
        $ok = $ok && (($ea === 0) xor ($eb === 0)) && $count === 1;
    }
    if ($case === 'dup-register') {
        $ok = $ok && $count === 1 && InventoryMovement::query()->where('idempotency_key', 'same-register')->count() === 1;
    }
    if ($case === 'generic-vs-register') {
        $ok = $ok && $eb === 0 && $count === 1;
    }
    if ($case === 'mode-vs-register') {
        $mode = InventoryProduct::query()->find($product->id)->tracking_mode;
        $ok = $ok && (($mode === 'asset' && $count === 1) || ($mode === 'consumable' && $count === 0));
    }
    check($ok, $case, 'exits='.$ea.'/'.$eb.' count='.$count.' recon='.($recon['match'] ? '1' : '0').' inv='.($inv['ok'] ? '1' : '0').($out !== '' ? ' notes='.substr(preg_replace('/\s+/', ' ', $out), 0, 180) : ''));
}

echo $failed ? "RESULT fail\n" : "RESULT pass\n";
exit($failed ? 1 : 0);
