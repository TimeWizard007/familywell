<?php

use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Modules\Shopping\AisleGuesser;
use Modules\Shopping\DepartmentCatalog;
use Modules\Shopping\Quantity;
use Modules\Shopping\SharedProductCategories;
use Modules\Shopping\ShoppingAisle;
use Modules\Shopping\ShoppingDepartment;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;
use Modules\Shopping\ShoppingShopDepartment;
use Modules\Shopping\StoreTemplates;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/helpers.php';

it('keeps a department inside its family', function () {
    [$family, $users] = shoppingFamily(1);
    $created = actingAs($users[0])->postJson('/m/shopping/departments', [
        'name' => 'Owoce',
        'icon' => 'apple',
    ])->assertOk();

    [$otherFamily] = shoppingFamily(1);
    expect(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $otherFamily->id)->where('slug', $created->json('slug'))->exists())->toBeFalse();

    [, $others] = shoppingFamily(1);
    actingAs($others[0])->patchJson('/m/shopping/departments/'.$created->json('id'), ['name' => 'Warzywa'])->assertNotFound();
    expect(ShoppingDepartment::withoutGlobalScopes()->find($created->json('id'))->name)->toBe('Owoce');
});

it('rejects a second department with the same name, including unicode case', function () {
    [, $users] = shoppingFamily(1);
    actingAs($users[0])->postJson('/m/shopping/departments', ['name' => 'Źdźbła', 'icon' => 'leaf'])->assertOk();
    actingAs($users[0])->postJson('/m/shopping/departments', ['name' => '  ŹDŹBŁA  ', 'icon' => 'leaf'])
        ->assertStatus(422)
        ->assertJsonPath('errors.name.0', Translations::get('shopping.department_exists'));
    expect(ShoppingDepartment::withoutGlobalScopes()->where('name_key', 'źdźbła')->count())->toBe(1);
});

it('reuses the department that won a concurrent create', function () {
    [$family, $users] = shoppingFamily(1);
    $inserted = false;
    // Insert the winner after the initial name lookup and before the unique insert,
    // so the later PostgreSQL savepoint rollback cannot undo the winning row.
    DB::listen(function ($query) use (&$inserted, $family) {
        if ($inserted) {
            return;
        }
        $sql = strtolower($query->sql);
        if (! str_contains($sql, 'shopping_departments') || ! str_contains($sql, 'name_key')) {
            return;
        }
        if (! in_array('źdźbła', $query->bindings, true)) {
            return;
        }
        $inserted = true;
        ShoppingDepartment::withoutEvents(function () use ($family) {
            $winner = new ShoppingDepartment([
                'slug' => 'winner',
                'name' => 'Źdźbła',
                'name_key' => 'źdźbła',
                'icon' => 'leaf',
                'position' => 40,
            ]);
            $winner->family_id = $family->id;
            $winner->save();
        });
    });

    actingAs($users[0])->postJson('/m/shopping/departments', ['name' => 'Źdźbła', 'icon' => 'basket'])->assertStatus(422);
    expect(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('name_key', 'źdźbła')->count())->toBe(1);

    $reused = DepartmentCatalog::provision($family->id, 'Źdźbła', 'basket', true);
    expect($reused->slug)->toBe('winner');

    expect(function () use ($family) {
        $dup = new ShoppingDepartment(['slug' => 'another', 'name' => 'Źdźbła', 'name_key' => 'źdźbła', 'icon' => 'leaf', 'position' => 41]);
        $dup->family_id = $family->id;
        $dup->save();
    })->toThrow(UniqueConstraintViolationException::class);
});

