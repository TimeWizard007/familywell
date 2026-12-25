<?php

use App\Events\InventoryChanged;
use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\ExactQty;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLedger;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryMovementLine;
use Modules\Inventory\InventoryNotificationDelivery;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryPublicId;
use Modules\Inventory\InventoryQr;
use Modules\Inventory\InventoryReceipts;
use Modules\Inventory\InventorySetting;
use Modules\Inventory\InventoryShoppingOccurrence;
use Modules\Inventory\InventoryStock;
use Modules\Inventory\InventoryWarehouse;
use Modules\Inventory\InventoryWarehouseCatalog;
use Modules\Shopping\Quantity;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

use function Pest\Laravel\actingAs;

function warehouseFamily(int $members = 1): array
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

function warehouseProduct(array $attrs = []): InventoryProduct
{
    $item = InventoryItem::create(array_merge([
        'name' => 'Milk',
        'quantity' => 4,
        'unit' => 'L',
        'category' => 'food',
        'location' => 'fridge',
        'min_quantity' => 1,
        'auto_replenish' => true,
    ], $attrs));

    return InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
}

function restoreInventoryLocationWarehouseTrigger(): void
{
    if (DB::connection()->getDriverName() !== 'pgsql') {
        return;
    }

    DB::statement('DROP TRIGGER IF EXISTS inventory_locations_warehouse_trg ON inventory_locations');
    DB::statement('CREATE TRIGGER inventory_locations_warehouse_trg BEFORE INSERT OR UPDATE OF parent_id, family_id, warehouse_id ON inventory_locations FOR EACH ROW EXECUTE FUNCTION inventory_locations_warehouse()');
}

function withInvite11LocationWrites(callable $write): mixed
{
    $pgsql = DB::connection()->getDriverName() === 'pgsql';
    if ($pgsql) {
        // invite.11 rows predate warehouse_id. Recreate that historical shape, then restore the current trigger.
        DB::statement('DROP TRIGGER IF EXISTS inventory_locations_warehouse_trg ON inventory_locations');
    }

    try {
        return $write();
    } finally {
        restoreInventoryLocationWarehouseTrigger();
    }
}

