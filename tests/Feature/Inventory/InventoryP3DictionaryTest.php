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

function inventoryP3Family(): array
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

it('shows the family dictionary and lets an admin edit or forget a remembered category', function () {
    [, $owner] = inventoryP3Family();
    $list = ShoppingList::create(['name' => 'Weekly', 'created_by' => $owner->id]);
    actingAs($owner)->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Marchew',
        'department' => 'produce',
    ])->assertRedirect();
    $historical = ShoppingItem::query()->where('name', 'Marchew')->firstOrFail();

    actingAs($owner)->get('/m/shopping/dictionary')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('shopping/dictionary')
            ->where('canManage', true)
            ->has('entries', 1)
            ->where('entries.0.display_name', 'Marchew')
            ->where('entries.0.category', 'produce'));

    actingAs($owner)->patch('/m/shopping/dictionary', [
        'name' => 'Marchew',
        'category' => 'dairy',
    ])->assertRedirect();

    expect(InventoryProductMemory::query()->where('name_key', 'marchew')->value('category'))->toBe('dairy')
        ->and($historical->fresh()->department)->toBe('produce');

    actingAs($owner)->getJson('/m/shopping/product-suggestions?q=Marchew')
        ->assertOk()
        ->assertJsonPath('match.category', 'dairy');

    actingAs($owner)->delete('/m/shopping/dictionary', ['name' => 'Marchew'])->assertRedirect();
    expect(InventoryProductMemory::query()->where('name_key', 'marchew')->exists())->toBeFalse()
        ->and($historical->fresh()->department)->toBe('produce');
});

it('keeps dictionary management admin-only and hides private or inventory-only names', function () {
    [$family, $owner, $member, $teen] = inventoryP3Family();
    actingAs($owner)->post('/m/inventory/products', [
        'name' => 'Sekretny olej',
        'category' => 'pantry',
        'category_contract' => 'canonical',
        'stock_unit' => 'pieces',
        'quantity' => '1',
    ])->assertRedirect();

    $private = ShoppingList::create(['name' => 'Private', 'created_by' => $owner->id]);
    $private->setVisibility('private');
    $private->items()->create(['name' => 'Tylko ja', 'department' => 'sweets', 'created_by' => $owner->id]);
    ProductCategoryMemory::confirm('Tylko ja', 'sweets', null, false, $owner);

    actingAs($member)->withSession(['active_family_id' => $family->id])
        ->get('/m/shopping/dictionary')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('canManage', false)
            ->where('entries', fn ($entries) => collect($entries)->pluck('display_name')->doesntContain('Tylko ja')));

    actingAs($member)->withSession(['active_family_id' => $family->id])
        ->patch('/m/shopping/dictionary', ['name' => 'Sekretny olej', 'category' => 'dairy'])
        ->assertForbidden();

    actingAs($teen)->withSession(['active_family_id' => $family->id])
        ->get('/m/shopping/dictionary')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('canManage', false)
            ->where('entries', fn ($entries) => collect($entries)->pluck('display_name')->doesntContain('Sekretny olej')));

    actingAs($teen)->withSession(['active_family_id' => $family->id])
        ->get('/m/inventory/products/suggestions?q=Sekretny')
        ->assertNotFound();

    $otherOwner = User::factory()->create();
    $other = Family::factory()->create(['owner_id' => $otherOwner->id]);
    $other->members()->attach($otherOwner, ['role' => 'admin']);
    CurrentFamily::set($other->id);
    session(['active_family_id' => $other->id]);
    app(ModuleRegistry::class)->enable('inventory', $other->id);
    app(ModuleRegistry::class)->enable('shopping', $other->id);
    InventoryLocation::ensureDefaults($other->id);
    actingAs($otherOwner)->withSession(['active_family_id' => $other->id])
        ->get('/m/shopping/dictionary')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('entries', 0));
});

it('refuses an archived dictionary category and leaves the catalog product unchanged', function () {
    [$family, $owner] = inventoryP3Family();
    actingAs($owner)->post('/m/inventory/products', [
        'name' => 'Marchew',
        'category' => 'produce',
        'category_contract' => 'canonical',
        'stock_unit' => 'pieces',
        'quantity' => '1',
    ])->assertRedirect();
    $product = InventoryProduct::query()->where('name', 'Marchew')->firstOrFail();
    $dept = DepartmentCatalog::provision($family->id, 'Spiżarnia specjalna', 'package', true);

    actingAs($owner)->patch('/m/shopping/dictionary', [
        'name' => 'Marchew',
        'category' => $dept->slug,
    ])->assertRedirect();
    expect($product->fresh()->category)->toBe('produce')
        ->and(InventoryProductMemory::query()->where('name_key', 'marchew')->value('category'))->toBe($dept->slug);

    DepartmentCatalog::archive($dept->fresh());
    actingAs($owner)->patch('/m/shopping/dictionary', [
        'name' => 'Marchew',
        'category' => $dept->slug,
    ])->assertSessionHasErrors('category');
});