it('keeps the slug when a department is renamed, archived, and restored', function () {
    [$family, $users] = shoppingFamily(1);
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week', 'store' => 'Lidl'])->assertRedirect();
    $list = ShoppingList::withoutGlobalScopes()->first();
    $created = actingAs($users[0])->postJson("/m/shopping/lists/{$list->id}/aisles", [
        'name' => 'Napoje gazowane',
        'icon' => 'cup-soda',
    ])->assertOk();
    $slug = collect($created->json('aisles'))->firstWhere('name', 'Napoje gazowane')['slug'];
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Cola',
        'quantity' => '3 zgrzewki',
        'department' => $slug,
    ])->assertRedirect();

    $dept = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', $slug)->first();
    actingAs($users[0])->patchJson("/m/shopping/departments/{$dept->id}", ['name' => 'Napoje'])->assertOk();
    expect($dept->fresh()->slug)->toBe($slug)
        ->and($dept->fresh()->name)->toBe('Napoje')
        ->and(ShoppingItem::withoutGlobalScopes()->where('name', 'Cola')->value('department'))->toBe($slug)
        ->and(ShoppingAisle::withoutGlobalScopes()->where('slug', $slug)->value('name'))->toBe('Napoje');

    actingAs($users[0])->patchJson("/m/shopping/departments/{$dept->id}", ['archived' => true])->assertOk();
    expect($dept->fresh()->archived_at)->not->toBeNull();
    $resolved = collect(ShoppingAisle::resolve('Lidl', $family->id))->firstWhere('slug', $slug);
    expect($resolved['archived'])->toBeTrue();
    actingAs($users[0])->postJson('/m/shopping/departments', ['name' => 'Napoje', 'icon' => 'cup-soda'])->assertStatus(422);

    actingAs($users[0])->patchJson("/m/shopping/departments/{$dept->id}", ['archived' => false])->assertOk();
    expect($dept->fresh()->archived_at)->toBeNull()->and($dept->fresh()->slug)->toBe($slug);
    expect(ShoppingItem::withoutGlobalScopes()->where('name', 'Cola')->value('quantity'))->toBe('3 zgrzewki');
});

it('does not rename, archive, or remove Other', function () {
    [$family, $users] = shoppingFamily(1);
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week', 'store' => 'Lidl'])->assertRedirect();
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->postJson("/m/shopping/lists/{$list->id}/aisles/ensure")->assertOk();
    $other = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'other')->first();
    actingAs($users[0])->patchJson("/m/shopping/departments/{$other->id}", ['name' => 'Różne'])->assertStatus(422);
    actingAs($users[0])->patchJson("/m/shopping/departments/{$other->id}", ['archived' => true])->assertStatus(422);
    actingAs($users[0])->patchJson("/m/shopping/departments/{$other->id}", ['icon' => 'star'])->assertStatus(422);
    $aisle = ShoppingAisle::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'other')->first();
    actingAs($users[0])->deleteJson("/m/shopping/aisles/{$aisle->id}")->assertStatus(422);
    expect($other->fresh()->name)->toBe('Other')
        ->and($other->fresh()->icon)->toBe('basket')
        ->and($other->fresh()->archived_at)->toBeNull()
        ->and(ShoppingAisle::withoutGlobalScopes()->whereKey($aisle->id)->exists())->toBeTrue();
});

it('lets two shops order the same departments differently', function () {
    [$family, $users] = shoppingFamily(1);
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'A', 'store' => 'Lidl'])->assertRedirect();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'B', 'store' => 'Kaufland'])->assertRedirect();
    $lists = ShoppingList::withoutGlobalScopes()->orderBy('id')->get();
    actingAs($users[0])->postJson("/m/shopping/lists/{$lists[0]->id}/aisles/ensure")->assertOk();
    actingAs($users[0])->postJson("/m/shopping/lists/{$lists[1]->id}/aisles/ensure")->assertOk();

    $before = ShoppingAisle::withoutGlobalScopes()->where('store', 'Kaufland')->orderBy('position')->pluck('slug')->all();
    $reversed = array_reverse($before);
    actingAs($users[0])->postJson("/m/shopping/lists/{$lists[0]->id}/aisles/reorder", ['slugs' => $reversed])->assertOk();

    expect(ShoppingAisle::withoutGlobalScopes()->where('store', 'Lidl')->orderBy('position')->pluck('slug')->all())->toBe($reversed)
        ->and(ShoppingAisle::withoutGlobalScopes()->where('store', 'Kaufland')->orderBy('position')->pluck('slug')->all())->toBe($before);
    expect(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'produce')->count())->toBe(1);
    expect(ShoppingShopDepartment::withoutGlobalScopes()->where('store', 'Lidl')->orderBy('position')->pluck('department_slug')->all())->toBe($reversed)
        ->and(ShoppingShopDepartment::withoutGlobalScopes()->where('store', 'Kaufland')->orderBy('position')->pluck('department_slug')->all())->toBe($before);
});

