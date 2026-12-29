<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\CatalogBackfill;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryProductBarcode;
use Modules\Inventory\InventoryUnit;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

use function Pest\Laravel\actingAs;

function catalogFamily(int $members = 1): array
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

    return [$family, $users];
}

function catalogItem(array $attrs = []): InventoryItem
{
    return InventoryItem::create(array_merge([
        'name' => 'Thing',
        'quantity' => 5,
        'unit' => 'pieces',
        'category' => 'food',
        'location' => 'pantry',
        'min_quantity' => 0,
        'auto_replenish' => true,
    ], $attrs));
}

it('creates a catalog product, links a legacy item, and keeps quantity on the item', function () {
    [, $users] = catalogFamily();

    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'Olive oil',
        'brand' => 'House',
        'stock_unit' => 'bottles',
        'purchase_unit' => 'bottles',
        'purchase_to_stock' => '1',
        'min_quantity' => '1',
        'target_quantity' => '2',
    ])->assertRedirect();

    $product = InventoryProduct::where('name', 'Olive oil')->firstOrFail();
    $item = InventoryItem::where('name', 'Olive oil')->firstOrFail();
    expect($product->legacy_item_id)->toBe($item->id)
        ->and($item->product_id)->toBe($product->id)
        ->and($item->quantity)->toBeNull()
        ->and($product->brand)->toBe('House');

    actingAs($users[0])->get('/m/inventory/products/'.$product->public_id)->assertOk();
    actingAs($users[0])->patch('/m/inventory/products/'.$product->public_id, [
        'name' => 'Olive oil extra',
        'brand' => 'House',
        'stock_unit' => 'bottles',
        'min_quantity' => '1',
    ])->assertRedirect();
    expect($item->fresh()->name)->toBe('Olive oil extra')
        ->and($item->fresh()->quantity)->toBeNull();
});

it('archives and restores a product without dropping barcodes', function () {
    [, $users] = catalogFamily();
    actingAs($users[0])->post('/m/inventory/products', ['name' => 'Soap', 'stock_unit' => 'bottles'])->assertRedirect();
    $product = InventoryProduct::where('name', 'Soap')->firstOrFail();
    actingAs($users[0])->post("/m/inventory/products/{$product->public_id}/barcodes", [
        'barcode' => '036000291452',
        'format' => 'upca',
    ])->assertRedirect();

    actingAs($users[0])->post("/m/inventory/products/{$product->public_id}/archive")
        ->assertRedirect()
        ->assertSessionHas('status', Translations::get('inventory.product_archive_done'));
    expect($product->fresh()->archived_at)->not->toBeNull()
        ->and(InventoryProductBarcode::where('product_id', $product->id)->count())->toBe(1);

    actingAs($users[0])->post("/m/inventory/products/{$product->public_id}/restore")
        ->assertRedirect()
        ->assertSessionHas('status', Translations::get('inventory.product_restored'));
    expect($product->fresh()->archived_at)->toBeNull();
});

it('rejects equivalent GTINs in the same family and allows them in another family', function () {
    [$familyA, $usersA] = catalogFamily();
    actingAs($usersA[0])->post('/m/inventory/products', ['name' => 'A', 'stock_unit' => 'pieces'])->assertRedirect();
    $a = InventoryProduct::where('name', 'A')->firstOrFail();
    actingAs($usersA[0])->post("/m/inventory/products/{$a->public_id}/barcodes", ['barcode' => '036000291452', 'format' => 'upca'])->assertRedirect();
    actingAs($usersA[0])->post('/m/inventory/products', ['name' => 'B', 'stock_unit' => 'pieces'])->assertRedirect();
    $b = InventoryProduct::where('name', 'B')->firstOrFail();
    actingAs($usersA[0])->post("/m/inventory/products/{$b->public_id}/barcodes", ['barcode' => '0036000291452', 'format' => 'ean13'])->assertSessionHasErrors('barcode');

    $userB = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $userB->id]);
    $familyB->members()->attach($userB, ['role' => 'admin']);
    session(['active_family_id' => $familyB->id]);
    CurrentFamily::set($familyB->id);
    app(ModuleRegistry::class)->enable('inventory', $familyB->id);
    actingAs($userB)->post('/m/inventory/products', ['name' => 'Other', 'stock_unit' => 'pieces'])->assertRedirect();
    $other = InventoryProduct::where('name', 'Other')->firstOrFail();
    actingAs($userB)->post("/m/inventory/products/{$other->public_id}/barcodes", ['barcode' => '036000291452', 'format' => 'upca'])->assertRedirect();

    session(['active_family_id' => $familyA->id]);
    CurrentFamily::set($familyA->id);
    actingAs($usersA[0])->get('/m/inventory/products/'.$other->public_id)->assertNotFound();
});