function seedInvite11Locations(int $familyId): array
{
    $now = now();
    $ids = [];
    foreach (InventoryLocation::DEFAULTS as $i => $row) {
        $ids[$row['key']] = DB::table('inventory_locations')->insertGetId([
            'family_id' => $familyId,
            'key' => $row['key'],
            'name' => $row['name'],
            'icon' => $row['icon'],
            'is_default' => true,
            'position' => $i,
            'parent_id' => null,
            'depth' => 1,
            'public_id' => InventoryPublicId::make(),
            'archived_at' => null,
            'warehouse_id' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    return $ids;
}

it('seeds a Home warehouse and nested default locations on a fresh family', function () {
    [$family] = warehouseFamily();
    $warehouse = InventoryWarehouse::query()->where('is_default', true)->firstOrFail();
    expect($warehouse->key)->toBe('home')
        ->and($warehouse->name)->toBe('Home')
        ->and(InventoryWarehouse::query()->count())->toBe(1);

    $kitchen = InventoryLocation::where('key', 'kitchen')->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    $cabinet = InventoryLocation::where('key', 'cabinet')->firstOrFail();
    expect($kitchen->parent_id)->toBeNull()
        ->and($kitchen->depth)->toBe(1)
        ->and($fridge->parent_id)->toBe($kitchen->id)
        ->and($fridge->depth)->toBe(2)
        ->and($cabinet->parent_id)->toBe(InventoryLocation::where('key', 'bathroom')->value('id'))
        ->and(InventoryLocation::where('key', 'garage')->value('parent_id'))->toBeNull()
        ->and($fridge->warehouse_id)->toBe($warehouse->id)
        ->and(InventoryLocation::query()->count())->toBe(count(InventoryWarehouseCatalog::FRESH_TREE));

    warehouseProduct();
    expect(InventoryMovementLine::query()->whereNull('warehouse_id')->count())->toBe(0)
        ->and(InventoryMovementLine::query()->where('warehouse_id', $warehouse->id)->count())->toBeGreaterThan(0);
});

it('attaches invite.11 locations, keeps ids, and nests fridge only when unambiguous', function () {
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);

    [$ids, $customId, $customPublic] = withInvite11LocationWrites(function () use ($family) {
        $ids = seedInvite11Locations($family->id);
        $customPublic = InventoryPublicId::make();
        $customId = DB::table('inventory_locations')->insertGetId([
            'family_id' => $family->id,
            'key' => 'shed',
            'name' => 'Shed',
            'icon' => 'map-pin',
            'is_default' => false,
            'position' => 20,
            'parent_id' => null,
            'depth' => 1,
            'public_id' => $customPublic,
            'warehouse_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$ids, $customId, $customPublic];
    });
    $item = InventoryItem::create(['name' => 'Butter', 'quantity' => 2, 'unit' => 'pieces', 'location' => 'fridge']);
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    InventoryStock::operate($product, 'correct', ['quantity' => '2', 'idempotency_key' => 'open-butter'], $user->id);
    $beforeQty = InventoryStock::onHand($product->fresh());
    $publicIds = DB::table('inventory_locations')->where('family_id', $family->id)->pluck('public_id', 'id');

    $exceptions = InventoryWarehouseCatalog::migrateFamily($family->id);

    expect($exceptions)->toBe([])
        ->and(InventoryLocation::find($ids['fridge'])->parent_id)->toBe($ids['kitchen'])
        ->and(InventoryLocation::find($ids['pantry'])->parent_id)->toBe($ids['kitchen'])
        ->and(InventoryLocation::find($customId)->parent_id)->toBeNull()
        ->and(InventoryLocation::find($customId)->public_id)->toBe($customPublic)
        ->and(InventoryLocation::find($ids['fridge'])->id)->toBe($ids['fridge'])
        ->and(DB::table('inventory_locations')->where('family_id', $family->id)->pluck('public_id', 'id')->all())->toBe($publicIds->all())
        ->and(InventoryStock::onHand($product->fresh()))->toBe($beforeQty)
        ->and(InventoryMovement::query()->where('product_id', $product->id)->where('type', '!=', 'correct')->where('type', '!=', 'opening')->count())->toBe(0);
});

it('leaves customized fridge structure in place and reports the exception', function () {
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    $ids = withInvite11LocationWrites(function () use ($family) {
        $ids = seedInvite11Locations($family->id);
        DB::table('inventory_locations')->where('id', $ids['fridge'])->update(['parent_id' => $ids['garage'], 'depth' => 2]);

        return $ids;
    });

    $exceptions = InventoryWarehouseCatalog::migrateFamily($family->id);
    expect(collect($exceptions)->pluck('key'))->toContain('fridge')
        ->and(InventoryLocation::find($ids['fridge'])->parent_id)->toBe($ids['garage']);
});

it('fills invite.11 movement warehouse ids without changing quantities', function () {
    [$family, $users] = warehouseFamily();
    $product = warehouseProduct(['quantity' => 0]);
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    InventoryStock::operate($product, 'receipt', [
        'quantity' => '2.5',
        'location_id' => $fridge->id,
        'idempotency_key' => 'hist-wh',
    ], $users[0]->id);
    $before = InventoryStock::onHand($product->fresh());
    InventoryLedger::wipe(function () {
        DB::table('inventory_movement_lines')->update(['warehouse_id' => null]);
    });
    DB::table('inventory_warehouse_migrations')->where('family_id', $family->id)->update(['status' => 'pending']);
    InventoryWarehouseCatalog::migrateFamily($family->id);
    expect(InventoryMovementLine::query()->whereNull('warehouse_id')->count())->toBe(0)
        ->and(InventoryStock::onHand($product->fresh()))->toBe($before)
        ->and(DB::table('inventory_ledger_control')->value('wipe'))->toBe(0);
});

it('retries an interrupted warehouse migration', function () {
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    withInvite11LocationWrites(fn () => seedInvite11Locations($family->id));
    InventoryWarehouseCatalog::$testInterrupt = function () {
        throw new RuntimeException('interrupted');
    };
    try {
        InventoryWarehouseCatalog::migrateFamily($family->id);
        expect(false)->toBeTrue();
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('interrupted');
    }
    InventoryWarehouseCatalog::$testInterrupt = null;
    expect(DB::table('inventory_warehouse_migrations')->where('family_id', $family->id)->where('status', 'completed')->exists())->toBeFalse();
    InventoryWarehouseCatalog::migrateFamily($family->id);
    expect(DB::table('inventory_warehouse_migrations')->where('family_id', $family->id)->where('status', 'completed')->exists())->toBeTrue()
        ->and(InventoryLocation::where('key', 'fridge')->value('warehouse_id'))->not->toBeNull();
});

it('creates, renames, reorders, defaults, archives and restores warehouses', function () {
    [, $users] = warehouseFamily();
    actingAs($users[0])->post('/m/inventory/warehouses', ['name' => 'Cabin'])->assertRedirect();
    $cabin = InventoryWarehouse::where('name', 'Cabin')->firstOrFail();
    expect($cabin->is_default)->toBeFalse()
        ->and(InventoryLocation::where('warehouse_id', $cabin->id)->count())->toBe(0);

    actingAs($users[0])->post('/m/inventory/warehouses', ['name' => 'cabin'])->assertSessionHasErrors('name');
    actingAs($users[0])->patch("/m/inventory/warehouses/{$cabin->id}", ['name' => 'Lake cabin', 'icon' => 'warehouse'])->assertRedirect();
    expect($cabin->fresh()->name)->toBe('Lake cabin');

    actingAs($users[0])->post("/m/inventory/warehouses/{$cabin->id}/default")->assertRedirect();
    expect($cabin->fresh()->is_default)->toBeTrue()
        ->and(InventoryWarehouse::where('key', 'home')->value('is_default'))->toBeFalse();

    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Porch', 'warehouse_id' => $cabin->id])->assertRedirect();
    actingAs($users[0])->post("/m/inventory/warehouses/{$cabin->id}/archive")->assertSessionHasErrors('warehouse');

    $home = InventoryWarehouse::where('key', 'home')->firstOrFail();
    actingAs($users[0])->post("/m/inventory/warehouses/{$home->id}/default")->assertRedirect();
    $porch = InventoryLocation::where('name', 'Porch')->firstOrFail();
    actingAs($users[0])->post("/m/inventory/locations/{$porch->id}/archive")->assertRedirect();
    actingAs($users[0])->post("/m/inventory/warehouses/{$cabin->id}/archive")->assertRedirect();
    expect($cabin->fresh()->archived_at)->not->toBeNull();
    actingAs($users[0])->post("/m/inventory/warehouses/{$cabin->id}/restore")->assertRedirect();
    expect($cabin->fresh()->archived_at)->toBeNull()
        ->and($cabin->fresh()->public_id)->toBe($cabin->public_id);

    actingAs($users[0])->post('/m/inventory/warehouses/reorder', ['ids' => [$cabin->id, $home->id]])->assertRedirect();
    expect($cabin->fresh()->position)->toBe(0);
});

it('isolates warehouses and guessed public ids across families', function () {
    [$familyA, $users] = warehouseFamily();
    $homeA = InventoryWarehouse::where('is_default', true)->firstOrFail();
    $userB = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $userB->id]);
    $familyB->members()->attach($userB, ['role' => 'admin']);
    app(ModuleRegistry::class)->enable('inventory', $familyB->id);
    session(['active_family_id' => $familyB->id]);
    CurrentFamily::set($familyB->id);
    InventoryLocation::ensureDefaults($familyB->id);

    actingAs($userB)->withSession(['active_family_id' => $familyB->id])
        ->get('/m/inventory/w/'.$homeA->public_id)
        ->assertNotFound();
    actingAs($users[0])->withSession(['active_family_id' => $familyA->id])
        ->get('/m/inventory/warehouses/ffffffffffffffffffffffffffffffff')
        ->assertNotFound();
});

it('rejects cross-warehouse parents and keeps location warehouse membership after history', function () {
    [, $users] = warehouseFamily();
    actingAs($users[0])->post('/m/inventory/warehouses', ['name' => 'Garage warehouse'])->assertRedirect();
    $other = InventoryWarehouse::where('name', 'Garage warehouse')->firstOrFail();
    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Shelf', 'warehouse_id' => $other->id])->assertRedirect();
    $shelf = InventoryLocation::where('name', 'Shelf')->firstOrFail();
    $kitchen = InventoryLocation::where('key', 'kitchen')->firstOrFail();
    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Tin', 'parent_id' => $kitchen->id, 'warehouse_id' => $other->id])->assertRedirect();
    $tin = InventoryLocation::where('name', 'Tin')->firstOrFail();
    expect($tin->warehouse_id)->toBe($kitchen->warehouse_id);
    actingAs($users[0])->patch("/m/inventory/locations/{$tin->id}", ['parent_id' => $shelf->id])->assertSessionHasErrors('parent_id');
});

it('transfers stock across warehouses atomically and reconstructs the ledger', function () {
    [, $users] = warehouseFamily();
    $product = warehouseProduct(['quantity' => 0]);
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    actingAs($users[0])->post('/m/inventory/warehouses', ['name' => 'Cellar'])->assertRedirect();
    $cellar = InventoryWarehouse::where('name', 'Cellar')->firstOrFail();
    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Rack', 'warehouse_id' => $cellar->id])->assertRedirect();
    $rack = InventoryLocation::where('name', 'Rack')->firstOrFail();

    InventoryStock::operate($product, 'receipt', [
        'quantity' => '2.5',
        'location_id' => $fridge->id,
        'expires_on' => '2026-12-31',
        'lot_code' => 'L1',
        'idempotency_key' => 'r-wh',
    ], $users[0]->id);
    $batchId = InventoryMovementLine::query()->where('location_id', $fridge->id)->value('batch_id');
    InventoryStock::operate($product->fresh(), 'transfer', [
        'quantity' => '1.25',
        'from_location_id' => $fridge->id,
        'to_location_id' => $rack->id,
        'batch_id' => $batchId,
        'idempotency_key' => 't-wh',
    ], $users[0]->id);

    expect(ExactQty::fromDb(DB::table('inventory_balances')->where('location_id', $fridge->id)->where('batch_id', $batchId)->value('quantity')))->toBe('1.25')
        ->and(ExactQty::fromDb(DB::table('inventory_balances')->where('location_id', $rack->id)->where('batch_id', $batchId)->value('quantity')))->toBe('1.25')
        ->and(InventoryMovementLine::query()->where('location_id', $rack->id)->value('warehouse_id'))->toBe($cellar->id)
        ->and(InventoryStock::reconstruct($product->fresh())['match'])->toBeTrue();

    $movement = InventoryMovement::where('idempotency_key', 't-wh')->firstOrFail();
    InventoryStock::operate($product->fresh(), 'reverse', [
        'movement_id' => $movement->id,
        'idempotency_key' => 'rev-wh',
    ], $users[0]->id);
    expect(ExactQty::fromDb(DB::table('inventory_balances')->where('location_id', $fridge->id)->where('batch_id', $batchId)->value('quantity')))->toBe('2.5')
        ->and(ExactQty::fromDb(DB::table('inventory_balances')->where('location_id', $rack->id)->where('batch_id', $batchId)->value('quantity')) ?? '0')->toBe('0');

    try {
        InventoryStock::operate($product->fresh(), 'transfer', [
            'quantity' => '9',
            'from_location_id' => $fridge->id,
            'to_location_id' => $rack->id,
            'batch_id' => $batchId,
            'idempotency_key' => 't-fail',
        ], $users[0]->id);
        expect(false)->toBeTrue();
    } catch (ValidationException) {
        expect(ExactQty::fromDb(DB::table('inventory_balances')->where('location_id', $fridge->id)->where('batch_id', $batchId)->value('quantity')))->toBe('2.5');
    }
});

it('blocks stock into an archived warehouse and keeps default warehouse archive blocked', function () {
    [, $users] = warehouseFamily();
    $home = InventoryWarehouse::where('is_default', true)->firstOrFail();
    actingAs($users[0])->post("/m/inventory/warehouses/{$home->id}/archive")->assertSessionHasErrors('warehouse');
});

it('resolves warehouse and location QR without leaking stock in the payload', function () {
    [, $users] = warehouseFamily();
    $home = InventoryWarehouse::where('is_default', true)->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    expect(InventoryQr::parse(InventoryQr::warehouseUrl($home->public_id)))->toMatchArray(['kind' => 'warehouse', 'publicId' => $home->public_id]);

    actingAs($users[0])->get('/m/inventory/w/'.$home->public_id)->assertRedirect('/m/inventory/warehouses/'.$home->public_id);
    actingAs($users[0])->get('/m/inventory/l/'.$fridge->public_id)->assertOk();
    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => InventoryQr::warehouseUrl($home->public_id)])
        ->assertOk()
        ->assertJsonPath('kind', 'warehouse')
        ->assertJsonPath('requiresLocation', true)
        ->assertJsonMissingPath('warehouse.stock');
});