it('links exact legacy aisles and keeps conflicting ones apart without moving items', function () {
    [$family, $users] = shoppingFamily(1);
    CurrentFamily::set($family->id);
    $lidl = ShoppingList::create(['name' => 'Lidl', 'store' => 'Lidl', 'created_by' => $users[0]->id]);
    $kaufland = ShoppingList::create(['name' => 'Kaufland', 'store' => 'Kaufland', 'created_by' => $users[0]->id]);
    $loose = ShoppingList::create(['name' => 'Loose', 'store' => null, 'created_by' => $users[0]->id]);
    $now = now();
    DB::table('shopping_aisles')->insert([
        ['family_id' => $family->id, 'store' => 'Lidl', 'slug' => 'produce', 'name' => 'Produce', 'icon' => 'carrot', 'position' => 0, 'created_at' => $now, 'updated_at' => $now],
        ['family_id' => $family->id, 'store' => 'Lidl', 'slug' => 'snacks', 'name' => 'Przekąski', 'icon' => 'cookie', 'position' => 1, 'created_at' => $now, 'updated_at' => $now],
        ['family_id' => $family->id, 'store' => 'Kaufland', 'slug' => 'produce', 'name' => 'Warzywa', 'icon' => 'carrot', 'position' => 0, 'created_at' => $now, 'updated_at' => $now],
        ['family_id' => $family->id, 'store' => 'Kaufland', 'slug' => 'snacks', 'name' => 'Przekąski', 'icon' => 'cookie', 'position' => 1, 'created_at' => $now, 'updated_at' => $now],
        ['family_id' => $family->id, 'store' => 'Kaufland', 'slug' => 'other', 'name' => 'Inne', 'icon' => 'basket', 'position' => 2, 'created_at' => $now, 'updated_at' => $now],
    ]);
    $apples = $lidl->items()->create(['name' => 'Jabłka', 'quantity' => '1,5 kg', 'department' => 'produce', 'created_by' => $users[0]->id]);
    $greens = $kaufland->items()->create(['name' => 'Sałata', 'quantity' => '1', 'department' => 'produce', 'store' => 'Kaufland', 'alt_stores' => ['Lidl'], 'created_by' => $users[0]->id]);
    $mystery = $loose->items()->create(['name' => 'Coś', 'quantity' => 'a few', 'department' => 'mystery', 'created_by' => $users[0]->id]);
    $before = ShoppingItem::withoutGlobalScopes()->orderBy('id')->get(['id', 'name', 'quantity', 'department'])->map->only(['id', 'name', 'quantity', 'department'])->all();

    DepartmentCatalog::importExisting();

    expect(ShoppingItem::withoutGlobalScopes()->orderBy('id')->get(['id', 'name', 'quantity', 'department'])->map->only(['id', 'name', 'quantity', 'department'])->all())->toBe($before);
    expect(ShoppingAisle::withoutGlobalScopes()->where('store', 'Lidl')->where('slug', 'produce')->value('catalog_slug'))->toBe('produce')
        ->and(ShoppingAisle::withoutGlobalScopes()->where('store', 'Kaufland')->where('slug', 'produce')->value('catalog_slug'))->not->toBe('produce')
        ->and(ShoppingAisle::withoutGlobalScopes()->where('store', 'Kaufland')->where('slug', 'produce')->value('slug'))->toBe('produce')
        ->and(ShoppingAisle::withoutGlobalScopes()->where('store', 'Kaufland')->where('slug', 'produce')->value('name'))->toBe('Warzywa');
    expect(ShoppingAisle::withoutGlobalScopes()->where('slug', 'snacks')->pluck('catalog_slug')->unique()->all())->toBe(['snacks']);
    expect(ShoppingAisle::withoutGlobalScopes()->where('store', 'Kaufland')->where('slug', 'other')->value('catalog_slug'))->toBe('other')
        ->and(ShoppingAisle::withoutGlobalScopes()->where('store', 'Kaufland')->where('slug', 'other')->value('name'))->toBe('Inne');
    expect(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'other')->count())->toBe(1);
    expect(collect(ShoppingAisle::resolve(null, $family->id))->pluck('slug'))->toContain('produce', 'other')
        ->and($mystery->fresh()->department)->toBe('mystery')
        ->and($apples->fresh()->department)->toBe('produce')
        ->and($greens->fresh()->department)->toBe('produce');
    expect(collect(ShoppingAisle::resolve('Lidl', $family->id))->pluck('slug'))->toContain('snacks')
        ->and(collect(ShoppingAisle::resolve('Kaufland', $family->id))->pluck('slug'))->not->toContain('mystery');
});

