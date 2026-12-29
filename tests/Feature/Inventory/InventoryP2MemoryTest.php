<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryProductMemory;
use Modules\Inventory\ProductCategoryMemory;
use Modules\Shopping\DepartmentCatalog;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

use function Pest\Laravel\actingAs;

function inventoryP2Family(): array
{
    $owner = User::factory()->create(['locale' => 'en']);
    $member = User::factory()->create(['locale' => 'en']);
    $teen = User::factory()->create(['locale' => 'en']);
    $family = Family::factory()->create(['owner_id' => $owner->id, 'timezone' => 'Europe/Warsaw']);
    $family->members()->attach($owner, ['role' => 'admin']);
    $family->members()->attach($member, ['role' => 'member']);
    $family->members()->attach($teen, ['role' => 'teen']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    InventoryLocation::ensureDefaults($family->id);
    DepartmentCatalog::ensureBuiltins($family->id);

    return [$family, $owner, $member, $teen];
}

it('normalizes case and whitespace, keeps diacritics, and does not merge plurals', function () {
    expect(ProductCategoryMemory::nameKey('  Marchew  '))->toBe('marchew')
        ->and(ProductCategoryMemory::nameKey("Żółć\tSer"))->toBe('żółć ser')
        ->and(ProductCategoryMemory::nameKey('Marchew'))->not->toBe(ProductCategoryMemory::nameKey('Marchewki'))
        ->and(ProductCategoryMemory::nameKey('Marchew '))->toBe('marchew');
});

it('remembers the first confirmed category and suggests it later', function () {
    [, $owner] = inventoryP2Family();
    actingAs($owner)->withSession(['active_family_id' => $owner->families()->first()->id]);
    $list = ShoppingList::create(['name' => 'Weekly', 'created_by' => $owner->id]);

    actingAs($owner)->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Marchew',
        'department' => 'produce',
        'quantity_mode' => 'structured',
        'quantity_amount' => '1',
        'quantity_unit' => 'pcs',
    ])->assertRedirect();

    expect(InventoryProductMemory::query()->where('name_key', 'marchew')->value('category'))->toBe('produce');

    actingAs($owner)->getJson('/m/shopping/product-suggestions?q=mar')
        ->assertOk()
        ->assertJsonFragment(['name' => 'Marchew', 'category' => 'produce']);

    actingAs($owner)->post("/m/shopping/lists/{$list->id}/items", [
        'name' => '  MARCHEW ',
        'department' => 'other',
        'add_anyway' => true,
        'quantity_mode' => 'structured',
        'quantity_amount' => '2',
        'quantity_unit' => 'pcs',
    ])->assertRedirect();

    $later = ShoppingItem::query()->where('name', 'MARCHEW')->first()
        ?? ShoppingItem::query()->orderByDesc('id')->first();
    expect($later->department)->toBe('produce');
});

it('keeps a manual override from rewriting the remembered category unless asked', function () {
    [, $owner] = inventoryP2Family();
    $list = ShoppingList::create(['name' => 'Weekly', 'created_by' => $owner->id]);
    actingAs($owner)->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Cukinia',
        'department' => 'produce',
    ])->assertRedirect();
    $historical = ShoppingItem::query()->where('name', 'Cukinia')->firstOrFail();

    actingAs($owner)->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Cukinia',
        'department' => 'pantry',
        'add_anyway' => true,
    ])->assertRedirect();

    expect(InventoryProductMemory::query()->where('name_key', 'cukinia')->value('category'))->toBe('produce')
        ->and($historical->fresh()->department)->toBe('produce');

    actingAs($owner)->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Cukinia',
        'department' => 'dairy',
        'add_anyway' => true,
        'update_remembered_category' => true,
    ])->assertRedirect();

    expect(InventoryProductMemory::query()->where('name_key', 'cukinia')->value('category'))->toBe('dairy')
        ->and($historical->fresh()->department)->toBe('produce');
});