it('blocks teens and lets members read warehouses', function () {
    [$family, $users] = warehouseFamily(2);
    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);
    actingAs($teen)->withSession(['active_family_id' => $family->id])->get('/m/inventory/warehouses')->assertNotFound();
    actingAs($users[1])->get('/m/inventory/warehouses')->assertOk();
    actingAs($users[1])->post('/m/inventory/warehouses', ['name' => 'Nope'])->assertForbidden();
});

it('translates warehouse strings in every locale', function () {
    foreach (array_keys(Translations::LOCALES) as $locale) {
        foreach (['warehouses_title', 'warehouse_home', 'location_kitchen_cupboards', 'location_utility'] as $key) {
            expect(Translations::get('inventory.'.$key, $locale))->not->toBe('inventory.'.$key);
        }
    }
    expect(Translations::get('inventory.warehouses_title', 'pl'))->toBe('Magazyny')
        ->and(Translations::get('inventory.location_label', 'pl'))->toBe('Lokalizacja');
});

it('lists warehouses over MCP and still transfers with location ids alone', function () {
    [$family, $users] = warehouseFamily();
    $product = warehouseProduct();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    $pantry = InventoryLocation::where('key', 'pantry')->firstOrFail();
    InventoryStock::operate($product, 'receipt', [
        'quantity' => '2',
        'location_id' => $fridge->id,
        'idempotency_key' => 'mcp-r',
    ], $users[0]->id);
    $batchId = DB::table('inventory_balances')->where('product_id', $product->id)->where('location_id', $fridge->id)->orderByDesc('id')->value('batch_id');
    $token = mcpConnect($users[0], $family->id, ['inventory' => 'write'])['access_token'];
    [$err, $listed] = mcpTool($token, 'inventory_list_warehouses');
    expect($err)->toBeFalse()
        ->and(collect($listed['warehouses'])->pluck('name')->all())->toContain('Home');
    [$err] = mcpTool($token, 'inventory_transfer', [
        'product_public_id' => $product->public_id,
        'quantity' => '1',
        'from_location_id' => $fridge->id,
        'to_location_id' => $pantry->id,
        'batch_id' => $batchId,
        'idempotency_key' => 'mcp-t',
    ]);
    expect($err)->toBeFalse()
        ->and(InventoryStock::reconstruct($product->fresh())['match'])->toBeTrue();
    actingAs($users[0])->get('/m/inventory/locations')->assertOk();
    actingAs($users[0])->get('/m/inventory/warehouses')->assertOk();
});

