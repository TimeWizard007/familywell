<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\InventoryCategory;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryProduct;
use Modules\Shopping\DepartmentCatalog;
use Modules\Shopping\Quantity;
use Modules\Shopping\SharedProductCategories;
use Modules\Shopping\ShoppingDepartment;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;
use Modules\Shopping\StoreTemplates;

use function Pest\Laravel\actingAs;

function p1Family(array $modules = ['inventory', 'shopping']): array
{
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    foreach ($modules as $module) {
        app(ModuleRegistry::class)->enable($module, $family->id);
    }

    return [$family, $user];
}

function p1Invite11Categories(int $familyId): void
{
    foreach (InventoryCategory::DEFAULTS as $i => $row) {
        DB::table('inventory_categories')->insert($row + [
            'family_id' => $familyId,
            'is_default' => true,
            'position' => $i,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

it('seeds 37 canonical builtins on a fresh install and keeps other last', function () {
    [$family] = p1Family();
    SharedProductCategories::ensure($family->id);

    $rows = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->orderBy('position')->orderBy('id')->get();
    expect($rows)->toHaveCount(37)
        ->and($rows->pluck('slug')->all())->toBe(SharedProductCategories::slugs())
        ->and($rows->last()->slug)->toBe('other')
        ->and($rows->pluck('slug')->all())->not->toContain('food', 'bathroom', 'laundry', 'drinks', 'cleaning');

    foreach (StoreTemplates::default() as [$slug, $name, $icon]) {
        $row = $rows->firstWhere('slug', $slug);
        expect($row->name)->toBe($name)->and($row->icon)->toBe($icon);
    }
    expect($rows->firstWhere('slug', 'hand-tools')->name)->toBe('Hand tools')
        ->and($rows->firstWhere('slug', 'medicine')->icon)->toBe('pill')
        ->and($rows->firstWhere('slug', 'electronics')->name)->toBe('Electronics');
});

it('upgrades an invite.11 populated family without duplicate equivalent defaults', function () {
    [$family] = p1Family();
    p1Invite11Categories($family->id);
    InventoryItem::create(['name' => 'Juice', 'quantity' => 1, 'unit' => 'L', 'category' => 'drinks', 'location' => 'fridge']);
    InventoryItem::create(['name' => 'Soap', 'quantity' => 1, 'unit' => 'bottles', 'category' => 'cleaning', 'location' => 'kitchen']);
    InventoryItem::create(['name' => 'Tape', 'quantity' => 1, 'unit' => 'pieces', 'category' => 'household', 'location' => 'garage']);
    InventoryItem::create(['name' => 'Rice', 'quantity' => 1, 'unit' => 'kg', 'category' => 'food', 'location' => 'pantry']);
    InventoryItem::create(['name' => 'Shampoo', 'quantity' => 1, 'unit' => 'bottles', 'category' => 'bathroom', 'location' => 'bathroom']);
    InventoryItem::create(['name' => 'Powder', 'quantity' => 1, 'unit' => 'boxes', 'category' => 'laundry', 'location' => 'garage']);

    SharedProductCategories::migrateFamily($family->id);

    expect(InventoryItem::where('name', 'Juice')->value('category'))->toBe('beverages')
        ->and(InventoryItem::where('name', 'Soap')->value('category'))->toBe('household')
        ->and(InventoryItem::where('name', 'Tape')->value('category'))->toBe('supplies')
        ->and(InventoryItem::where('name', 'Rice')->value('category'))->toBe('food')
        ->and(InventoryItem::where('name', 'Shampoo')->value('category'))->toBe('bathroom')
        ->and(InventoryItem::where('name', 'Powder')->value('category'))->toBe('laundry');

    $slugs = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->pluck('slug');
    expect($slugs)->toContain('food', 'bathroom', 'laundry', 'beverages', 'household', 'supplies')
        ->and($slugs)->not->toContain('drinks', 'cleaning')
        ->and($slugs->filter(fn ($slug) => $slug === 'household'))->toHaveCount(1)
        ->and(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'household')->value('name'))->toBe('Household Cleaning')
        ->and(SharedProductCategories::aliases($family->id, 'inventory')['household'])->toBe('supplies');
});

it('does not map shopping household cleaning through the inventory household alias', function () {
    [$family, $user] = p1Family();
    p1Invite11Categories($family->id);
    SharedProductCategories::migrateFamily($family->id);

    $list = ShoppingList::create(['name' => 'Week', 'created_by' => $user->id]);
    $item = $list->items()->create(['name' => 'Bleach', 'department' => 'household', 'created_by' => $user->id]);

    expect($item->fresh()->department)->toBe('household')
        ->and(InventoryCategory::resolve('household', 'canonical'))->toBe('household')
        ->and(InventoryCategory::resolve('household', 'legacy'))->toBe('supplies')
        ->and(SharedProductCategories::canonicalKey($family->id, 'household', 'inventory', 'canonical'))->toBe('household')
        ->and(SharedProductCategories::canonicalKey($family->id, 'household', 'shopping', 'canonical'))->toBe('household');
    expect(fn () => InventoryCategory::resolve('household'))->toThrow(ValidationException::class);
});

it('preserves customized category order and keeps other last only for the default order', function () {
    [$family] = p1Family(['shopping']);
    foreach ([['other', 'Other', 'basket', 0], ['produce', 'Fruit & Vegetables', 'carrot', 1]] as [$slug, $name, $icon, $position]) {
        $row = new ShoppingDepartment(['slug' => $slug, 'name' => $name, 'name_key' => Quantity::nameKey($name), 'icon' => $icon, 'position' => $position]);
        $row->family_id = $family->id;
        $row->save();
    }

    DepartmentCatalog::ensureBuiltins($family->id);
    $rows = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->orderBy('position')->orderBy('id')->get();
    expect($rows->first()->slug)->toBe('other')
        ->and($rows->firstWhere('slug', 'produce')->position)->toBe(1);
});

it('keeps an identical custom name as an independent identity and keeps a merely similar custom category', function () {
    [$family] = p1Family();
    p1Invite11Categories($family->id);
    DB::table('inventory_categories')->insert([
        ['family_id' => $family->id, 'key' => 'beverages_custom', 'name' => 'Beverages', 'icon' => 'wine', 'color' => '#6B7A99', 'is_default' => false, 'position' => 20, 'created_at' => now(), 'updated_at' => now()],
        ['family_id' => $family->id, 'key' => 'drink_mix', 'name' => 'Drink mix', 'icon' => 'cup-soda', 'color' => '#8A6D9A', 'is_default' => false, 'position' => 21, 'created_at' => now(), 'updated_at' => now()],
    ]);
    InventoryItem::create(['name' => 'Cola', 'quantity' => 1, 'unit' => 'bottles', 'category' => 'beverages_custom']);
    InventoryItem::create(['name' => 'Syrup', 'quantity' => 1, 'unit' => 'bottles', 'category' => 'drink_mix']);

    $exceptions = SharedProductCategories::migrateFamily($family->id);
    $cola = InventoryItem::where('name', 'Cola')->value('category');
    $custom = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', $cola)->first();

    expect($cola)->not->toBe('beverages')
        ->and($custom)->not->toBeNull()
        ->and($custom->icon)->toBe('wine')
        ->and(InventoryItem::where('name', 'Syrup')->value('category'))->toBe('drink-mix')
        ->and(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('name', 'Drink mix')->exists())->toBeTrue()
        ->and(collect($exceptions)->pluck('key'))->toContain('beverages_custom');
});

it('creates, renames, archives and restores one shared category for both modules', function () {
    [$family, $user] = p1Family();
    actingAs($user)->post('/m/inventory/categories', ['name' => 'Camping', 'icon' => 'star'])->assertRedirect();

    $dept = ShoppingDepartment::where('name', 'Camping')->firstOrFail();
    $slug = $dept->slug;
    expect(InventoryCategory::where('key', $slug)->value('name'))->toBe('Camping');

    actingAs($user)->patch('/m/shopping/departments/'.$dept->id, ['name' => 'Camping gear'])->assertOk();
    expect(InventoryCategory::where('key', $slug)->value('name'))->toBe('Camping gear');

    actingAs($user)->patch('/m/inventory/categories/'.InventoryCategory::where('key', $slug)->value('id'), ['name' => 'Camp kit'])->assertRedirect();
    expect(ShoppingDepartment::where('slug', $slug)->value('name'))->toBe('Camp kit');

    actingAs($user)->delete('/m/inventory/categories/'.InventoryCategory::where('key', $slug)->value('id'))->assertRedirect();
    expect(ShoppingDepartment::where('slug', $slug)->value('archived_at'))->not->toBeNull();

    actingAs($user)->post('/m/inventory/categories/'.InventoryCategory::where('key', $slug)->value('id').'/restore')->assertRedirect();
    expect(ShoppingDepartment::where('slug', $slug)->value('archived_at'))->toBeNull();
});

it('copies category through replenishment, linked shopping add, barcode create and receipt identity', function () {
    [$family, $user] = p1Family();
    InventoryCategory::ensureDefaults();
    $item = InventoryItem::createFrom([
        'name' => 'Olive oil',
        'quantity' => 1,
        'unit' => 'bottles',
        'min_quantity' => 2,
        'target_quantity' => 4,
        'category' => 'pantry',
        'location' => 'pantry',
    ], $user->id);

    actingAs($user)->post("/m/inventory/items/{$item->id}/shopping")->assertRedirect();
    $shopping = ShoppingItem::where('name', 'Olive oil')->firstOrFail();
    expect($shopping->department)->toBe('pantry')
        ->and($shopping->inventory_product_id)->not->toBeNull();

    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    $list = ShoppingList::create(['name' => 'Shop', 'created_by' => $user->id]);
    actingAs($user)->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Olive oil refill',
        'inventory_product_id' => $product->id,
    ])->assertRedirect();
    expect(ShoppingItem::where('name', 'Olive oil refill')->value('department'))->toBe('pantry');

    actingAs($user)->post('/m/inventory/scan/create', [
        'name' => 'Pasta',
        'barcode' => '4006381333931',
        'format' => 'ean13',
        'stock_unit' => 'pieces',
        'confirm' => '1',
        'category' => 'pantry',
    ])->assertRedirect();
    expect(InventoryProduct::where('name', 'Pasta')->value('category'))->toBe('pantry');

    $product->category = 'spices';
    $product->save();
    expect($shopping->fresh()->department)->toBe('pantry');
});

it('keeps free-text shopping items and falls unknown shop aisles back without hiding them', function () {
    [$family, $user] = p1Family();
    SharedProductCategories::ensure($family->id);
    $list = ShoppingList::create(['name' => 'Week', 'store' => 'Lidl', 'created_by' => $user->id]);
    $item = $list->items()->create(['name' => 'HDMI cable', 'department' => 'electronics', 'created_by' => $user->id]);

    actingAs($user)->get('/m/shopping/lists/'.$list->id)->assertOk()->assertInertia(
        fn ($page) => $page->has('items')->where('items.0.name', 'HDMI cable')->where('items.0.department', 'electronics')
    );
    expect($item->fresh()->department)->toBe('electronics')
        ->and(DepartmentCatalog::fallback($family->id))->not->toBeEmpty();
});

it('keeps shop grocery aisle order independent of the family catalog', function () {
    [$family, $user] = p1Family();
    actingAs($user)->get('/m/shopping/settings/departments')->assertOk();
    expect(StoreTemplates::default())->toHaveCount(19)
        ->and(DepartmentCatalog::fallback($family->id))->toHaveCount(19);
});

it('lets inventory use the catalog when shopping is disabled', function () {
    [$family, $user] = p1Family(['inventory']);
    actingAs($user)->get('/m/inventory/categories')->assertOk()->assertInertia(
        fn ($page) => $page->has('categories', 37)->where('categories.0.key', 'produce')->where('categories.36.key', 'other')
    );
    actingAs($user)->get('/m/shopping')->assertNotFound();
});

it('isolates families and blocks teens', function () {
    [$familyA, $userA] = p1Family();
    [$familyB] = p1Family();
    SharedProductCategories::ensure($familyA->id);
    SharedProductCategories::ensure($familyB->id);
    expect(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $familyA->id)->pluck('id')->intersect(
        ShoppingDepartment::withoutGlobalScopes()->where('family_id', $familyB->id)->pluck('id')
    ))->toBeEmpty();

    $teen = User::factory()->create();
    $familyA->members()->attach($teen, ['role' => 'teen']);
    actingAs($teen)->withSession(['active_family_id' => $familyA->id])->get('/m/inventory/categories')->assertNotFound();
});

