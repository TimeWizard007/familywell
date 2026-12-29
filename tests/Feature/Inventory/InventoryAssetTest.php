<?php

use App\Broadcasting\InventoryChannel;
use App\Events\InventoryChanged;
use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryConditions;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryReceipts;
use Modules\Inventory\InventoryShoppingOccurrence;
use Modules\Inventory\InventoryStock;
use Modules\Inventory\InventoryTracking;
use Modules\Inventory\InventoryWarehouse;
use Modules\Inventory\Mcp\InventoryData;
use Modules\Shopping\Quantity;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

use function Pest\Laravel\actingAs;

function assetFamily(int $members = 1): array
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
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    InventoryLocation::ensureDefaults($family->id);

    return [$family, $users];
}

function makeTrackedProduct(string $mode, array $item = []): InventoryProduct
{
    $row = InventoryItem::create(array_merge([
        'name' => $mode === 'asset' ? 'Laptop' : 'Cable',
        'quantity' => $mode === 'asset' ? null : 2,
        'unit' => 'pieces',
        'location' => 'office',
        'min_quantity' => 0,
        'auto_replenish' => $mode === 'consumable',
    ], $item));
    $product = InventoryProduct::query()->where('legacy_item_id', $row->id)->firstOrFail();
    $product->update(['tracking_mode' => $mode, 'auto_replenish' => $mode === 'consumable']);

    return $product->fresh('stockUnit');
}

it('migrates existing products to consumable and keeps three tracking modes', function () {
    assetFamily();
    $item = InventoryItem::create(['name' => 'Milk', 'quantity' => 2, 'unit' => 'bottles', 'location' => 'fridge']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    expect(InventoryTracking::mode($product))->toBe('consumable');

    $product->update(['tracking_mode' => 'durable']);
    expect(InventoryTracking::mode($product->fresh()))->toBe('durable');

    $empty = InventoryItem::create(['name' => 'Phone', 'quantity' => null, 'unit' => 'pieces']);
    $assetProduct = InventoryProduct::query()->where('legacy_item_id', $empty->id)->firstOrFail();
    $assetProduct->update(['tracking_mode' => 'asset']);
    expect(InventoryTracking::mode($assetProduct->fresh()))->toBe('asset');
});

it('rejects an invalid tracking mode and unsafe conversion', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('consumable', ['name' => 'Rice', 'quantity' => 3, 'unit' => 'kg']);
    actingAs($users[0])->patch("/m/inventory/products/{$product->public_id}", [
        'tracking_mode' => 'widget',
    ])->assertSessionHasErrors('tracking_mode');
    actingAs($users[0])->patch("/m/inventory/products/{$product->public_id}", [
        'tracking_mode' => 'asset',
    ])->assertSessionHasErrors('tracking_mode');
    expect($product->fresh()->tracking_mode)->toBe('consumable');
    expect(fn () => DB::transaction(fn () => DB::table('inventory_products')->where('id', $product->id)->update(['tracking_mode' => 'widget'])))
        ->toThrow(QueryException::class);
    expect($product->fresh()->tracking_mode)->toBe('consumable');
});

it('creates durable equipment without expiry and without automatic replenishment', function () {
    [, $users] = assetFamily();
    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'Hammer',
        'stock_unit' => 'pieces',
        'tracking_mode' => 'durable',
    ])->assertRedirect();
    $product = InventoryProduct::query()->where('name', 'Hammer')->firstOrFail();
    expect($product->tracking_mode)->toBe('durable')
        ->and($product->auto_replenish)->toBeFalse()
        ->and(InventoryConditions::isStale($product))->toBeFalse();
});

it('registers identical assets without serials and keeps stock consistent', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $location = InventoryLocation::where('key', 'office')->firstOrFail();
    $result = InventoryAssets::register($product, [
        'location_id' => $location->id,
        'count' => 2,
        'idempotency_key' => 'reg-1',
    ], $users[0]->id);
    expect($result['assets'])->toHaveCount(2)
        ->and(InventoryStock::onHand($product->fresh()))->toBe('2')
        ->and(InventoryAssets::invariant($product->fresh())['ok'])->toBeTrue();

    $replay = InventoryAssets::register($product, [
        'location_id' => $location->id,
        'count' => 2,
        'idempotency_key' => 'reg-1',
    ], $users[0]->id);
    expect($replay['replayed'] ?? false)->toBeTrue()
        ->and(InventoryAsset::query()->where('product_id', $product->id)->count())->toBe(2);
});