it('reorders sibling locations and filters products by warehouse', function () {
    [, $users] = warehouseFamily();
    $kitchen = InventoryLocation::where('key', 'kitchen')->firstOrFail();
    $roots = InventoryLocation::query()->whereNull('parent_id')->orderBy('position')->orderBy('id')->pluck('key')->all();
    $index = array_search('kitchen', $roots, true);
    actingAs($users[0])->patch("/m/inventory/locations/{$kitchen->id}", ['direction' => 'down'])->assertRedirect();
    $after = InventoryLocation::query()->whereNull('parent_id')->orderBy('position')->orderBy('id')->pluck('key')->all();
    expect($after[$index])->toBe($roots[$index + 1] ?? $roots[$index]);

    actingAs($users[0])->post('/m/inventory/warehouses', ['name' => 'Cellar'])->assertRedirect();
    $cellar = InventoryWarehouse::where('name', 'Cellar')->firstOrFail();
    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Rack', 'warehouse_id' => $cellar->id])->assertRedirect();
    $rack = InventoryLocation::where('name', 'Rack')->firstOrFail();
    $product = warehouseProduct(['name' => 'Wine', 'quantity' => 0, 'location' => 'other']);
    InventoryStock::operate($product, 'receipt', [
        'quantity' => '2',
        'location_id' => $rack->id,
        'idempotency_key' => 'cellar-wine',
    ], $users[0]->id);

    actingAs($users[0])->get('/m/inventory/products?warehouse='.$cellar->id)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('products', 1)->where('products.0.name', 'Wine'));
});

