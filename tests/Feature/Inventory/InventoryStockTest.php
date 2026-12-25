<?php

use App\Broadcasting\InventoryChannel;
use App\Events\InventoryChanged;
use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryShoppingOccurrence;
use Modules\Inventory\InventoryStock;

use function Pest\Laravel\actingAs;

function stockFamily(int $members = 1): array
{
    $users = User::factory()->count($members)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id]);
    foreach ($users as $i => $u) {
        $family->members()->attach($u, ['role' => $i === 0 ? 'admin' : 'member']);
    }
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    InventoryLocation::ensureDefaults($family->id);

    return [$family, $users];
}

function stockProduct(array $item = []): InventoryProduct
{
    $row = InventoryItem::create(array_merge([
        'name' => 'Milk',
        'quantity' => 4,
        'unit' => 'bottles',
        'location' => 'fridge',
        'min_quantity' => 1,
        'auto_replenish' => true,
    ], $item));

    return InventoryProduct::where('legacy_item_id', $row->id)->firstOrFail();
}

it('cuts over counted, zero, unknown and fractional legacy stock', function () {
    stockFamily();
    $counted = InventoryItem::create(['name' => 'Rice', 'quantity' => 3, 'unit' => 'kg', 'location' => 'pantry']);
    $zero = InventoryItem::create(['name' => 'Soap', 'quantity' => 0, 'unit' => 'bottles', 'location' => 'kitchen']);
    $unknown = InventoryItem::create(['name' => 'Salt', 'quantity' => null, 'unit' => 'pieces', 'location' => 'pantry']);
    $frac = InventoryItem::create(['name' => 'Packs', 'quantity' => 1.5, 'unit' => 'packs', 'location' => 'garage']);
    $trashed = InventoryItem::create(['name' => 'Old', 'quantity' => 2, 'unit' => 'pieces']);
    $trashed->delete();

    $rice = InventoryProduct::where('legacy_item_id', $counted->id)->firstOrFail();
    expect(InventoryStock::onHand($rice))->toBe('3')
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $zero->id)->firstOrFail()))->toBe('0')
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $unknown->id)->firstOrFail()))->toBeNull()
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $frac->id)->firstOrFail()))->toBe('1.5')
        ->and(InventoryProduct::withTrashed()->where('legacy_item_id', $trashed->id)->firstOrFail()->trashed())->toBeTrue()
        ->and(InventoryStock::reconstruct($rice)['match'])->toBeTrue();
});

it('receives, consumes with FEFO, transfers, wastes and reverses', function () {
    [, $users] = stockFamily();
    $product = stockProduct(['quantity' => 0, 'expires_at' => null]);
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    $pantry = InventoryLocation::where('key', 'pantry')->firstOrFail();

    InventoryStock::operate($product, 'receipt', [
        'quantity' => '2',
        'location_id' => $fridge->id,
        'expires_on' => FamilyClock::today(),
        'idempotency_key' => 'r1',
    ], $users[0]->id);
    InventoryStock::operate($product->fresh(), 'receipt', [
        'quantity' => '3',
        'location_id' => $fridge->id,
        'expires_on' => FamilyClock::date()->addDays(10)->toDateString(),
        'idempotency_key' => 'r2',
    ], $users[0]->id);

    $preview = InventoryStock::fefoPreview($product->fresh(), '3', $fridge->id, false);
    expect($preview)->toHaveCount(2)
        ->and($preview[0]['quantity'])->toBe('2');

    InventoryStock::operate($product->fresh(), 'consume', [
        'quantity' => '3',
        'location_id' => $fridge->id,
        'idempotency_key' => 'c1',
        'allocation_hash' => InventoryStock::allocationHash($preview),
    ], $users[0]->id);
    expect(InventoryStock::onHand($product->fresh()))->toBe('2');

    $batchId = $preview[1]['batchId'];
    InventoryStock::operate($product->fresh(), 'transfer', [
        'quantity' => '1',
        'from_location_id' => $fridge->id,
        'to_location_id' => $pantry->id,
        'batch_id' => $batchId,
        'idempotency_key' => 't1',
    ], $users[0]->id);
    expect(InventoryStock::onHand($product->fresh()))->toBe('2');

    InventoryStock::operate($product->fresh(), 'waste', [
        'quantity' => '1',
        'location_id' => $pantry->id,
        'reason' => 'crushed',
        'idempotency_key' => 'w1',
    ], $users[0]->id);

    $consume = InventoryMovement::where('idempotency_key', 'c1')->firstOrFail();
    InventoryStock::operate($product->fresh(), 'reverse', [
        'movement_id' => $consume->id,
        'idempotency_key' => 'rev1',
    ], $users[0]->id);

    expect(InventoryStock::reconstruct($product->fresh())['match'])->toBeTrue();
});

