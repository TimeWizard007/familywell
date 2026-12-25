<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Modules\Inventory\InventoryItem;

use function Pest\Laravel\actingAs;

function inventoryUxFamily(int $members = 1): array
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

it('passes manage permission to the inventory overview', function () {
    [, $users] = inventoryUxFamily(2);
    InventoryItem::create([
        'name' => 'Rice',
        'quantity' => 2,
        'unit' => 'pieces',
        'category' => 'produce',
        'location' => 'pantry',
        'min_quantity' => 0,
        'auto_replenish' => true,
    ]);

    actingAs($users[0])->get('/m/inventory')->assertOk()->assertInertia(
        fn ($page) => $page->component('inventory/overview')->where('canManage', true)->etc()
    );
    actingAs($users[1])->get('/m/inventory')->assertOk()->assertInertia(
        fn ($page) => $page->component('inventory/overview')->where('canManage', false)->etc()
    );
    actingAs($users[0])->get('/m/inventory/movements')->assertOk()->assertInertia(
        fn ($page) => $page->component('inventory/movements')->has('movements.0.unit')->etc()
    );
});

it('keeps inventory hidden from teens and isolated from other families', function () {
    [$family, $users] = inventoryUxFamily();
    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);

    $other = User::factory()->create();
    $otherFamily = Family::factory()->create(['owner_id' => $other->id]);
    $otherFamily->members()->attach($other, ['role' => 'admin']);
    app(ModuleRegistry::class)->enable('inventory', $otherFamily->id);

    actingAs($teen)->withSession(['active_family_id' => $family->id])->get('/m/inventory')->assertNotFound();
    actingAs($teen)->withSession(['active_family_id' => $family->id])->get('/m/inventory/products')->assertNotFound();
    actingAs($teen)->withSession(['active_family_id' => $family->id])->post('/m/inventory/products', ['name' => 'Soap', 'stock_unit' => 'pieces'])->assertNotFound();

    CurrentFamily::set($otherFamily->id);
    session(['active_family_id' => $otherFamily->id]);
    $foreign = InventoryItem::create([
        'name' => 'Secret',
        'quantity' => 1,
        'unit' => 'pieces',
        'category' => 'produce',
        'location' => 'pantry',
        'min_quantity' => 0,
        'auto_replenish' => true,
    ]);

    actingAs($users[0])->withSession(['active_family_id' => $family->id])
        ->get("/m/inventory/items/{$foreign->id}")
        ->assertNotFound();
});

it('keeps warehouse and location creation admin-only', function () {
    [, $users] = inventoryUxFamily(2);

    actingAs($users[1])->post('/m/inventory/warehouses', ['name' => 'Garage'])->assertForbidden();
    actingAs($users[1])->post('/m/inventory/locations', ['name' => 'Attic'])->assertForbidden();
    actingAs($users[1])->get('/m/inventory/warehouses?new=1')->assertOk();
    actingAs($users[1])->get('/m/inventory/locations?new=1')->assertOk();
    actingAs($users[0])->get('/m/inventory/warehouses?new=1')->assertOk()->assertInertia(
        fn ($page) => $page->component('inventory/warehouses')->where('canManage', true)
    );
});

it('localises inventory destinations and units in every locale', function () {
    foreach (array_keys(Translations::LOCALES) as $locale) {
        foreach ([
            'view_products', 'assets_title', 'view_warehouses', 'view_locations', 'view_movements',
            'warranties_title', 'maintenance_title', 'labels_title', 'settings', 'nav_label',
            'add_product', 'register_asset', 'add_warehouse', 'add_location', 'unit_pieces',
        ] as $key) {
            expect(Translations::get('inventory.'.$key, $locale))->not->toBe('inventory.'.$key);
        }
        expect(Translations::get('inventory.view_movements', $locale))
            ->not->toBe('Movements')
            ->not->toBe('Ruchy');
    }

    expect(Translations::get('inventory.view_movements', 'pl'))->toBe('Historia operacji')
        ->and(Translations::get('inventory.overview_locations', 'pl'))->toBe('Lokalizacje')
        ->and(Translations::get('inventory.maintenance_title', 'pl'))->toBe('Serwis i konserwacja')
        ->and(Translations::get('inventory.unit_pieces', 'pl'))->toBe('szt.')
        ->and(Translations::get('inventory.unit_pieces', 'fr'))->toBe('pce')
        ->and(Translations::get('shopping.unit_pcs_short', 'fr'))->toBe('pce')
        ->and(Translations::get('shopping.unit_pcs', 'fr'))->toBe('Pièces')
        ->and(Translations::get('inventory.assets_title', 'de'))->toBe('Besitz')
        ->and(Translations::get('inventory.assets_title', 'de'))->not->toBe('Vermögen');
});