it('accepts invite.11 aliases over MCP and inventory writes', function () {
    [$family, $user] = p1Family();
    p1Invite11Categories($family->id);
    SharedProductCategories::migrateFamily($family->id);

    expect(InventoryCategory::resolve('drinks'))->toBe('beverages')
        ->and(InventoryCategory::resolve('cleaning'))->toBe('household');

    actingAs($user)->post('/m/inventory/items', [
        'name' => 'Juice',
        'quantity' => 1,
        'unit' => 'L',
        'category' => 'drinks',
    ])->assertRedirect();
    expect(InventoryItem::where('name', 'Juice')->value('category'))->toBe('beverages');
});

it('translates the new builtins in all ten locales', function () {
    [$family] = p1Family(['shopping']);
    SharedProductCategories::ensure($family->id);
    $dept = ShoppingDepartment::where('slug', 'electronics')->firstOrFail();
    foreach (['en', 'pl', 'ro', 'de', 'fr', 'nl', 'sv', 'nb', 'pt', 'es'] as $locale) {
        app()->setLocale($locale);
        $label = StoreTemplates::displayName($dept->slug, $dept->name);
        expect($label)->not->toBe('shopping.aisle_electronics')
            ->and($label)->not->toBe('');
        if ($locale !== 'en') {
            expect($label)->not->toBe('Electronics');
        }
    }
});