it('resolves a package barcode to the same product', function () {
    [, $users] = catalogFamily();
    actingAs($users[0])->post('/m/inventory/products', ['name' => 'Cola', 'stock_unit' => 'pieces'])->assertRedirect();
    $product = InventoryProduct::where('name', 'Cola')->firstOrFail();
    actingAs($users[0])->post("/m/inventory/products/{$product->public_id}/packages", [
        'name' => 'Six pack',
        'purchase_unit' => 'packs',
        'stock_quantity' => '6',
    ])->assertRedirect();
    $package = $product->packages()->firstOrFail();
    actingAs($users[0])->post("/m/inventory/products/{$product->public_id}/barcodes", [
        'barcode' => '4006381333931',
        'format' => 'ean13',
        'package_id' => $package->id,
    ])->assertRedirect();
    expect(InventoryProductBarcode::first()->package_id)->toBe($package->id)
        ->and(InventoryProductBarcode::first()->product_id)->toBe($product->id)
        ->and($product->fresh()->default_package_id)->toBe($package->id);
});

it('nests locations, rejects cycles and depth four, and blocks cross-family parents', function () {
    [$family, $users] = catalogFamily();
    InventoryLocation::ensureDefaults();
    $kitchen = InventoryLocation::where('key', 'kitchen')->firstOrFail();
    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Cupboard', 'parent_id' => $kitchen->id])->assertRedirect();
    $cupboard = InventoryLocation::where('name', 'Cupboard')->firstOrFail();
    expect($cupboard->depth)->toBe(2);
    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Top shelf', 'parent_id' => $cupboard->id])->assertRedirect();
    $shelf = InventoryLocation::where('name', 'Top shelf')->firstOrFail();
    expect($shelf->depth)->toBe(3);
    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Jar', 'parent_id' => $shelf->id])->assertSessionHasErrors('parent_id');
    actingAs($users[0])->patch("/m/inventory/locations/{$kitchen->id}", ['parent_id' => $shelf->id])->assertSessionHasErrors('parent_id');

    $userB = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $userB->id]);
    $familyB->members()->attach($userB, ['role' => 'admin']);
    session(['active_family_id' => $familyB->id]);
    CurrentFamily::set($familyB->id);
    app(ModuleRegistry::class)->enable('inventory', $familyB->id);
    InventoryLocation::ensureDefaults();
    $foreign = InventoryLocation::where('key', 'kitchen')->firstOrFail();
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    actingAs($users[0])->withSession(['active_family_id' => $family->id])
        ->patch("/m/inventory/locations/{$kitchen->id}", ['parent_id' => $foreign->id])
        ->assertSessionHasErrors('parent_id');
});

it('backfills catalog metadata from trash, unknown and fractional legacy quantities', function () {
    [, $users] = catalogFamily();
    $unknown = catalogItem(['name' => 'Ketchup', 'quantity' => null, 'unit' => 'bottles']);
    $zero = catalogItem(['name' => 'Eggs', 'quantity' => 0, 'unit' => 'pieces']);
    $frac = catalogItem(['name' => 'Coffee', 'quantity' => 0.5, 'unit' => 'kg']);
    $badCount = catalogItem(['name' => 'Odd packs', 'quantity' => 1.5, 'unit' => 'packs']);
    $trashed = catalogItem(['name' => 'Gone', 'quantity' => 2, 'unit' => 'pieces']);
    $trashed->delete();

    InventoryProduct::withTrashed()->delete();
    DB::table('inventory_items')->update(['product_id' => null]);
    CatalogBackfill::run();

    $unknownProduct = InventoryProduct::where('legacy_item_id', $unknown->id)->firstOrFail();
    expect($unknownProduct->stock_state)->toBe('uncounted')
        ->and($unknown->fresh()->getRawOriginal('quantity'))->toBeNull()
        ->and(InventoryProduct::where('legacy_item_id', $zero->id)->firstOrFail()->stock_state)->toBe('counted')
        ->and((string) $frac->fresh()->getRawOriginal('quantity'))->toStartWith('0.5')
        ->and(InventoryProduct::where('legacy_item_id', $badCount->id)->firstOrFail()->legacy_fractional_count)->toBeTrue()
        ->and((string) $badCount->fresh()->getRawOriginal('quantity'))->toStartWith('1.5')
        ->and(InventoryProduct::withTrashed()->where('legacy_item_id', $trashed->id)->firstOrFail()->trashed())->toBeTrue();
});