it('replays the same idempotency key and rejects a different payload', function () {
    [, $users] = stockFamily();
    $product = stockProduct(['quantity' => 1]);
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    $first = InventoryStock::operate($product, 'receipt', [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'idempotency_key' => 'same',
    ], $users[0]->id);
    $again = InventoryStock::operate($product->fresh(), 'receipt', [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'idempotency_key' => 'same',
    ], $users[0]->id);
    expect($again['movementId'])->toBe($first['movementId'])
        ->and(InventoryStock::onHand($product->fresh()))->toBe('2');

    expect(fn () => InventoryStock::operate($product->fresh(), 'receipt', [
        'quantity' => '4',
        'location_id' => $fridge->id,
        'idempotency_key' => 'same',
    ], $users[0]->id))->toThrow(ValidationException::class);
});

it('keeps grandfathered fractional count stock consumable and rejects new fractional receipts', function () {
    [, $users] = stockFamily();
    $product = stockProduct(['name' => 'Packs', 'quantity' => 1.5, 'unit' => 'packs']);
    expect($product->legacy_fractional_count)->toBeTrue()
        ->and(InventoryStock::onHand($product))->toBe('1.5');

    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    InventoryStock::operate($product, 'consume', [
        'quantity' => '0.5',
        'location_id' => $fridge->id,
        'idempotency_key' => 'frac-c',
    ], $users[0]->id);
    expect(InventoryStock::onHand($product->fresh()))->toBe('1');

    expect(fn () => InventoryStock::operate($product->fresh(), 'receipt', [
        'quantity' => '0.5',
        'location_id' => $fridge->id,
        'idempotency_key' => 'frac-r',
    ], $users[0]->id))->toThrow(ValidationException::class);
});

it('routes legacy adjust and linked replenishment through the ledger', function () {
    [$family, $users] = stockFamily();
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    $item = InventoryItem::create(['name' => 'Eggs', 'quantity' => 1, 'unit' => 'pieces', 'location' => 'fridge', 'min_quantity' => 6, 'target_quantity' => 12]);
    actingAs($users[0])->post("/m/inventory/items/{$item->id}/adjust", ['quantity' => '2'])->assertRedirect();
    expect(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('2');

    actingAs($users[0])->post("/m/inventory/items/{$item->id}/shopping")->assertRedirect();
    $item->refresh();
    actingAs($users[0])->patch("/m/shopping/items/{$item->shopping_item_id}")->assertRedirect();
    expect(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('2')
        ->and(InventoryShoppingOccurrence::where('shopping_item_id', $item->shopping_item_id)->exists())->toBeTrue();
});

it('blocks teens, foreign families, opening reversal and archived receipts', function () {
    [$family, $users] = stockFamily();
    $product = stockProduct();
    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);
    actingAs($teen)->withSession(['active_family_id' => $family->id])->get('/m/inventory/movements')->assertNotFound();
    actingAs($teen)->post("/m/inventory/products/{$product->public_id}/receive", ['quantity' => '1'])->assertNotFound();

    $opening = InventoryMovement::where('product_id', $product->id)->where('type', 'opening')->firstOrFail();
    actingAs($users[0])->post("/m/inventory/movements/{$opening->id}/reverse")->assertSessionHasErrors('movement_id');

    actingAs($users[0])->post("/m/inventory/products/{$product->public_id}/archive")->assertRedirect();
    actingAs($users[0])->post("/m/inventory/products/{$product->public_id}/receive", [
        'quantity' => '1',
        'location_id' => InventoryLocation::where('key', 'fridge')->value('id'),
    ])->assertSessionHasErrors('product');

    $other = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $other->id]);
    $familyB->members()->attach($other, ['role' => 'admin']);
    expect((new InventoryChannel)->join($users[0], $family->id))->toBeTrue()
        ->and((new InventoryChannel)->join($teen, $family->id))->toBeFalse()
        ->and((new InventoryChannel)->join($other, $family->id))->toBeFalse();
});

it('translates new stock strings in every locale', function () {
    foreach (array_keys(Translations::LOCALES) as $locale) {
        foreach (['inventory.movements_title', 'inventory.receive_stock', 'inventory.expired_confirm', 'inventory.fefo_preview', 'inventory.reconcile_stock'] as $key) {
            expect(Translations::get($key, $locale))->not->toBe($key);
        }
    }
});