it('copies the department when a list is duplicated and keeps an unknown slug', function () {
    [, $users] = shoppingFamily(1);
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week'])->assertRedirect();
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Cola',
        'quantity' => '3 zgrzewki',
        'department' => 'napoje-gazowane',
    ])->assertRedirect();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/duplicate")->assertRedirect();
    expect(ShoppingItem::withoutGlobalScopes()->where('department', 'napoje-gazowane')->count())->toBe(2)
        ->and(ShoppingItem::withoutGlobalScopes()->where('name', 'Cola')->pluck('quantity')->unique()->all())->toBe(['3 zgrzewki']);
});

it('keeps the aisle string for the api and mcp', function () {
    [$family, $users] = mcpFamily(['shopping'], 1);
    $token = mcpConnect($users[0], $family->id, ['shopping' => 'write'])['access_token'];
    CurrentFamily::set($family->id);
    session(['active_family_id' => $family->id]);
    $list = ShoppingList::create(['name' => 'Week', 'store' => 'Lidl', 'created_by' => $users[0]->id]);
    $item = $list->items()->create(['name' => 'Milk', 'quantity' => '1 l', 'department' => 'dairy', 'created_by' => $users[0]->id]);

    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", ['note' => 'cold'])->assertRedirect();
    expect($item->fresh()->department)->toBe('dairy')->and($item->fresh()->note)->toBe('cold');

    [$err, $noted] = mcpTool($token, 'shopping_update_item', ['item_id' => $item->id, 'note' => 'colder']);
    expect($err)->toBeFalse()->and($noted['aisle'])->toBe('dairy')->and($noted['note'])->toBe('colder');
    [, $got] = mcpTool($token, 'shopping_get_list', ['list_id' => $list->id]);
    expect(collect($got['items'])->firstWhere('id', $item->id)['aisle'])->toBe('dairy');
});

it('does not offer an archived department to automatic sorting', function () {
    config(['services.typesafe.key' => 'test-key']);
    [$family, $users] = shoppingFamily(1);
    CurrentFamily::set($family->id);
    DepartmentCatalog::ensureBuiltins($family->id);
    ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'dairy')->first()->archive();
    $list = ShoppingList::create(['name' => 'Week', 'store' => 'Metro', 'created_by' => $users[0]->id]);
    $item = $list->items()->create(['name' => 'Milk', 'department' => 'other', 'created_by' => $users[0]->id]);
    Http::fake(['api.typesafe.ai/*' => Http::response(['answers' => [
        "item_{$item->id}" => ['type' => 'choice', 'choice' => 'dairy', 'probabilities' => [], 'confidence' => 0.9],
    ]])]);

    AisleGuesser::flush();

    Http::assertSent(fn ($req) => ! isset($req->data()['questions']["item_{$item->id}"]['criteria']['dairy']));
    expect($item->fresh()->department)->toBe('other');
});

