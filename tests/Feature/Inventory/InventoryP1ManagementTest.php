<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryStock;

use function Pest\Laravel\actingAs;

function inventoryP1Family(): array
{
    $user = User::factory()->create(['locale' => 'en']);
    $family = Family::factory()->create(['owner_id' => $user->id, 'timezone' => 'Europe/Warsaw']);
    $family->members()->attach($user, ['role' => 'admin']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    InventoryLocation::ensureDefaults($family->id);

    return [$family, $user];
}

function inventoryP1Product(string $mode, string $name): InventoryProduct
{
    $row = InventoryItem::create(['name' => $name, 'quantity' => $mode === 'asset' ? null : 1, 'unit' => 'pieces', 'location' => 'office']);
    $product = InventoryProduct::query()->where('legacy_item_id', $row->id)->firstOrFail();
    $product->update(['tracking_mode' => $mode, 'auto_replenish' => false, 'stock_unit_id' => $product->stock_unit_id]);

    return $product->fresh('stockUnit');
}

it('exposes catalog product management fields and asset correction eligibility', function () {
    [, $user] = inventoryP1Family();
    $milk = inventoryP1Product('consumable', 'Whole milk');
    $phone = inventoryP1Product('asset', 'P1 correction phone');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($phone, ['location_id' => $office->id, 'idempotency_key' => 'p1-phone'], $user->id);
    $asset = InventoryAsset::query()->where('product_id', $phone->id)->firstOrFail();

    actingAs($user)->get('/m/inventory/products/'.$milk->public_id)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('inventory/product')
            ->where('product.legacyItemId', $milk->legacy_item_id)
            ->where('product.trackingMode', 'consumable'));

    actingAs($user)->get('/m/inventory/assets/'.$asset->public_id)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('inventory/asset')
            ->where('registrationCorrection.eligible', true)
            ->where('registrationCorrection.movementId', fn ($id) => is_int($id) && $id > 0));
});

it('corrects a mistaken registration by reversing the original receipt and keeps history', function () {
    [, $user] = inventoryP1Family();
    $product = inventoryP1Product('asset', 'P1 correction phone');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, ['location_id' => $office->id, 'idempotency_key' => 'p1-correct'], $user->id);
    $asset = InventoryAsset::query()->firstOrFail();
    $receipt = InventoryMovement::query()->where('product_id', $product->id)->where('type', 'receipt')->firstOrFail();

    actingAs($user)->post('/m/inventory/assets/'.$asset->public_id.'/correct-registration')
        ->assertRedirect('/m/inventory/assets/'.$asset->public_id)
        ->assertSessionHas('status', Translations::get('inventory.correct_registration_done'));

    $asset->refresh();
    expect($asset->status)->toBe('disposed')
        ->and($asset->archived_at)->not->toBeNull()
        ->and($asset->location_id)->toBeNull()
        ->and(InventoryAsset::query()->find($asset->id))->not->toBeNull()
        ->and(InventoryMovement::query()->where('reverses_id', $receipt->id)->exists())->toBeTrue()
        ->and(InventoryMovement::query()->where('id', $receipt->id)->exists())->toBeTrue()
        ->and(InventoryAssets::invariant($product->fresh())['ok'])->toBeTrue();

    actingAs($user)->post('/m/inventory/products/'.$product->public_id.'/archive')->assertRedirect();
    actingAs($user)->post('/m/inventory/products/'.$product->public_id.'/restore')->assertRedirect();
    actingAs($user)->delete('/m/inventory/items/'.$product->legacy_item_id.'?return_to=products')
        ->assertRedirect('/m/inventory/products')
        ->assertSessionHas('status', Translations::get('inventory.item_deleted'));

    expect(InventoryItem::onlyTrashed()->find($product->legacy_item_id))->not->toBeNull()
        ->and(InventoryAsset::query()->find($asset->id))->not->toBeNull()
        ->and(InventoryMovement::query()->where('product_id', $product->id)->count())->toBeGreaterThan(1);
});