it('does not invent stock from shopping history and keeps unknown distinct from zero', function () {
    stockFamily();
    expect(InventoryItem::create(['name' => 'Unknown', 'quantity' => null, 'unit' => 'pieces'])->authoritativeQuantity())->toBeNull()
        ->and(InventoryItem::create(['name' => 'Empty', 'quantity' => 0, 'unit' => 'pieces'])->authoritativeQuantity())->toBe('0')
        ->and(DB::table('inventory_movements')->where('type', 'opening')->count())->toBeGreaterThan(0);
});

it('keeps zero openings without movement lines and does not replay historical logs', function () {
    stockFamily();
    $item = InventoryItem::create(['name' => 'Soap', 'quantity' => 0, 'unit' => 'bottles', 'location' => 'kitchen']);
    $item->logChange(null, 'added', null);
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    $opening = InventoryMovement::where('product_id', $product->id)->where('type', 'opening')->firstOrFail();

    expect($opening->lines()->count())->toBe(0)
        ->and(InventoryStock::onHand($product))->toBe('0')
        ->and(DB::table('inventory_log')->where('inventory_item_id', $item->id)->count())->toBeGreaterThan(0)
        ->and(InventoryMovement::where('product_id', $product->id)->count())->toBe(1);
});

it('excludes expired stock from ordinary FEFO and refuses reversal after a later consume', function () {
    [, $users] = stockFamily();
    $product = stockProduct(['quantity' => 0]);
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    InventoryStock::operate($product, 'receipt', [
        'quantity' => '2',
        'location_id' => $fridge->id,
        'expires_on' => FamilyClock::date()->subDay()->toDateString(),
        'idempotency_key' => 'exp-r',
    ], $users[0]->id);
    InventoryStock::operate($product->fresh(), 'receipt', [
        'quantity' => '2',
        'location_id' => $fridge->id,
        'expires_on' => FamilyClock::today(),
        'idempotency_key' => 'ok-r',
    ], $users[0]->id);

    expect(InventoryStock::usable($product->fresh()))->toBe('2')
        ->and(InventoryStock::expiredQuantity($product->fresh()))->toBe('2');

    $preview = InventoryStock::fefoPreview($product->fresh(), '2', $fridge->id, false);
    expect($preview)->toHaveCount(1)
        ->and($preview[0]['expired'])->toBeFalse();

    $expiredBatch = InventoryMovement::where('idempotency_key', 'exp-r')->firstOrFail()->lines()->value('batch_id');
    expect(fn () => InventoryStock::operate($product->fresh(), 'consume', [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'batches' => [['batch_id' => $expiredBatch, 'location_id' => $fridge->id, 'quantity' => '1']],
        'idempotency_key' => 'exp-c',
    ], $users[0]->id))->toThrow(ValidationException::class);

    InventoryStock::operate($product->fresh(), 'consume', [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'idempotency_key' => 'use-1',
    ], $users[0]->id);
    $receipt = InventoryMovement::where('idempotency_key', 'ok-r')->firstOrFail();
    expect(fn () => InventoryStock::operate($product->fresh(), 'reverse', [
        'movement_id' => $receipt->id,
        'idempotency_key' => 'rev-blocked',
    ], $users[0]->id))->toThrow(ValidationException::class);
});

it('keeps a precise quantity when the legacy projection cannot represent it', function () {
    [, $users] = stockFamily();
    $item = InventoryItem::create(['name' => 'Flour', 'quantity' => 1, 'unit' => 'kg', 'location' => 'pantry']);
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    $pantry = InventoryLocation::where('key', 'pantry')->firstOrFail();
    InventoryStock::operate($product, 'receipt', [
        'quantity' => '0.001',
        'location_id' => $pantry->id,
        'idempotency_key' => 'fine',
    ], $users[0]->id);

    $item->refresh();
    expect($item->authoritativeQuantity())->toBe('1.001')
        ->and($item->getRawOriginal('quantity'))->toBeNull()
        ->and($item->getRawOriginal('quantity_exact'))->toBe('1.001')
        ->and($item->payloadQuantity())->toBe('1.001');
});

it('preserves ledger rows after trash restore and force delete', function () {
    stockFamily();
    $item = InventoryItem::create(['name' => 'Rice', 'quantity' => 4, 'unit' => 'kg']);
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    $item->delete();
    expect(InventoryMovement::where('product_id', $product->id)->count())->toBe(1);
    $item->restore();
    expect(InventoryStock::onHand($product->fresh()))->toBe('4');
    $item->forceDelete();
    expect(InventoryProduct::withTrashed()->find($product->id))->not->toBeNull()
        ->and(InventoryMovement::where('product_id', $product->id)->count())->toBe(1)
        ->and(InventoryStock::reconstruct($product->fresh())['match'])->toBeTrue();
});

