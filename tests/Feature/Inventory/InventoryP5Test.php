<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Facades\File;
use Modules\Inventory\InventoryCategory;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryUnit;
use Modules\Shopping\SharedProductCategories;

use function Pest\Laravel\actingAs;

function inventoryP5LocaleFamily(int $members = 1): array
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
    InventoryCategory::ensureDefaults($family->id);

    return [$family, $users];
}

it('lets an admin create a product category from the catalog form and keeps members blocked', function () {
    [, $users] = inventoryP5LocaleFamily(2);

    actingAs($users[0])->get('/m/inventory/products')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('inventory/products')->where('canManage', true));

    actingAs($users[1])->get('/m/inventory/products')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('inventory/products')->where('canManage', false));

    actingAs($users[0])->post('/m/inventory/categories', ['name' => 'Camping'])->assertRedirect();
    $created = InventoryCategory::where('name', 'Camping')->firstOrFail();
    expect($created->is_default)->toBeFalse();

    actingAs($users[0])->post('/m/inventory/products', [
        'name' => 'Headlamp',
        'quantity' => '1',
        'stock_unit' => 'pieces',
        'category' => $created->key,
        'category_contract' => 'canonical',
    ])->assertRedirect();

    actingAs($users[0])->post('/m/inventory/categories', ['name' => 'Camping'])->assertSessionHasErrors('name');
    actingAs($users[1])->post('/m/inventory/categories', ['name' => 'Member aisle'])->assertForbidden();
    expect(InventoryCategory::where('name', 'Member aisle')->exists())->toBeFalse();
});

it('keeps viewport stress-test category names out of builtins, seeders and fresh defaults', function () {
    $names = collect(SharedProductCategories::BUILTINS)->pluck(1)->all();
    expect($names)->not->toContain('Dział 0 z bardzo długą nazwą')
        ->and($names)->not->toContain('Dział 1 z bardzo długą nazwą')
        ->and($names)->not->toContain('Dział 2 z bardzo długą nazwą')
        ->and($names)->not->toContain('Dział 3 z bardzo długą nazwą')
        ->and(count(SharedProductCategories::BUILTINS))->toBe(37);

    $seeder = File::get(database_path('seeders/DemoSeeder.php'));
    expect($seeder)->not->toContain('Dział 0 z bardzo długą nazwą')
        ->and($seeder)->not->toContain('z bardzo długą nazwą');

    [, $users] = inventoryP5LocaleFamily();
    actingAs($users[0])->get('/m/inventory/categories')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('inventory/categories'));

    expect(InventoryCategory::query()->where('name', 'like', 'Dział % z bardzo długą nazwą')->exists())->toBeFalse()
        ->and(InventoryCategory::query()->where('is_default', true)->count())->toBe(37);
});

it('localises default location crumbs and warehouse labels in Polish copy', function () {
    $pl = json_decode(File::get(lang_path('pl/inventory.json')), true, 512, JSON_THROW_ON_ERROR);
    expect($pl['warehouse_home'])->toBe('Dom')
        ->and($pl['location_kitchen'])->toBe('Kuchnia')
        ->and($pl['location_fridge'])->toBe('Lodówka')
        ->and($pl['location_office'])->toBe('Gabinet')
        ->and($pl['add_category'])->toBe('Dodaj kategorię');
});