it('reassigns items off a legacy category without deleting it', function () {
    [$family, $user] = p1Family();
    p1Invite11Categories($family->id);
    InventoryItem::create(['name' => 'Rice', 'quantity' => 1, 'unit' => 'kg', 'category' => 'food']);
    SharedProductCategories::migrateFamily($family->id);
    $food = InventoryCategory::where('key', 'food')->firstOrFail();

    actingAs($user)->post("/m/inventory/categories/{$food->id}/reassign", ['target' => 'pantry'])->assertRedirect();
    expect(InventoryItem::where('name', 'Rice')->value('category'))->toBe('pantry')
        ->and(InventoryCategory::where('key', 'food')->exists())->toBeTrue();
});

it('does not rewrite a populated family during ordinary category reads', function () {
    [$family] = p1Family();
    p1Invite11Categories($family->id);
    InventoryItem::create(['name' => 'Tape', 'quantity' => 1, 'unit' => 'pieces', 'category' => 'household']);

    SharedProductCategories::ensure($family->id);
    InventoryCategory::ensureDefaults($family->id);
    DepartmentCatalog::ensureBuiltins($family->id);

    expect(InventoryItem::where('name', 'Tape')->value('category'))->toBe('household')
        ->and(InventoryCategory::where('key', 'drinks')->exists())->toBeTrue()
        ->and(SharedProductCategories::migrationCompleted($family->id))->toBeFalse()
        ->and(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'supplies')->exists())->toBeFalse();
});