it('drops the catalog on rollback and leaves item departments in place', function () {
    [$family, $users] = shoppingFamily(1);
    CurrentFamily::set($family->id);
    $list = ShoppingList::create(['name' => 'Week', 'store' => 'Lidl', 'created_by' => $users[0]->id]);
    $item = $list->items()->create(['name' => 'Jabłka', 'quantity' => '1,5 kg', 'department' => 'produce', 'created_by' => $users[0]->id]);
    DepartmentCatalog::importExisting();
    DB::table('shopping_aisles')->insert([
        'family_id' => $family->id,
        'store' => 'Lidl',
        'slug' => 'produce',
        'name' => 'Produce',
        'icon' => 'carrot',
        'position' => 0,
        'catalog_slug' => 'produce',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $migration = require base_path('modules/shopping/database/migrations/2026_12_05_140000_add_department_catalog.php');
    $migration->down();

    expect(Schema::hasTable('shopping_departments'))->toBeFalse()
        ->and(Schema::hasTable('shopping_shop_departments'))->toBeFalse()
        ->and(Schema::hasColumn('shopping_aisles', 'catalog_slug'))->toBeFalse()
        ->and($item->fresh()->department)->toBe('produce')
        ->and($item->fresh()->quantity)->toBe('1,5 kg')
        ->and(ShoppingAisle::withoutGlobalScopes()->where('slug', 'produce')->value('name'))->toBe('Produce');

    $migration->up();

    expect($item->fresh()->department)->toBe('produce')
        ->and($item->fresh()->quantity)->toBe('1,5 kg')
        ->and(ShoppingAisle::withoutGlobalScopes()->where('store', 'Lidl')->where('slug', 'produce')->value('catalog_slug'))->toBe('produce')
        ->and(Schema::hasTable('shopping_departments'))->toBeTrue();
});

it('updates an inherited shop label and keeps a label the shop already changed', function () {
    [$family, $users] = shoppingFamily(1);
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'A', 'store' => 'Lidl'])->assertRedirect();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'B', 'store' => 'Kaufland'])->assertRedirect();
    $lists = ShoppingList::withoutGlobalScopes()->orderBy('id')->get();
    actingAs($users[0])->postJson("/m/shopping/lists/{$lists[0]->id}/aisles/ensure")->assertOk();
    actingAs($users[0])->postJson("/m/shopping/lists/{$lists[1]->id}/aisles/ensure")->assertOk();

    $lidl = ShoppingAisle::withoutGlobalScopes()->where('family_id', $family->id)->where('store', 'Lidl')->where('slug', 'produce')->first();
    actingAs($users[0])->patchJson("/m/shopping/aisles/{$lidl->id}", ['name' => 'Warzywa'])->assertOk();
    $produce = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'produce')->first();
    actingAs($users[0])->patchJson("/m/shopping/departments/{$produce->id}", ['name' => 'Owoce'])->assertOk();

    expect(ShoppingAisle::withoutGlobalScopes()->whereKey($lidl->id)->value('name'))->toBe('Warzywa')
        ->and(ShoppingAisle::withoutGlobalScopes()->where('family_id', $family->id)->where('store', 'Kaufland')->where('slug', 'produce')->value('name'))->toBe('Owoce')
        ->and(ShoppingDepartment::withoutGlobalScopes()->whereKey($produce->id)->value('name'))->toBe('Owoce')
        ->and(ShoppingAisle::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'produce')->pluck('catalog_slug')->unique()->all())->toBe(['produce']);
});

it('replaces one shop order and leaves the family catalog and item slugs', function () {
    [$family, $users] = shoppingFamily(1);
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week', 'store' => 'Lidl'])->assertRedirect();
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->postJson("/m/shopping/lists/{$list->id}/aisles/ensure")->assertOk();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Jabłka',
        'quantity' => '2',
        'department' => 'produce',
    ])->assertRedirect();

    actingAs($users[0])->postJson("/m/shopping/lists/{$list->id}/aisles/template", ['template' => 'pharmacy'])->assertOk();

    $aisleSlugs = ShoppingAisle::withoutGlobalScopes()->where('family_id', $family->id)->where('store', 'Lidl')->orderBy('position')->pluck('catalog_slug')->all();
    $linkSlugs = ShoppingShopDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('store', 'Lidl')->orderBy('position')->pluck('department_slug')->all();
    expect($aisleSlugs)->toBe($linkSlugs)
        ->and($aisleSlugs)->not->toContain('produce')
        ->and(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'produce')->exists())->toBeTrue()
        ->and(ShoppingItem::withoutGlobalScopes()->where('name', 'Jabłka')->value('department'))->toBe('produce');
});

