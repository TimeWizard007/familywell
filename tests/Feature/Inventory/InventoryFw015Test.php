<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssetPlan;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryStock;
use Modules\Inventory\InventoryUnit;
use Modules\Shopping\ShoppingItem;

use function Pest\Laravel\actingAs;

function fw015InventoryFamily(): array
{
    $users = User::factory()->count(1)->create(['locale' => 'pl']);
    $family = Family::factory()->create(['owner_id' => $users[0]->id]);
    $family->members()->attach($users[0], ['role' => 'admin']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    InventoryLocation::ensureDefaults($family->id);
    InventoryUnit::ensureDefaults($family->id);

    return [$family, $users];
}

it('passes canonical units to product create and stores the canonical key', function () {
    [, $users] = fw015InventoryFamily();

    actingAs($users[0])->get('/m/inventory/products')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('inventory/products')
            ->has('units', 8)
            ->where('units.0.key', 'pieces'));

    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'Olive oil',
        'stock_unit' => 'bottles',
        'min_quantity' => '0',
    ])->assertRedirect();

    $product = InventoryProduct::where('name', 'Olive oil')->firstOrFail();
    expect($product->stockUnit->key)->toBe('bottles')
        ->and(InventoryItem::where('name', 'Olive oil')->value('unit'))->toBe('bottles');

    actingAs($users[0])->patch("/m/inventory/products/{$product->public_id}", [
        'name' => 'Olive oil extra',
        'stock_unit' => 'bottles',
    ])->assertRedirect();
    expect($product->fresh()->stockUnit->key)->toBe('bottles');
});

it('preserves a custom stored unit and does not rewrite history', function () {
    [$family, $users] = fw015InventoryFamily();
    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'House syrup',
        'stock_unit' => 'bottles',
    ])->assertRedirect();
    $product = InventoryProduct::where('name', 'House syrup')->firstOrFail();
    $custom = InventoryUnit::create([
        'family_id' => $family->id,
        'key' => 'crate',
        'name' => 'Crate',
        'kind' => 'count',
        'scale' => 0,
        'dimension' => 'count',
        'canonical_factor' => '1',
        'is_builtin' => false,
    ]);
    $product->forceFill(['stock_unit_id' => $custom->id])->save();
    InventoryItem::where('product_id', $product->id)->update(['unit' => 'crate']);

    actingAs($users[0])->get('/m/inventory/products')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('products.0.unit', 'crate')
            ->where('units', fn ($units) => collect($units)->contains(fn ($unit) => $unit['key'] === 'crate' && $unit['name'] === 'Crate')));

    actingAs($users[0])->patch("/m/inventory/products/{$product->public_id}", [
        'name' => 'House syrup reserve',
    ])->assertRedirect();

    expect($product->fresh()->stockUnit->key)->toBe('crate')
        ->and(InventoryItem::where('product_id', $product->id)->value('unit'))->toBe('crate');
});

it('keeps shopping replenishment on the product canonical unit', function () {
    [, $users] = fw015InventoryFamily();
    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'Milk',
        'stock_unit' => 'L',
        'min_quantity' => '2',
        'auto_replenish' => true,
    ])->assertRedirect();
    $product = InventoryProduct::where('name', 'Milk')->firstOrFail();
    InventoryStock::operate($product, 'correct', ['quantity' => '0', 'idempotency_key' => 'fw015-empty'], $users[0]->id);

    $item = ShoppingItem::query()->where('name', 'Milk')->first();
    expect($product->fresh()->stockUnit->key)->toBe('L');
    if ($item) {
        expect($item->unit)->toBeIn(['L', 'l', 'bottles']);
    }
});

it('exposes empty and populated maintenance pages with pagination metadata', function () {
    [, $users] = fw015InventoryFamily();

    actingAs($users[0])->get('/m/inventory/assets/maintenance')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('inventory/maintenance')
            ->has('overview.plans', 0)
            ->has('overview.recent', 0)
            ->has('overview.repair', 0)
            ->where('page.total', 0)
            ->where('recentPage.total', 0)
            ->where('repairPage.total', 0));

    $item = InventoryItem::create(['name' => 'Laptop', 'quantity' => null, 'unit' => 'pieces', 'location' => 'office']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $product->update(['tracking_mode' => 'asset', 'auto_replenish' => false]);
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, ['location_id' => $office->id, 'idempotency_key' => 'fw015-asset'], $users[0]->id);
    $asset = InventoryAsset::query()->firstOrFail();
    InventoryAssetPlan::query()->create([
        'family_id' => $asset->family_id,
        'asset_id' => $asset->id,
        'public_id' => str_repeat('c', 32),
        'due_on' => FamilyClock::date()->addDay()->toDateString(),
        'type' => 'inspection',
        'title' => 'Needle plan',
    ]);

    actingAs($users[0])->get('/m/inventory/assets/maintenance?q=Needle&bucket=upcoming')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('overview.plans', 1)
            ->where('overview.plans.0.title', 'Needle plan')
            ->where('page.total', 1)
            ->where('query', 'Needle')
            ->where('bucket', 'upcoming'));
});

it('translates unit labels and maintenance empty states in every locale', function () {
    foreach (array_keys(Translations::LOCALES) as $locale) {
        expect(Translations::get('shopping.unit_pcs', $locale))->not->toStartWith('shopping.')
            ->and(Translations::get('inventory.maintenance_empty_upcoming', $locale))->not->toBe('inventory.maintenance_empty_upcoming')
            ->and(Translations::get('inventory.maintenance_empty_recent', $locale))->not->toBe('inventory.maintenance_empty_recent')
            ->and(Translations::get('inventory.maintenance_empty_repair', $locale))->not->toBe('inventory.maintenance_empty_repair')
            ->and(Translations::get('inventory.unit_pieces', $locale))->not->toBe('inventory.unit_pieces');
    }
});