it('suggests catalog products, blocks duplicate catalog names and keeps shopping consistent', function () {
    [, $owner] = inventoryP2Family();
    actingAs($owner)->post('/m/inventory/products', [
        'name' => 'Marchew',
        'category' => 'produce',
        'category_contract' => 'canonical',
        'stock_unit' => 'pieces',
        'quantity' => '1',
    ])->assertRedirect();

    $product = InventoryProduct::query()->where('name', 'Marchew')->firstOrFail();
    expect(InventoryProductMemory::query()->where('name_key', 'marchew')->value('category'))->toBe('produce');

    actingAs($owner)->getJson('/m/inventory/products/suggestions?q=Mar')
        ->assertOk()
        ->assertJsonFragment(['name' => 'Marchew', 'category' => 'produce', 'inventoryProductId' => $product->id]);

    actingAs($owner)->post('/m/inventory/products', [
        'name' => '  marchew ',
        'category' => 'pantry',
        'category_contract' => 'canonical',
        'stock_unit' => 'pieces',
        'quantity' => '1',
    ])->assertSessionHasErrors('name');
    expect(InventoryProduct::query()->where('name_key', 'marchew')->count())->toBe(1);

    $list = ShoppingList::create(['name' => 'Weekly', 'created_by' => $owner->id]);
    actingAs($owner)->getJson('/m/shopping/product-suggestions?q=marchew')
        ->assertOk()
        ->assertJsonPath('match.category', 'produce')
        ->assertJsonPath('match.inventoryProductId', $product->id);

    actingAs($owner)->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Marchew',
        'department' => 'other',
        'inventory_product_id' => $product->id,
    ])->assertRedirect();
    expect(ShoppingItem::query()->where('name', 'Marchew')->value('department'))->toBe('produce');

    actingAs($owner)->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Marchew',
        'department' => 'dairy',
        'add_anyway' => true,
        'update_remembered_category' => true,
    ])->assertRedirect();
    expect(InventoryProductMemory::query()->where('name_key', 'marchew')->value('category'))->toBe('dairy')
        ->and($product->fresh()->category)->toBe('produce');
});

it('keeps remembered categories across a rename and skips archived categories', function () {
    [$family, $owner] = inventoryP2Family();
    $dept = DepartmentCatalog::provision($family->id, 'Spiżarnia specjalna', 'package', true);
    $slug = $dept->slug;
    actingAs($owner)->post('/m/inventory/products', [
        'name' => 'Kasza gryczana',
        'category' => $slug,
        'category_contract' => 'canonical',
        'stock_unit' => 'pieces',
        'quantity' => '1',
    ])->assertRedirect();

    $dept->renameTo('Spiżarnia rodzinna');
    actingAs($owner)->getJson('/m/inventory/products/suggestions?q='.urlencode('Kasza gryczana'))
        ->assertOk()
        ->assertJsonPath('match.category', $slug)
        ->assertJsonPath('match.categoryLabel', 'Spiżarnia rodzinna');

    DepartmentCatalog::archive($dept->fresh());
    actingAs($owner)->getJson('/m/inventory/products/suggestions?q='.urlencode('Kasza gryczana'))
        ->assertOk()
        ->assertJsonPath('match.category', null);
});

it('does not leak other families, private lists, inventory ids or teen inventory routes', function () {
    [$family, $owner, $member, $teen] = inventoryP2Family();
    actingAs($owner)->post('/m/inventory/products', [
        'name' => 'Sekretny olej',
        'category' => 'pantry',
        'category_contract' => 'canonical',
        'stock_unit' => 'pieces',
        'quantity' => '1',
        'notes' => 'hidden stock note',
    ])->assertRedirect();

    $private = ShoppingList::create(['name' => 'Private', 'created_by' => $owner->id]);
    $private->setVisibility('private');
    $private->items()->create(['name' => 'Tylko ja', 'department' => 'sweets', 'created_by' => $owner->id]);

    actingAs($member)->withSession(['active_family_id' => $family->id])
        ->getJson('/m/shopping/product-suggestions?q=Tylko')
        ->assertOk()
        ->assertJsonMissing(['name' => 'Tylko ja']);

    actingAs($teen)->withSession(['active_family_id' => $family->id])
        ->get('/m/inventory/products/suggestions?q=Sekretny')
        ->assertNotFound();

    $teenJson = actingAs($teen)->withSession(['active_family_id' => $family->id])
        ->getJson('/m/shopping/product-suggestions?q=Sekretny')
        ->assertOk()
        ->json();
    expect(collect($teenJson['items'])->pluck('name'))->not->toContain('Sekretny olej')
        ->and($teenJson['match']['inventoryProductId'] ?? null)->toBeNull()
        ->and(json_encode($teenJson))->not->toContain('hidden stock note');

    $otherOwner = User::factory()->create();
    $other = Family::factory()->create(['owner_id' => $otherOwner->id]);
    $other->members()->attach($otherOwner, ['role' => 'admin']);
    CurrentFamily::set($other->id);
    session(['active_family_id' => $other->id]);
    app(ModuleRegistry::class)->enable('inventory', $other->id);
    app(ModuleRegistry::class)->enable('shopping', $other->id);
    InventoryLocation::ensureDefaults($other->id);
    actingAs($otherOwner)->withSession(['active_family_id' => $other->id])
        ->getJson('/m/shopping/product-suggestions?q=Marchew')
        ->assertOk()
        ->assertJsonPath('items', [])
        ->assertJsonPath('match', null);
});
