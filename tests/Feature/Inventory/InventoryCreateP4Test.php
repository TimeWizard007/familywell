<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryStock;
use Modules\Inventory\InventoryUnit;
use Modules\Inventory\InventoryWarehouse;

use function Pest\Laravel\actingAs;

function inventoryCreateFamily(int $members = 1): array
{
    $users = User::factory()->count($members)->create(['locale' => 'pl']);
    $family = Family::factory()->create(['owner_id' => $users[0]->id]);
    foreach ($users as $i => $u) {
        $family->members()->attach($u, ['role' => $i === 0 ? 'admin' : 'member']);
    }
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    InventoryLocation::ensureDefaults($family->id);
    InventoryUnit::ensureDefaults($family->id);

    return [$family, $users];
}

it('passes catalog create fields and keeps omitted quantity unknown', function () {
    [, $users] = inventoryCreateFamily();

    actingAs($users[0])->get('/m/inventory/products')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('inventory/products')
            ->has('categories')
            ->has('warehouses')
            ->has('locations')
            ->where('units.0.key', 'pieces'));

    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'Olive oil',
        'stock_unit' => 'bottles',
    ])->assertRedirect();

    $product = InventoryProduct::where('name', 'Olive oil')->firstOrFail();
    $item = InventoryItem::where('name', 'Olive oil')->firstOrFail();
    expect($item->quantity)->toBeNull()
        ->and($product->stock_state)->toBe('uncounted')
        ->and(InventoryMovement::where('product_id', $product->id)->where('type', 'opening')->count())->toBe(0);
});

it('opens initial quantity through the existing opening ledger', function () {
    [, $users] = inventoryCreateFamily();
    $warehouse = InventoryWarehouse::query()->where('key', 'home')->first() ?? InventoryWarehouse::query()->firstOrFail();
    $location = InventoryLocation::query()->where('warehouse_id', $warehouse->id)->orderBy('id')->firstOrFail();

    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'Milk',
        'category' => 'dairy',
        'category_contract' => 'canonical',
        'quantity' => '2,5',
        'stock_unit' => 'L',
        'warehouse_id' => $warehouse->id,
        'default_location_id' => $location->id,
    ])->assertRedirect();

    $product = InventoryProduct::where('name', 'Milk')->firstOrFail();
    $opening = InventoryMovement::where('product_id', $product->id)->where('type', 'opening')->firstOrFail();
    expect($product->tracking_mode)->toBe('consumable')
        ->and($product->category)->toBe('dairy')
        ->and((int) $product->default_location_id)->toBe($location->id)
        ->and(InventoryStock::onHand($product))->toBe('2.5')
        ->and($opening->idempotency_key)->toBe('opening:'.$product->id)
        ->and($opening->lines()->count())->toBe(1)
        ->and((int) $opening->lines()->first()->location_id)->toBe($location->id);
});

it('creates durable equipment with opening stock and no replenishment', function () {
    [, $users] = inventoryCreateFamily();
    $location = InventoryLocation::query()->orderBy('id')->firstOrFail();

    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'Hammer',
        'quantity' => '1',
        'stock_unit' => 'pieces',
        'tracking_mode' => 'durable',
        'default_location_id' => $location->id,
        'warehouse_id' => $location->warehouse_id,
    ])->assertRedirect();

    $product = InventoryProduct::where('name', 'Hammer')->firstOrFail();
    expect($product->tracking_mode)->toBe('durable')
        ->and($product->auto_replenish)->toBeFalse()
        ->and(InventoryStock::onHand($product))->toBe('1')
        ->and(InventoryMovement::where('product_id', $product->id)->where('type', 'opening')->count())->toBe(1);
});

it('creates an asset product without opening stock and continues registration', function () {
    [, $users] = inventoryCreateFamily();
    $location = InventoryLocation::query()->orderBy('id')->firstOrFail();

    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'MacBook',
        'quantity' => '1',
        'stock_unit' => 'pieces',
        'tracking_mode' => 'asset',
        'default_location_id' => $location->id,
        'warehouse_id' => $location->warehouse_id,
        'category' => 'electronics',
        'category_contract' => 'canonical',
    ])->assertRedirect();

    $product = InventoryProduct::where('name', 'MacBook')->firstOrFail();
    expect($product->tracking_mode)->toBe('asset')
        ->and($product->stock_state)->toBe('uncounted')
        ->and(InventoryMovement::where('product_id', $product->id)->count())->toBe(0);

    actingAs($users[0])->get('/m/inventory/assets/register?product='.$product->public_id)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('inventory/asset-register'));
});

it('rejects a location from another warehouse and keeps family isolation', function () {
    [$family, $users] = inventoryCreateFamily(2);
    $home = InventoryWarehouse::query()->where('key', 'home')->first() ?? InventoryWarehouse::query()->firstOrFail();
    $otherWarehouse = InventoryWarehouse::query()->create([
        'family_id' => $family->id,
        'name' => 'Shed',
        'key' => 'shed',
        'position' => 9,
    ]);
    $foreignLocation = InventoryLocation::query()->create([
        'family_id' => $family->id,
        'warehouse_id' => $otherWarehouse->id,
        'key' => 'shed_bin',
        'name' => 'Bin',
        'icon' => 'map-pin',
        'is_default' => false,
        'position' => 1,
        'depth' => 1,
    ]);

    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'Cable ties',
        'quantity' => '1',
        'stock_unit' => 'pieces',
        'warehouse_id' => $home->id,
        'default_location_id' => $foreignLocation->id,
    ])->assertSessionHasErrors('default_location_id');

    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);
    actingAs($teen)->withSession(['active_family_id' => $family->id])
        ->post('/m/inventory/products', ['name' => 'Soap', 'stock_unit' => 'pieces', 'quantity' => '1'])
        ->assertNotFound();

    actingAs($users[1])->post('/m/inventory/products', [
        'name' => 'Screws',
        'quantity' => '10',
        'stock_unit' => 'pieces',
    ])->assertRedirect();
    expect(InventoryProduct::where('name', 'Screws')->exists())->toBeTrue();

    $userB = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $userB->id]);
    $familyB->members()->attach($userB, ['role' => 'admin']);
    CurrentFamily::set($familyB->id);
    app(ModuleRegistry::class)->enable('inventory', $familyB->id);
    InventoryLocation::ensureDefaults($familyB->id);
    $foreign = InventoryLocation::query()->firstOrFail();

    CurrentFamily::set($family->id);
    session(['active_family_id' => $family->id]);
    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'Secret milk',
        'quantity' => '1',
        'stock_unit' => 'L',
        'default_location_id' => $foreign->id,
    ])->assertNotFound();
});

it('preserves an existing product when a new catalog product is created', function () {
    [, $users] = inventoryCreateFamily();
    $existing = InventoryItem::create([
        'name' => 'Rice',
        'quantity' => 3,
        'unit' => 'kg',
        'category' => 'food',
        'location' => 'pantry',
        'min_quantity' => 0,
        'auto_replenish' => true,
    ]);
    $before = $existing->fresh()->authoritativeQuantity();

    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'Engine oil',
        'quantity' => '1',
        'stock_unit' => 'L',
        'category' => 'automotive',
        'category_contract' => 'canonical',
    ])->assertRedirect();

    expect($existing->fresh()->authoritativeQuantity())->toBe($before)
        ->and($existing->fresh()->unit)->toBe('kg')
        ->and(InventoryProduct::where('name', 'Engine oil')->firstOrFail()->stockUnit->key)->toBe('L');
});