it('selects household and supplies independently over HTTP and keeps shopping household as cleaning', function () {
    [$family, $user] = p1Family();
    p1Invite11Categories($family->id);
    InventoryItem::create(['name' => 'Tape', 'quantity' => 1, 'unit' => 'pieces', 'category' => 'household']);
    SharedProductCategories::migrateFamily($family->id);

    actingAs($user)->post('/m/inventory/items', [
        'name' => 'Bleach',
        'quantity' => 1,
        'unit' => 'bottles',
        'category' => 'household',
        'category_contract' => 'canonical',
    ])->assertRedirect();
    actingAs($user)->post('/m/inventory/items', [
        'name' => 'Tape refill',
        'quantity' => 1,
        'unit' => 'pieces',
        'category' => 'household',
        'category_contract' => 'legacy',
    ])->assertRedirect();
    actingAs($user)->post('/m/inventory/items', [
        'name' => 'Sponges',
        'quantity' => 1,
        'unit' => 'packs',
        'category' => 'supplies',
        'category_contract' => 'canonical',
    ])->assertRedirect();
    actingAs($user)->post('/m/inventory/items', [
        'name' => 'Ambiguous',
        'quantity' => 1,
        'unit' => 'pieces',
        'category' => 'household',
    ])->assertSessionHasErrors('category');

    $list = ShoppingList::create(['name' => 'Week', 'created_by' => $user->id]);
    actingAs($user)->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Floor cleaner',
        'department' => 'household',
    ])->assertRedirect();

    expect(InventoryItem::where('name', 'Bleach')->value('category'))->toBe('household')
        ->and(InventoryItem::where('name', 'Tape refill')->value('category'))->toBe('supplies')
        ->and(InventoryItem::where('name', 'Sponges')->value('category'))->toBe('supplies')
        ->and(InventoryItem::where('name', 'Tape')->value('category'))->toBe('supplies')
        ->and(ShoppingItem::where('name', 'Floor cleaner')->value('department'))->toBe('household')
        ->and(ShoppingDepartment::where('slug', 'household')->value('name'))->toBe('Household Cleaning');
});