it('hides an archived department from new choices and brings it back on restore', function () {
    [$family, $users] = shoppingFamily(1);
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week', 'store' => 'Lidl'])->assertRedirect();
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->postJson("/m/shopping/lists/{$list->id}/aisles/ensure")->assertOk();
    $dairy = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'dairy')->first();

    actingAs($users[0])->patchJson("/m/shopping/departments/{$dairy->id}", ['archived' => true])->assertOk();

    $resolved = collect(ShoppingAisle::resolve('Lidl', $family->id))->keyBy('slug');
    expect($resolved['dairy']['archived'])->toBeTrue();
    actingAs($users[0])->get("/m/shopping/lists/{$list->id}")->assertOk()->assertInertia(fn ($page) => $page
        ->where('aislesByStore.Lidl', function ($aisles) {
            $dairy = collect($aisles)->firstWhere('slug', 'dairy');

            return $dairy && $dairy['archived'] === true;
        }));
    actingAs($users[0])->get('/m/shopping/settings/departments')->assertOk()->assertInertia(fn ($page) => $page
        ->where('departments', function ($rows) {
            $dairy = collect($rows)->firstWhere('slug', 'dairy');

            return $dairy && $dairy['archived'] === true;
        }));

    actingAs($users[0])->patchJson("/m/shopping/departments/{$dairy->id}", ['archived' => false])->assertOk();
    expect(collect(ShoppingAisle::resolve('Lidl', $family->id))->keyBy('slug')['dairy']['archived'])->toBeFalse();
});

function catalogDepartment(int $familyId, string $slug, string $name, string $icon, int $position, mixed $archivedAt = null): ShoppingDepartment
{
    $row = new ShoppingDepartment([
        'slug' => $slug,
        'name' => $name,
        'name_key' => Quantity::nameKey(Quantity::displayName($name)),
        'icon' => $icon,
        'position' => $position,
        'archived_at' => $archivedAt,
    ]);
    $row->family_id = $familyId;
    $row->save();

    return $row;
}

it('gives a new family every grocery department in walk order', function () {
    [$family] = shoppingFamily(1);
    CurrentFamily::set($family->id);

    DepartmentCatalog::ensureBuiltins($family->id);

    $rows = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->orderBy('position')->orderBy('id')->get();
    expect($rows->pluck('slug')->all())->toBe(array_column(SharedProductCategories::BUILTINS, 0))
        ->and($rows->pluck('name')->all())->toBe(array_column(SharedProductCategories::BUILTINS, 1))
        ->and($rows->pluck('icon')->all())->toBe(array_column(SharedProductCategories::BUILTINS, 2))
        ->and($rows)->toHaveCount(37)
        ->and($rows->last()->slug)->toBe('other');
    foreach (StoreTemplates::default() as [$slug, $name, $icon]) {
        $row = $rows->firstWhere('slug', $slug);
        expect($row->name)->toBe($name)->and($row->icon)->toBe($icon);
    }
});