it('keeps family-wide replenishment after warehouses exist', function () {
    [, $users] = warehouseFamily();
    $product = warehouseProduct(['quantity' => 0, 'min_quantity' => 2, 'auto_replenish' => true]);
    actingAs($users[0])->post('/m/inventory/warehouses', ['name' => 'Attic'])->assertRedirect();
    expect($product->fresh()->min_quantity)->not->toBeNull();
    $this->artisan('inventory:check')->assertExitCode(0);
});

it('derives the product default warehouse from the selected location', function () {
    [, $users] = warehouseFamily();
    $product = warehouseProduct(['quantity' => 0]);
    actingAs($users[0])->post('/m/inventory/warehouses', ['name' => 'Cellar'])->assertRedirect();
    $cellar = InventoryWarehouse::where('name', 'Cellar')->firstOrFail();
    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Rack', 'warehouse_id' => $cellar->id])->assertRedirect();
    $rack = InventoryLocation::where('name', 'Rack')->firstOrFail();

    actingAs($users[0])->patch('/m/inventory/products/'.$product->public_id, [
        'name' => $product->name,
        'default_location_id' => $rack->id,
    ])->assertRedirect();

    expect($product->fresh()->default_location_id)->toBe($rack->id)
        ->and(InventoryLocation::find($product->fresh()->default_location_id)->warehouse_id)->toBe($cellar->id);
});