it('re-runs the catalog migration on a populated legacy inventory without changing quantities', function () {
    [, $users] = catalogFamily();
    $item = catalogItem(['name' => 'Rice', 'quantity' => 0.5, 'unit' => 'kg', 'min_quantity' => 0.25]);
    $trashed = catalogItem(['name' => 'Old soap', 'quantity' => null, 'unit' => 'bottles']);
    $trashed->delete();
    $before = [
        'rice' => (string) $item->fresh()->getRawOriginal('quantity'),
        'soap' => $trashed->fresh()->getRawOriginal('quantity'),
        'logs' => DB::table('inventory_log')->count(),
    ];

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
    $migration = require base_path('modules/inventory/database/migrations/2026_12_20_120000_create_inventory_catalog_foundation.php');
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
    $migration->down();
    expect(DB::table('inventory_items')->where('id', $item->id)->value('quantity'))->not->toBeNull();
    $migration->up();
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

    expect((string) $item->fresh()->getRawOriginal('quantity'))->toBe($before['rice'])
        ->and($trashed->fresh()->getRawOriginal('quantity'))->toBe($before['soap'])
        ->and(DB::table('inventory_log')->count())->toBe($before['logs'])
        ->and(InventoryProduct::where('legacy_item_id', $item->id)->exists())->toBeTrue()
        ->and(InventoryProduct::withTrashed()->where('legacy_item_id', $trashed->id)->firstOrFail()->stock_state)->toBe('uncounted');
});

it('keeps shopping linkage optional and rejects a foreign product', function () {
    [$family, $users] = catalogFamily();
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    $list = ShoppingList::create(['name' => 'Weekly', 'created_by' => $users[0]->id]);
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", ['name' => 'Milk'])->assertRedirect();
    expect(ShoppingItem::where('name', 'Milk')->firstOrFail()->inventory_product_id)->toBeNull();

    actingAs($users[0])->post('/m/inventory/products', ['name' => 'Milk', 'stock_unit' => 'L'])->assertRedirect();
    $product = InventoryProduct::where('name', 'Milk')->firstOrFail();
    $item = ShoppingItem::where('name', 'Milk')->firstOrFail();
    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", ['inventory_product_id' => $product->id])->assertRedirect();
    expect($item->fresh()->inventory_product_id)->toBe($product->id);

    $userB = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $userB->id]);
    $familyB->members()->attach($userB, ['role' => 'admin']);
    CurrentFamily::set($familyB->id);
    app(ModuleRegistry::class)->enable('inventory', $familyB->id);
    $foreign = InventoryProduct::create([
        'name' => 'Secret',
        'stock_unit_id' => InventoryUnit::forKey('pieces', $familyB->id)->id,
        'public_id' => 'abcdabcdabcdabcd',
    ]);
    CurrentFamily::set($family->id);
    session(['active_family_id' => $family->id]);
    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", ['inventory_product_id' => $foreign->id])->assertSessionHasErrors('inventory_product_id');
});

it('blocks a teen from the catalog and a member from location administration', function () {
    [$family, $users] = catalogFamily(2);
    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);
    actingAs($teen)->withSession(['active_family_id' => $family->id])->get('/m/inventory/products')->assertNotFound();
    actingAs($users[1])->post('/m/inventory/locations', ['name' => 'Attic'])->assertForbidden();
    actingAs($users[1])->post('/m/inventory/products', ['name' => 'Soap', 'stock_unit' => 'bottles'])->assertRedirect();
});

it('translates new catalog strings in every locale', function () {
    foreach (array_keys(Translations::LOCALES) as $locale) {
        foreach (['inventory.products_title', 'inventory.barcode_format_required', 'shopping.inventory_product_label'] as $key) {
            $shown = Translations::get($key, $locale);
            expect($shown)->not->toBe($key);
        }
    }
});