it('keeps an invite.6 catalog and appends only the departments it does not already have', function () {
    [$family, $users] = shoppingFamily(1);
    CurrentFamily::set($family->id);
    $legacy = [
        ['produce', 'Produce', 'carrot'],
        ['dairy', 'Dairy & Eggs', 'milk'],
        ['bakery', 'Bakery', 'croissant'],
        ['pantry', 'Pantry', 'package'],
        ['household', 'Household', 'spray-can'],
        ['frozen', 'Frozen', 'snowflake'],
        ['meat', 'Meat', 'beef'],
        ['beverages', 'Beverages', 'cup-soda'],
        ['other', 'Other', 'basket'],
    ];
    foreach ($legacy as $i => [$slug, $name, $icon]) {
        catalogDepartment($family->id, $slug, $name, $icon, $i);
    }
    $produce = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'produce')->first();
    $produce->name = 'Veggies';
    $produce->name_key = Quantity::nameKey(Quantity::displayName('Veggies'));
    $produce->icon = 'apple';
    $produce->archived_at = now();
    $produce->save();
    $list = ShoppingList::create(['name' => 'Week', 'store' => 'Lidl', 'created_by' => $users[0]->id]);
    $item = $list->items()->create(['name' => 'Jabłka', 'quantity' => '1,5 kg', 'department' => 'produce', 'created_by' => $users[0]->id]);
    DB::table('shopping_aisles')->insert([
        'family_id' => $family->id,
        'store' => 'Lidl',
        'slug' => 'produce',
        'name' => 'Produce',
        'icon' => 'carrot',
        'position' => 4,
        'catalog_slug' => 'produce',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $before = [
        'items' => ShoppingItem::withoutGlobalScopes()->get(['id', 'department', 'quantity'])->toArray(),
        'aisles' => DB::table('shopping_aisles')->get()->map(fn ($row) => (array) $row)->all(),
    ];

    $migration = include base_path('modules/shopping/database/migrations/2026_12_05_180000_expand_grocery_departments.php');
    $migration->up();

    $rows = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->orderBy('position')->orderBy('id')->get();
    $produce = $rows->firstWhere('slug', 'produce');
    expect($rows->where('slug', 'produce'))->toHaveCount(1)
        ->and($produce->name)->toBe('Veggies')
        ->and($produce->icon)->toBe('apple')
        ->and($produce->position)->toBe(0)
        ->and($produce->archived_at)->not->toBeNull()
        ->and($rows->firstWhere('slug', 'pantry')->name)->toBe('Pantry')
        ->and($rows->firstWhere('slug', 'other')->position)->toBe($rows->max('position'))
        ->and($rows->pluck('slug')->all())->toContain(
            'fish', 'canned', 'ready', 'spices', 'sweets', 'coffee', 'baby', 'personal-care', 'supplies', 'pet',
            'hand-tools', 'electronics', 'spare-parts',
        );
    expect($rows->whereIn('slug', ['fish', 'canned', 'ready', 'spices', 'sweets', 'coffee', 'baby', 'personal-care', 'supplies', 'pet'])->every(
        fn (ShoppingDepartment $row) => $row->archived_at === null,
    ))->toBeTrue();
    expect(ShoppingItem::withoutGlobalScopes()->get(['id', 'department', 'quantity'])->toArray())->toBe($before['items'])
        ->and(DB::table('shopping_aisles')->get()->map(fn ($row) => (array) $row)->all())->toBe($before['aisles'])
        ->and($item->fresh()->department)->toBe('produce');
});

it('reuses an equivalent department and suffixes a slug that already means something else', function () {
    [$family] = shoppingFamily(1);
    CurrentFamily::set($family->id);
    catalogDepartment($family->id, 'fish', 'Tackle', 'wrench', 0);
    catalogDepartment($family->id, 'seafood', 'FISH & SEAFOOD', 'fish', 1, now());
    catalogDepartment($family->id, 'dry', 'dry   goods', 'package', 2);
    catalogDepartment($family->id, 'meals', "Ready\u{00A0}Meals", 'cookie', 7);
    $long = str_repeat('N', 60);
    catalogDepartment($family->id, 'supplies', $long, 'home', 3);
    catalogDepartment($family->id, 'supplies-2', 'Hooks', 'wrench', 4);
    catalogDepartment($family->id, 'pet', 'Kennel', 'dog', 5);
    catalogDepartment($family->id, 'pet-2', 'Leash', 'dog', 6);

    DepartmentCatalog::ensureBuiltins($family->id);

    $rows = ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->get();
    $seafood = $rows->firstWhere('slug', 'seafood');
    expect($rows->where('slug', 'fish'))->toHaveCount(1)
        ->and($rows->firstWhere('slug', 'fish')->name)->toBe('Tackle')
        ->and($rows->where('name', 'Fish & Seafood'))->toHaveCount(0)
        ->and($seafood->name)->toBe('FISH & SEAFOOD')
        ->and($seafood->archived_at)->not->toBeNull()
        ->and($seafood->icon)->toBe('fish')
        ->and($rows->firstWhere('slug', 'dry')->name)->toBe('dry   goods')
        ->and($rows->where('slug', 'pantry'))->toHaveCount(0)
        ->and($rows->where('slug', 'ready'))->toHaveCount(0)
        ->and($rows->firstWhere('slug', 'meals')->name)->toBe("Ready\u{00A0}Meals")
        ->and($rows->firstWhere('slug', 'supplies')->name)->toBe($long)
        ->and($rows->firstWhere('slug', 'supplies-2')->name)->toBe('Hooks')
        ->and($rows->firstWhere('slug', 'supplies-3')->name)->toBe('Household Supplies')
        ->and($rows->firstWhere('slug', 'pet')->name)->toBe('Kennel')
        ->and($rows->firstWhere('slug', 'pet-2')->name)->toBe('Leash')
        ->and($rows->firstWhere('slug', 'pet-3')->name)->toBe('Pet Supplies')
        ->and($rows)->toHaveCount(42);
});

it('does not copy one family department catalog into another', function () {
    [$familyA] = shoppingFamily(1);
    [$familyB] = shoppingFamily(1);
    CurrentFamily::set($familyA->id);
    DepartmentCatalog::ensureBuiltins($familyA->id);

    expect(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $familyB->id)->count())->toBe(0);

    CurrentFamily::set($familyB->id);
    DepartmentCatalog::ensureBuiltins($familyB->id);

    expect(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $familyA->id)->count())->toBe(37)
        ->and(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $familyB->id)->count())->toBe(37)
        ->and(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $familyA->id)->pluck('id')->intersect(
            ShoppingDepartment::withoutGlobalScopes()->where('family_id', $familyB->id)->pluck('id'),
        ))->toBeEmpty();
});