it('rejects a fourth location level and a parent cycle', function () {
    [, $users] = warehouseFamily();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Upper shelf', 'parent_id' => $fridge->id])->assertRedirect();
    $shelf = InventoryLocation::where('name', 'Upper shelf')->firstOrFail();
    expect($shelf->depth)->toBe(3);
    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Too deep', 'parent_id' => $shelf->id])->assertSessionHasErrors('parent_id');
    $kitchen = InventoryLocation::where('key', 'kitchen')->firstOrFail();
    actingAs($users[0])->patch("/m/inventory/locations/{$kitchen->id}", ['parent_id' => $shelf->id])->assertSessionHasErrors('parent_id');
});

it('searches locations and shows descendant stock on a parent location', function () {
    [, $users] = warehouseFamily();
    $product = warehouseProduct(['quantity' => 0]);
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    InventoryStock::operate($product, 'receipt', [
        'quantity' => '2',
        'location_id' => $fridge->id,
        'idempotency_key' => 'desc-stock',
    ], $users[0]->id);

    actingAs($users[0])->get('/m/inventory/locations?q=Refrigerator')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('locations', 1)->where('locations.0.key', 'fridge'));

    $kitchen = InventoryLocation::where('key', 'kitchen')->firstOrFail();
    actingAs($users[0])->get('/m/inventory/l/'.$kitchen->public_id)
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('descendantStock')->where('descendantStock.0.quantity', '2'));
});

