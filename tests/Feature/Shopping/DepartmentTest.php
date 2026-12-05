<?php

use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Modules\Shopping\AisleGuesser;
use Modules\Shopping\DepartmentCatalog;
use Modules\Shopping\ShoppingAisle;
use Modules\Shopping\ShoppingDepartment;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;
use Modules\Shopping\ShoppingShopDepartment;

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
    ShoppingDepartment::creating(function (ShoppingDepartment $dept) use (&$inserted, $family) {
        if ($inserted || $dept->name_key !== 'źdźbła') {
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