it('preserves archived custom categories, slug collisions and repeated migration', function () {
    [$family] = p1Family();
    p1Invite11Categories($family->id);
    DB::table('inventory_categories')->insert([
        'family_id' => $family->id, 'key' => 'camp_kit', 'name' => 'Camp kit', 'icon' => 'star', 'color' => '#6B7A99',
        'is_default' => false, 'position' => 30, 'archived_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('inventory_categories')->insert([
        'family_id' => $family->id, 'key' => 'hand_tools', 'name' => 'My tools', 'icon' => 'hammer', 'color' => '#8A6D9A',
        'is_default' => false, 'position' => 31, 'created_at' => now(), 'updated_at' => now(),
    ]);
    InventoryItem::create(['name' => 'Tent', 'quantity' => 1, 'unit' => 'pieces', 'category' => 'camp_kit']);
    InventoryItem::create(['name' => 'Wrench', 'quantity' => 1, 'unit' => 'pieces', 'category' => 'hand_tools']);

    SharedProductCategories::migrateFamily($family->id);
    $first = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->orderBy('id')->pluck('slug')->all();
    SharedProductCategories::migrateFamily($family->id);
    SharedProductCategories::ensure($family->id);

    $camp = InventoryItem::where('name', 'Tent')->value('category');
    $tools = InventoryItem::where('name', 'Wrench')->value('category');
    expect(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', $camp)->value('archived_at'))->not->toBeNull()
        ->and($tools)->not->toBe('hand-tools')
        ->and(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'hand-tools')->value('name'))->toBe('Hand tools')
        ->and(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->orderBy('id')->pluck('slug')->all())->toBe($first)
        ->and(InventoryItem::where('name', 'Wrench')->value('category'))->toBe($tools);
});