it('upgrades a populated legacy inventory from the live item quantities', function () {
    stockFamily();
    $item = InventoryItem::create(['name' => 'Rice', 'quantity' => 3, 'unit' => 'kg', 'location' => 'no-such-place']);
    $unknown = InventoryItem::create(['name' => 'Salt', 'quantity' => null, 'unit' => 'pieces']);
    $frac = InventoryItem::create(['name' => 'Packs', 'quantity' => 1.5, 'unit' => 'packs']);
    $trashed = InventoryItem::create(['name' => 'Old', 'quantity' => 2, 'unit' => 'pieces']);
    $trashed->delete();
    $logs = DB::table('inventory_log')->count();

    $integration = require base_path('modules/inventory/database/migrations/2026_12_20_250000_inventory_p5_integration.php');
    $care = require base_path('modules/inventory/database/migrations/2026_12_20_240000_inventory_asset_care.php');
    $sqliteChecks = require base_path('modules/inventory/database/migrations/2026_12_20_231000_inventory_sqlite_tracking_checks.php');
    $assets = require base_path('modules/inventory/database/migrations/2026_12_20_230000_inventory_tracking_and_assets.php');
    $warehouses = require base_path('modules/inventory/database/migrations/2026_12_20_220000_create_inventory_warehouses.php');
    $taxonomy = require base_path('modules/inventory/database/migrations/2026_12_20_210000_share_product_categories.php');
    $guards = require base_path('modules/inventory/database/migrations/2026_12_20_200000_inventory_p6_ledger_guards.php');
    $notify = require base_path('modules/inventory/database/migrations/2026_12_20_180000_inventory_p5_off_and_notifications.php');
    $receipts = require base_path('modules/inventory/database/migrations/2026_12_20_160000_create_inventory_receipts.php');
    $stock = require base_path('modules/inventory/database/migrations/2026_12_20_140000_create_inventory_stock_engine.php');
    $integration->down();
    $care->down();
    $sqliteChecks->down();
    $assets->down();
    if (DB::connection()->getDriverName() === 'pgsql') {
        // rollbackFamily restores invite.11 warehouse_id null; the current trigger must be off first.
        DB::statement('DROP TRIGGER IF EXISTS inventory_locations_warehouse_trg ON inventory_locations');
    }
    $warehouses->down();
    $taxonomy->down();
    $guards->down();
    $notify->down();
    $receipts->down();
    $stock->down();
    DB::table('inventory_items')->where('id', $item->id)->update(['quantity' => 7, 'location' => 'missing']);
    $stock->up();
    $receipts->up();
    $notify->up();
    $guards->up();
    $taxonomy->up();
    $warehouses->up();
    $assets->up();
    $sqliteChecks->up();
    $care->up();
    $integration->up();

    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    expect(InventoryStock::onHand($product))->toBe('7')
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $unknown->id)->firstOrFail()))->toBeNull()
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $frac->id)->firstOrFail()))->toBe('1.5')
        ->and(InventoryProduct::withTrashed()->where('legacy_item_id', $trashed->id)->firstOrFail()->trashed())->toBeTrue()
        ->and(DB::table('inventory_log')->count())->toBe($logs)
        ->and(InventoryStock::reconstruct($product)['match'])->toBeTrue();
});

it('broadcasts InventoryChanged after a committed stock write', function () {
    [, $users] = stockFamily();
    $product = stockProduct(['quantity' => 1]);
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    Event::fake([InventoryChanged::class]);
    InventoryStock::operate($product, 'receipt', [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'idempotency_key' => 'evt',
    ], $users[0]->id);
    Event::assertDispatched(InventoryChanged::class);
});

it('blocks a foreign family from stock routes and requires a waste reason', function () {
    [$family, $users] = stockFamily();
    $product = stockProduct();
    $other = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $other->id]);
    $familyB->members()->attach($other, ['role' => 'admin']);
    app(ModuleRegistry::class)->enable('inventory', $familyB->id);
    actingAs($other)->withSession(['active_family_id' => $familyB->id])
        ->post("/m/inventory/products/{$product->public_id}/receive", ['quantity' => '1'])
        ->assertNotFound();
    actingAs($users[0])->withSession(['active_family_id' => $family->id])
        ->post("/m/inventory/products/{$product->public_id}/waste", [
            'quantity' => '1',
            'location_id' => InventoryLocation::where('key', 'fridge')->value('id'),
        ])->assertSessionHasErrors('reason');
});