it('blocks simple correction after a later transfer and does not bypass reverse safety', function () {
    [, $user] = inventoryP1Family();
    $product = inventoryP1Product('asset', 'P1 moved tablet');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    $garage = InventoryLocation::where('key', 'garage')->firstOrFail();
    InventoryAssets::register($product, ['location_id' => $office->id, 'idempotency_key' => 'p1-tablet'], $user->id);
    $asset = InventoryAsset::query()->firstOrFail();
    InventoryAssets::transfer($product->fresh(), [
        'asset_ids' => [$asset->id],
        'to_location_id' => $garage->id,
        'idempotency_key' => 'p1-tablet-move',
    ], $user->id);

    actingAs($user)->get('/m/inventory/assets/'.$asset->public_id)
        ->assertInertia(fn ($page) => $page->where('registrationCorrection.eligible', false)->where('registrationCorrection.reason', 'later'));

    actingAs($user)->from('/m/inventory/assets/'.$asset->public_id)
        ->post('/m/inventory/assets/'.$asset->public_id.'/correct-registration')
        ->assertRedirect('/m/inventory/assets/'.$asset->public_id)
        ->assertSessionHasErrors(['correction' => Translations::get('inventory.asset_reverse_unsafe')]);

    expect($asset->fresh()->status)->toBe('active')
        ->and((int) $asset->fresh()->location_id)->toBe((int) $garage->id)
        ->and(InventoryAssets::invariant($product->fresh())['ok'])->toBeTrue();

    actingAs($user)->delete('/m/inventory/items/'.$product->legacy_item_id)
        ->assertSessionHasErrors(['product' => Translations::get('inventory.product_has_assets')]);
});

it('lets a product with historical assets be archived, restored and deleted without erasing the asset', function () {
    [, $user] = inventoryP1Family();
    $product = inventoryP1Product('asset', 'P1 historical camera');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, ['location_id' => $office->id, 'idempotency_key' => 'p1-camera'], $user->id);
    $asset = InventoryAsset::query()->firstOrFail();
    $receipt = InventoryMovement::query()->where('product_id', $product->id)->where('type', 'receipt')->firstOrFail();
    InventoryStock::operate($product->fresh(), 'reverse', [
        'movement_id' => $receipt->id,
        'idempotency_key' => 'p1-camera-rev',
    ], $user->id);

    actingAs($user)->post('/m/inventory/products/'.$product->public_id.'/archive')
        ->assertRedirect()
        ->assertSessionHas('status', Translations::get('inventory.product_archive_done'));
    expect($product->fresh()->archived_at)->not->toBeNull();

    actingAs($user)->post('/m/inventory/products/'.$product->public_id.'/restore')
        ->assertRedirect()
        ->assertSessionHas('status', Translations::get('inventory.product_restored'));
    expect($product->fresh()->archived_at)->toBeNull();

    actingAs($user)->delete('/m/inventory/items/'.$product->legacy_item_id.'?return_to=products')
        ->assertRedirect('/m/inventory/products');

    expect(InventoryProduct::onlyTrashed()->find($product->id))->not->toBeNull()
        ->and(InventoryAsset::query()->find($asset->id))->not->toBeNull()
        ->and(InventoryAssets::invariant($product->fresh() ?? $product)['ok'])->toBeTrue();
});

it('keeps consumable archive, restore and delete on the existing product rules', function () {
    [, $user] = inventoryP1Family();
    $product = inventoryP1Product('consumable', 'Whole milk');

    actingAs($user)->post('/m/inventory/products/'.$product->public_id.'/archive')->assertRedirect();
    expect($product->fresh()->archived_at)->not->toBeNull();
    actingAs($user)->post('/m/inventory/products/'.$product->public_id.'/restore')->assertRedirect();
    expect($product->fresh()->archived_at)->toBeNull();

    actingAs($user)->delete('/m/inventory/items/'.$product->legacy_item_id)
        ->assertRedirect('/m/inventory/items');
    expect(InventoryItem::onlyTrashed()->find($product->legacy_item_id))->not->toBeNull();
});

it('keeps durable tracking and teen inventory isolation', function () {
    [$family, $user] = inventoryP1Family();
    $cord = inventoryP1Product('durable', 'Extension cord');
    actingAs($user)->get('/m/inventory/products/'.$cord->public_id)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('product.trackingMode', 'durable')->where('product.legacyItemId', $cord->legacy_item_id));

    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);
    actingAs($teen)->withSession(['active_family_id' => $family->id])
        ->post('/m/inventory/assets/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/correct-registration')
        ->assertNotFound();
});

it('refuses correction of a grouped registration instead of reversing one asset silently', function () {
    [, $user] = inventoryP1Family();
    $product = inventoryP1Product('asset', 'Pair of radios');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, ['location_id' => $office->id, 'count' => 2, 'idempotency_key' => 'p1-pair'], $user->id);
    $asset = InventoryAsset::query()->orderBy('id')->firstOrFail();

    expect(InventoryAssets::registrationCorrection($asset)['reason'])->toBe('group');
    expect(fn () => InventoryAssets::correctRegistration($asset, $user->id))->toThrow(ValidationException::class);
    expect(InventoryAsset::query()->where('product_id', $product->id)->whereNull('archived_at')->count())->toBe(2);
});