it('keeps pharmacy and bricolage labels distinct from the grocery catalog', function () {
    app()->setLocale('en');
    expect(StoreTemplates::displayName('household', 'Household', 'pharmacy'))->toBe('Household')
        ->and(StoreTemplates::displayName('personal-care', 'Personal care', 'pharmacy'))->toBe('Personal care')
        ->and(StoreTemplates::displayName('baby', 'Baby', 'pharmacy'))->toBe('Baby')
        ->and(StoreTemplates::displayName('household', 'Household'))->toBe('Household Cleaning')
        ->and(StoreTemplates::displayName('produce', 'Produce'))->toBe('Fruit & Vegetables')
        ->and(StoreTemplates::displayName('hand-tools', 'Hand tools', 'bricolage'))->toBe('Hand tools')
        ->and(StoreTemplates::displayName('personal-care', 'My shelf', 'pharmacy'))->toBe('My shelf');

    app()->setLocale('de');
    expect(StoreTemplates::displayName('household', 'Household', 'pharmacy'))->toBe('Haushalt')
        ->and(StoreTemplates::displayName('household', 'Household'))->toBe('Haushaltsreiniger')
        ->and(StoreTemplates::displayName('hand-tools', 'Hand tools', 'bricolage'))->not->toBe('shopping.aisle_bricolage_hand_tools');

    [$family] = shoppingFamily(1);
    CurrentFamily::set($family->id);
    DepartmentCatalog::ensureBuiltins($family->id);
    $aisle = ShoppingAisle::withoutGlobalScopes()->create([
        'family_id' => $family->id,
        'store' => 'Apteka',
        'slug' => 'personal-care',
        'name' => 'Personal care',
        'icon' => 'sparkles',
        'position' => 1,
    ]);
    DepartmentCatalog::adopt($aisle);

    expect($aisle->fresh()->name)->toBe('Personal care')
        ->and($aisle->fresh()->icon)->toBe('sparkles')
        ->and(ShoppingDepartment::withoutGlobalScopes()->where('family_id', $family->id)->where('slug', 'personal-care')->value('name'))
        ->toBe('Personal Care & Cosmetics');
});