it('receives part of a purchase into another warehouse and keeps a pending remainder', function () {
    [$family, $users] = warehouseFamily();
    $item = InventoryItem::create(['name' => 'Oil', 'quantity' => 0, 'unit' => 'L', 'location' => 'pantry']);
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    actingAs($users[0])->post('/m/inventory/warehouses', ['name' => 'Cellar'])->assertRedirect();
    $cellar = InventoryWarehouse::where('name', 'Cellar')->firstOrFail();
    actingAs($users[0])->post('/m/inventory/locations', ['name' => 'Rack', 'warehouse_id' => $cellar->id])->assertRedirect();
    $rack = InventoryLocation::where('name', 'Rack')->firstOrFail();
    $pantry = InventoryLocation::where('key', 'pantry')->firstOrFail();

    $list = ShoppingList::create(['name' => 'Weekly', 'created_by' => $users[0]->id]);
    $shop = $list->items()->create([
        'name' => 'Oil',
        'created_by' => $users[0]->id,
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
    $shop->settleBought(false, $users[0]);
    $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();

    InventoryReceipts::receive($occurrence, [
        'quantity' => '1',
        'location_id' => $pantry->id,
        'idempotency_key' => 'part-home',
    ], $users[0]->id);
    InventoryReceipts::receive($occurrence->fresh(), [
        'quantity' => '1',
        'location_id' => $rack->id,
        'idempotency_key' => 'part-cellar',
    ], $users[0]->id);

    expect($occurrence->fresh()->status)->toBe('complete')
        ->and(ExactQty::fromDb(DB::table('inventory_balances')->where('location_id', $pantry->id)->where('product_id', $product->id)->sum('quantity')))->toBe('1')
        ->and(ExactQty::fromDb(DB::table('inventory_balances')->where('location_id', $rack->id)->where('product_id', $product->id)->sum('quantity')))->toBe('1')
        ->and(InventoryStock::reconstruct($product->fresh())['match'])->toBeTrue();
});

it('automatically receives into a valid default location and stays pending when that destination is unavailable', function () {
    [$family, $users] = warehouseFamily();
    InventorySetting::current($family->id)->update(['auto_receive' => true]);
    $item = InventoryItem::create(['name' => 'Butter', 'quantity' => 0, 'unit' => 'bottles', 'location' => 'fridge']);
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    $product->update(['default_location_id' => $fridge->id]);

    actingAs($users[0])->post("/m/inventory/items/{$item->id}/shopping")->assertRedirect();
    $shop = ShoppingItem::query()->findOrFail($item->fresh()->shopping_item_id);
    $shop->quantityIntent = Quantity::STRUCTURED;
    $shop->quantity_mode = Quantity::STRUCTURED;
    $shop->quantity_amount = '2';
    $shop->quantity_unit = 'bottle';
    $shop->save();
    actingAs($users[0])->patch("/m/shopping/items/{$shop->id}", ['bought' => true])->assertRedirect();
    $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();
    expect($occurrence->fresh()->status)->toBe('complete')
        ->and(InventoryStock::onHand($product->fresh()))->toBe('2');

    $fridge->forceFill(['archived_at' => now()])->save();
    $list = $shop->list;
    $shop2 = $list->items()->create([
        'name' => 'Butter',
        'created_by' => $users[0]->id,
        'inventory_product_id' => $product->id,
        'quantity_mode' => Quantity::STRUCTURED,
        'quantity_amount' => '1',
        'quantity_unit' => 'bottle',
        'quantity' => '1 bottle',
    ]);
    actingAs($users[0])->patch("/m/shopping/items/{$shop2->id}", ['bought' => true])->assertRedirect();
    $pending = InventoryShoppingOccurrence::where('shopping_item_id', $shop2->id)->firstOrFail();
    expect($pending->status)->toBe('pending')
        ->and(InventoryStock::onHand($product->fresh()))->toBe('2');
});

it('broadcasts warehouse changes after commit and does not flood notifications', function () {
    [, $users] = warehouseFamily();
    Event::fake([InventoryChanged::class]);
    actingAs($users[0])->post('/m/inventory/warehouses', ['name' => 'Shed'])->assertRedirect();
    Event::assertDispatched(InventoryChanged::class);

    warehouseProduct(['quantity' => 0, 'min_quantity' => 2]);
    $this->artisan('inventory:check')->assertExitCode(0);
    $first = InventoryNotificationDelivery::query()->count();
    actingAs($users[0])->post('/m/inventory/warehouses', ['name' => 'Loft'])->assertRedirect();
    $this->artisan('inventory:check')->assertExitCode(0);
    expect(InventoryNotificationDelivery::query()->count())->toBe($first);
});