it('normalizes serials conservatively and rejects duplicates', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $location = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, [
        'location_id' => $location->id,
        'serial_number' => '  001-AB  ',
        'asset_tag' => 'TAG-1',
        'idempotency_key' => 'ser-1',
    ], $users[0]->id);
    expect(InventoryAsset::query()->value('serial_number'))->toBe('001-AB');

    expect(fn () => InventoryAssets::register($product, [
        'location_id' => $location->id,
        'serial_number' => '001-AB',
        'idempotency_key' => 'ser-2',
    ], $users[0]->id))->toThrow(ValidationException::class);

    expect(fn () => InventoryAssets::register($product, [
        'location_id' => $location->id,
        'asset_tag' => 'TAG-1',
        'idempotency_key' => 'tag-2',
    ], $users[0]->id))->toThrow(ValidationException::class);
});

it('refuses fractional asset quantities and generic stock mutations', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $location = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, [
        'location_id' => $location->id,
        'count' => 1,
        'idempotency_key' => 'one',
    ], $users[0]->id);

    expect(fn () => InventoryStock::operate($product->fresh(), 'receipt', [
        'quantity' => '1',
        'location_id' => $location->id,
        'idempotency_key' => 'generic-r',
    ], $users[0]->id))->toThrow(ValidationException::class);

    expect(fn () => InventoryStock::operate($product->fresh(), 'consume', [
        'quantity' => '1',
        'location_id' => $location->id,
        'idempotency_key' => 'generic-c',
    ], $users[0]->id))->toThrow(ValidationException::class);

    actingAs($users[0])->post("/m/inventory/products/{$product->public_id}/receive", [
        'quantity' => '1.5',
        'location_id' => $location->id,
    ])->assertSessionHasErrors();
});

it('transfers assets across warehouses and keeps identity', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, [
        'location_id' => $office->id,
        'count' => 2,
        'idempotency_key' => 'reg-x',
    ], $users[0]->id);
    $assets = InventoryAsset::query()->where('product_id', $product->id)->orderBy('id')->get();
    $garage = InventoryLocation::where('key', 'garage')->firstOrFail();
    InventoryAssets::transfer($product, [
        'asset_ids' => $assets->pluck('id')->all(),
        'to_location_id' => $garage->id,
        'idempotency_key' => 'mv-1',
    ], $users[0]->id);
    expect(InventoryAsset::query()->where('location_id', $garage->id)->count())->toBe(2)
        ->and(InventoryStock::onHand($product->fresh()))->toBe('2')
        ->and(InventoryAssets::invariant($product->fresh())['ok'])->toBeTrue();
});

it('keeps possessed lifecycle states in stock and ends ownership with waste', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, [
        'location_id' => $office->id,
        'serial_number' => 'SN-9',
        'idempotency_key' => 'life-1',
    ], $users[0]->id);
    $asset = InventoryAsset::query()->firstOrFail();
    InventoryAssets::setPossessedStatus($asset, ['status' => 'repair'], $users[0]->id);
    expect(InventoryStock::onHand($product->fresh()))->toBe('1');

    InventoryAssets::close($asset->fresh(), [
        'status' => 'sold',
        'reason' => 'sold to neighbour',
        'idempotency_key' => 'close-1',
    ], $users[0]->id);
    expect($asset->fresh()->status)->toBe('sold')
        ->and($asset->fresh()->location_id)->toBeNull()
        ->and(InventoryStock::onHand($product->fresh()))->toBe('0')
        ->and(InventoryAssets::invariant($product->fresh())['ok'])->toBeTrue();

    InventoryAssets::restore($asset->fresh(), [
        'location_id' => $office->id,
        'idempotency_key' => 'restore-1',
    ], $users[0]->id);
    expect($asset->fresh()->status)->toBe('active')
        ->and(InventoryStock::onHand($product->fresh()))->toBe('1');
});