it('retries an interrupted populated migration and rolls the snapshot back', function () {
    [$family] = p1Family();
    p1Invite11Categories($family->id);
    InventoryItem::create(['name' => 'Tape', 'quantity' => 1, 'unit' => 'pieces', 'category' => 'household']);
    InventoryItem::create(['name' => 'Soap', 'quantity' => 1, 'unit' => 'bottles', 'category' => 'cleaning']);

    SharedProductCategories::$testInterrupt = function () {
        throw new RuntimeException('interrupted');
    };
    try {
        SharedProductCategories::migrateFamily($family->id);
        expect(false)->toBeTrue();
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('interrupted');
    } finally {
        SharedProductCategories::$testInterrupt = null;
    }

    expect(InventoryItem::where('name', 'Tape')->value('category'))->toBe('household')
        ->and(InventoryItem::where('name', 'Soap')->value('category'))->toBe('cleaning')
        ->and(SharedProductCategories::migrationCompleted($family->id))->toBeFalse();

    SharedProductCategories::migrateFamily($family->id);
    expect(InventoryItem::where('name', 'Tape')->value('category'))->toBe('supplies')
        ->and(InventoryItem::where('name', 'Soap')->value('category'))->toBe('household')
        ->and(SharedProductCategories::migrationCompleted($family->id))->toBeTrue();

    SharedProductCategories::migrateFamily($family->id);
    SharedProductCategories::ensure($family->id);
    expect(InventoryItem::where('name', 'Tape')->value('category'))->toBe('supplies')
        ->and(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'household')->value('name'))->toBe('Household Cleaning');

    SharedProductCategories::rollbackFamily($family->id);
    expect(InventoryItem::where('name', 'Tape')->value('category'))->toBe('household')
        ->and(InventoryItem::where('name', 'Soap')->value('category'))->toBe('cleaning')
        ->and(InventoryCategory::where('key', 'household')->value('name'))->toBe('Household')
        ->and(SharedProductCategories::migrationCompleted($family->id))->toBeFalse();
});

it('migrates a populated invite.11 family from modules:migrate without remapping household later', function () {
    [$family] = p1Family();
    p1Invite11Categories($family->id);
    InventoryItem::create(['name' => 'Tape', 'quantity' => 1, 'unit' => 'pieces', 'category' => 'household']);
    InventoryItem::create(['name' => 'Juice', 'quantity' => 1, 'unit' => 'L', 'category' => 'drinks']);

    test()->artisan('modules:migrate')->assertExitCode(0);
    expect(InventoryItem::where('name', 'Tape')->value('category'))->toBe('supplies')
        ->and(InventoryItem::where('name', 'Juice')->value('category'))->toBe('beverages')
        ->and(SharedProductCategories::migrationCompleted($family->id))->toBeTrue();

    test()->artisan('modules:migrate')->assertExitCode(0);
    SharedProductCategories::ensure($family->id);
    expect(InventoryItem::where('name', 'Tape')->value('category'))->toBe('supplies')
        ->and(InventoryCategory::resolve('household', 'canonical'))->toBe('household');
});

it('keeps MCP drinks aliases and rejects an ambiguous household write', function () {
    [$family, $user] = p1Family();
    p1Invite11Categories($family->id);
    SharedProductCategories::migrateFamily($family->id);
    $token = mcpConnect($user, $family->id, ['inventory' => 'write'])['access_token'];

    [$err, $added] = mcpTool($token, 'inventory_add_item', [
        'name' => 'Juice',
        'unit' => 'L',
        'quantity' => '1',
        'category' => 'drinks',
    ]);
    expect($err)->toBeFalse()->and($added['category'])->toBe('beverages');

    [$err] = mcpTool($token, 'inventory_add_item', [
        'name' => 'Tape',
        'unit' => 'pieces',
        'quantity' => '1',
        'category' => 'household',
    ]);
    expect($err)->toBeTrue();

    [$err, $legacy] = mcpTool($token, 'inventory_add_item', [
        'name' => 'Tape legacy',
        'unit' => 'pieces',
        'quantity' => '1',
        'category' => 'household',
        'category_contract' => 'legacy',
    ]);
    expect($err)->toBeFalse()->and($legacy['category'])->toBe('supplies');

    [$err, $canonical] = mcpTool($token, 'inventory_add_item', [
        'name' => 'Bleach',
        'unit' => 'bottles',
        'quantity' => '1',
        'category' => 'household',
        'category_contract' => 'canonical',
    ]);
    expect($err)->toBeFalse()->and($canonical['category'])->toBe('household');

    [$err, $updated] = mcpTool($token, 'inventory_update_item', [
        'item_id' => $canonical['id'],
        'notes' => 'under the sink',
    ]);
    expect($err)->toBeFalse()->and($updated['category'])->toBe('household');
});