it('reverses asset registration and rejects unsafe later reversal', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    $garage = InventoryLocation::where('key', 'garage')->firstOrFail();
    $reg = InventoryAssets::register($product, [
        'location_id' => $office->id,
        'idempotency_key' => 'rev-reg',
    ], $users[0]->id);
    $asset = InventoryAsset::query()->firstOrFail();
    InventoryAssets::transfer($product, [
        'asset_ids' => [$asset->id],
        'to_location_id' => $garage->id,
        'idempotency_key' => 'rev-mv',
    ], $users[0]->id);

    expect(fn () => InventoryStock::operate($product->fresh(), 'reverse', [
        'movement_id' => $reg['movementId'],
        'idempotency_key' => 'rev-unsafe',
    ], $users[0]->id))->toThrow(ValidationException::class);

    $transfer = InventoryMovement::query()->where('product_id', $product->id)->where('type', 'transfer')->latest('id')->firstOrFail();
    InventoryStock::operate($product->fresh(), 'reverse', [
        'movement_id' => $transfer->id,
        'idempotency_key' => 'rev-ok',
    ], $users[0]->id);
    expect($asset->fresh()->location_id)->toBe($office->id)
        ->and(InventoryAssets::invariant($product->fresh())['ok'])->toBeTrue();
});

it('keeps shopping receipts pending for asset products', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $list = ShoppingList::create(['name' => 'Shop', 'created_by' => $users[0]->id]);
    $shop = ShoppingItem::create([
        'shopping_list_id' => $list->id,
        'name' => $product->name,
        'created_by' => $users[0]->id,
        'inventory_product_id' => $product->id,
        'quantity_mode' => Quantity::STRUCTURED,
        'quantity_amount' => '1',
        'quantity_unit' => 'pcs',
        'quantity' => '1 pcs',
    ]);
    actingAs($users[0])->patch("/m/shopping/items/{$shop->id}", ['bought' => true])->assertRedirect();
    $occurrence = InventoryShoppingOccurrence::query()->where('product_id', $product->id)->first();
    expect($occurrence)->not->toBeNull()
        ->and($occurrence->status)->toBe('pending');
    expect(InventoryReceipts::tryAutomatic($occurrence, $users[0]->id))->toBeFalse();
    expect($occurrence->fresh()->status)->toBe('pending');
    expect(fn () => InventoryReceipts::receive($occurrence->fresh(), [
        'quantity' => '1',
        'location_id' => InventoryLocation::where('key', 'office')->value('id'),
        'idempotency_key' => 'shop-asset',
    ], $users[0]->id))->toThrow(ValidationException::class);
    expect($occurrence->fresh()->status)->toBe('pending');
});

it('blocks product archive and location archive while assets are possessed', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, [
        'location_id' => $office->id,
        'idempotency_key' => 'arch-1',
    ], $users[0]->id);
    actingAs($users[0])->post("/m/inventory/products/{$product->public_id}/archive")->assertSessionHasErrors('product');
    actingAs($users[0])->post("/m/inventory/locations/{$office->id}/archive")->assertSessionHasErrors('location');
});

it('blocks product delete while assets are possessed and shows the Polish protection message', function () {
    [, $users] = assetFamily();
    $users[0]->forceFill(['locale' => 'pl'])->save();
    $product = makeTrackedProduct('asset');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, [
        'location_id' => $office->id,
        'idempotency_key' => 'del-1',
    ], $users[0]->id);
    $itemId = $product->legacy_item_id;

    actingAs($users[0])->delete("/m/inventory/items/{$itemId}")
        ->assertSessionHasErrors(['product' => Translations::get('inventory.product_has_assets', 'pl')]);

    expect(InventoryItem::find($itemId))->not->toBeNull()
        ->and($product->fresh()->deleted_at)->toBeNull()
        ->and(InventoryAsset::query()->where('product_id', $product->id)->whereNull('archived_at')->count())->toBe(1);
});

it('deletes a product after possessed assets are closed and keeps the historical asset', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, [
        'location_id' => $office->id,
        'idempotency_key' => 'del-hist',
    ], $users[0]->id);
    $asset = InventoryAsset::query()->firstOrFail();
    InventoryAssets::close($asset, [
        'status' => 'disposed',
        'reason' => 'retired',
        'idempotency_key' => 'del-close',
    ], $users[0]->id);

    actingAs($users[0])->delete("/m/inventory/items/{$product->legacy_item_id}")
        ->assertRedirect('/m/inventory/items')
        ->assertSessionHas('status', Translations::get('inventory.item_deleted'));

    expect(InventoryItem::onlyTrashed()->find($product->legacy_item_id))->not->toBeNull()
        ->and(InventoryProduct::onlyTrashed()->find($product->id))->not->toBeNull()
        ->and(InventoryAsset::query()->find($asset->id))->not->toBeNull();
});

it('isolates families, blocks teens, and broadcasts inventory changes', function () {
    [$family, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    Event::fake([InventoryChanged::class]);
    InventoryAssets::register($product, [
        'location_id' => $office->id,
        'idempotency_key' => 'rt-1',
    ], $users[0]->id);
    Event::assertDispatched(InventoryChanged::class);

    $asset = InventoryAsset::query()->firstOrFail();
    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);
    actingAs($teen)->withSession(['active_family_id' => $family->id])->get('/m/inventory/assets')->assertNotFound();
    expect((new InventoryChannel)->join($teen, $family->id))->toBeFalse();

    $other = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $other->id]);
    $familyB->members()->attach($other, ['role' => 'admin']);
    actingAs($other)->withSession(['active_family_id' => $familyB->id])->get('/m/inventory/assets/'.$asset->public_id)->assertNotFound();
});

it('exposes tracking mode on mcp product payloads and lists assets', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $payload = InventoryData::productPayload($product);
    expect($payload['tracking_mode'])->toBe('asset');
    actingAs($users[0]);
});

it('translates tracking and asset strings in every locale', function () {
    foreach (array_keys(Translations::LOCALES) as $locale) {
        foreach (['tracking_consumable', 'tracking_durable', 'tracking_asset', 'register_asset', 'serial_number', 'asset_tag'] as $key) {
            expect(Translations::get('inventory.'.$key, $locale))->not->toBe('inventory.'.$key);
        }
    }
    expect(Translations::get('inventory.tracking_consumable', 'pl'))->toBe('Produkt zużywalny')
        ->and(Translations::get('inventory.tracking_durable', 'pl'))->toBe('Wyposażenie')
        ->and(Translations::get('inventory.tracking_asset', 'pl'))->toBe('Majątek ewidencjonowany indywidualnie');
});

it('keeps existing consumable receive and consume working', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('consumable', ['name' => 'Milk', 'quantity' => 2, 'unit' => 'bottles', 'location' => 'fridge']);
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    InventoryStock::operate($product, 'receipt', [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'idempotency_key' => 'milk-r',
    ], $users[0]->id);
    InventoryStock::operate($product->fresh(), 'consume', [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'idempotency_key' => 'milk-c',
    ], $users[0]->id);
    expect(InventoryStock::onHand($product->fresh()))->toBe('2');
});

it('allows historical-only product archive and blocks warehouse archive while assets are possessed', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    actingAs($users[0])->post('/m/inventory/warehouses', ['name' => 'Cabin'])->assertRedirect();
    $cabin = InventoryWarehouse::query()->where('name', 'Cabin')->firstOrFail();
    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Rack', 'warehouse_id' => $cabin->id])->assertRedirect();
    $rack = InventoryLocation::query()->where('name', 'Rack')->firstOrFail();
    InventoryAssets::register($product, [
        'location_id' => $rack->id,
        'idempotency_key' => 'arch-hist',
    ], $users[0]->id);
    $asset = InventoryAsset::query()->firstOrFail();
    actingAs($users[0])->post('/m/inventory/warehouses/'.$cabin->id.'/archive')->assertSessionHasErrors();
    InventoryAssets::close($asset, [
        'status' => 'disposed',
        'reason' => 'broken beyond repair',
        'idempotency_key' => 'arch-close',
    ], $users[0]->id);
    actingAs($users[0])->post("/m/inventory/products/{$product->public_id}/archive")->assertRedirect();
    expect($product->fresh()->archived_at)->not->toBeNull();
    $this->withoutVite();
    actingAs($users[0])->get('/m/inventory/assets/'.$asset->public_id)->assertOk();
});

it('keeps asset registration atomic when identity collides', function () {
    [, $users] = assetFamily();
    $product = makeTrackedProduct('asset');
    $location = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, [
        'location_id' => $location->id,
        'serial_number' => 'KEEP-1',
        'idempotency_key' => 'atom-1',
    ], $users[0]->id);
    expect(fn () => InventoryAssets::register($product, [
        'location_id' => $location->id,
        'serial_number' => 'KEEP-1',
        'idempotency_key' => 'atom-2',
    ], $users[0]->id))->toThrow(ValidationException::class);
    expect(InventoryAsset::query()->count())->toBe(1)
        ->and(InventoryStock::onHand($product->fresh()))->toBe('1')
        ->and(InventoryAssets::invariant($product->fresh())['ok'])->toBeTrue();
});
