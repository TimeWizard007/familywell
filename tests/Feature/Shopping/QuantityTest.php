<?php

use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Shopping\Quantity;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;
use Modules\Shopping\ShoppingShop;
use Modules\Shopping\ShoppingUnit;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/helpers.php';
require_once __DIR__.'/../Mcp/helpers.php';

it('keeps a legacy quantity and does not invent an amount for it', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week', 'store' => 'Lidl']);
    $list = ShoppingList::withoutGlobalScopes()->first();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Cola', 'quantity' => '3 zgrzewki',
    ])->assertRedirect();

    $item = ShoppingItem::withoutGlobalScopes()->where('name', 'Cola')->first();
    expect($item->quantity)->toBe('3 zgrzewki')
        ->and($item->quantity_amount)->toBeNull()
        ->and($item->quantity_unit)->toBeNull()
        ->and($item->quantity_mode)->toBeNull();

    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", ['name' => 'Cola zero'])->assertRedirect();
    expect($item->fresh()->quantity)->toBe('3 zgrzewki')->and($item->fresh()->quantity_mode)->toBeNull();
});

it('stores a decimal amount without a float and keeps a comma or a dot', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Flour',
        'quantity_mode' => 'structured',
        'quantity_amount' => '1,50',
        'quantity_unit' => 'kg',
    ])->assertRedirect();

    $item = ShoppingItem::withoutGlobalScopes()->where('name', 'Flour')->first();
    expect($item->quantity_amount)->toBe('1.50')
        ->and($item->quantity)->toBe('1.50 kg')
        ->and($item->quantity_unit)->toBe('kg')
        ->and($item->quantity_mode)->toBe('structured')
        ->and(Quantity::step('1.10', 1))->toBe('2.10')
        ->and(Quantity::step('0.10', -1))->toBe('0.00')
        ->and(Quantity::canonicalAmount('1.5'))->toBe('1.5');
});

it('stores a quantity with no unit, zero, and rejects a negative or unreadable amount', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    $post = fn (array $extra) => actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", ['name' => 'Eggs', ...$extra]);

    $post(['quantity_mode' => 'structured', 'quantity_amount' => '2'])->assertRedirect();
    $plain = ShoppingItem::withoutGlobalScopes()->where('name', 'Eggs')->first();
    expect($plain->quantity)->toBe('2 pcs')->and($plain->quantity_unit)->toBe('pcs');

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Bare', 'quantity_mode' => 'structured', 'quantity_amount' => '2', 'quantity_unit' => null,
    ])->assertRedirect();
    $bare = ShoppingItem::withoutGlobalScopes()->where('name', 'Bare')->first();
    expect($bare->quantity)->toBe('2')->and($bare->quantity_unit)->toBeNull();

    actingAs($users[0])->patch("/m/shopping/items/{$plain->id}", [
        'quantity_mode' => 'structured', 'quantity_amount' => '0',
    ])->assertRedirect();
    expect($plain->fresh()->quantity)->toBe('0')->and($plain->fresh()->quantity_amount)->toBe('0');

    actingAs($users[0])->patch("/m/shopping/items/{$plain->id}", [
        'quantity_mode' => 'structured', 'quantity_amount' => '',
    ])->assertRedirect();
    expect($plain->fresh()->quantity)->toBeNull()->and($plain->fresh()->quantity_mode)->toBeNull();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Bad', 'quantity_mode' => 'structured', 'quantity_amount' => '-1',
    ])->assertSessionHasErrors('quantity_amount');
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Bad', 'quantity_mode' => 'structured', 'quantity_amount' => '1.2.3',
    ])->assertSessionHasErrors('quantity_amount');
    expect(ShoppingItem::withoutGlobalScopes()->where('name', 'Bad')->exists())->toBeFalse();
});

it('switches between free text and a structured amount without parsing the old words', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Milk', 'quantity' => 'kilka',
    ])->assertRedirect();
    $item = ShoppingItem::withoutGlobalScopes()->where('name', 'Milk')->first();

    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", [
        'quantity_mode' => 'structured', 'quantity_amount' => '2', 'quantity_unit' => 'pcs',
    ])->assertRedirect();
    expect($item->fresh()->quantity)->toBe('2 pcs')->and($item->fresh()->quantity_amount)->toBe('2');

    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", [
        'quantity_mode' => 'text', 'quantity' => 'a few',
    ])->assertRedirect();
    expect($item->fresh()->quantity)->toBe('a few')
        ->and($item->fresh()->quantity_mode)->toBeNull()
        ->and($item->fresh()->quantity_amount)->toBeNull()
        ->and($item->fresh()->quantity_unit)->toBeNull();
});

it('clears structured fields when an older client writes only the quantity string', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Rice', 'quantity_mode' => 'structured', 'quantity_amount' => '1', 'quantity_unit' => 'kg',
    ])->assertRedirect();
    $item = ShoppingItem::withoutGlobalScopes()->where('name', 'Rice')->first();

    $item->update(['quantity' => 'a few']);
    expect($item->fresh()->quantity)->toBe('a few')
        ->and($item->fresh()->quantity_amount)->toBeNull()
        ->and($item->fresh()->quantity_unit)->toBeNull()
        ->and($item->fresh()->quantity_mode)->toBeNull();
});

it('renames and archives a family unit without changing its slug', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    // "wiązki" stays free of every shipped built-in label, including Polish multipack "Zgrzewki".
    $created = actingAs($users[0])->postJson('/m/shopping/units', ['name' => 'wiązki'])->assertOk();
    expect($created->json('slug'))->toBe('wiazki');

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Cola', 'quantity_mode' => 'structured', 'quantity_amount' => '3', 'quantity_unit' => 'wiazki',
    ])->assertRedirect();
    $item = ShoppingItem::withoutGlobalScopes()->where('name', 'Cola')->first();
    expect($item->quantity)->toBe('3 wiązki');

    $unit = ShoppingUnit::withoutGlobalScopes()->where('slug', 'wiazki')->first();
    actingAs($users[0])->patchJson("/m/shopping/units/{$unit->id}", ['name' => 'wiązka'])->assertOk();
    expect($unit->fresh()->slug)->toBe('wiazki')->and($item->fresh()->quantity)->toBe('3 wiązka');

    actingAs($users[0])->patchJson("/m/shopping/units/{$unit->id}", ['archived' => true])->assertOk();
    expect($item->fresh()->quantity_unit)->toBe('wiazki')->and($item->fresh()->quantity)->toBe('3 wiązka');

    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", [
        'quantity_mode' => 'structured', 'quantity_amount' => '4', 'quantity_unit' => 'wiazki',
    ])->assertRedirect();
    expect($item->fresh()->quantity)->toBe('4 wiązka');

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Water', 'quantity_mode' => 'structured', 'quantity_amount' => '1', 'quantity_unit' => 'wiazki',
    ])->assertSessionHasErrors('quantity_unit');
});

it('does not let another family read or use a custom unit', function () {
    [, $usersA] = shoppingFamily();
    actingAs($usersA[0])->postJson('/m/shopping/units', ['name' => 'opakowanie'])->assertOk();
    $unit = ShoppingUnit::withoutGlobalScopes()->where('slug', 'opakowanie')->first();

    [, $usersB] = shoppingFamily();
    actingAs($usersB[0])->patchJson("/m/shopping/units/{$unit->id}", ['name' => 'stolen'])->assertNotFound();
    expect($unit->fresh()->name)->toBe('opakowanie');

    actingAs($usersB[0])->post('/m/shopping/lists', ['name' => 'Theirs']);
    $list = ShoppingList::withoutGlobalScopes()->where('name', 'Theirs')->first();
    actingAs($usersB[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Soap', 'quantity_mode' => 'structured', 'quantity_amount' => '1', 'quantity_unit' => 'opakowanie',
    ])->assertSessionHasErrors('quantity_unit');
});

it('copies structured quantity when a list is duplicated', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Flour', 'quantity_mode' => 'structured', 'quantity_amount' => '1.5', 'quantity_unit' => 'kg',
    ])->assertRedirect();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/duplicate")->assertRedirect();
    $copy = ShoppingItem::withoutGlobalScopes()->where('name', 'Flour')->where('shopping_list_id', '!=', $list->id)->first();
    expect($copy->quantity)->toBe('1.5 kg')
        ->and($copy->quantity_amount)->toBe('1.5')
        ->and($copy->quantity_unit)->toBe('kg')
        ->and($copy->quantity_mode)->toBe('structured');
});

it('keeps an invite.5 quantity string when the structured columns are added', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Old']);
    $list = ShoppingList::withoutGlobalScopes()->first();

    Schema::dropIfExists('shopping_units');
    Schema::table('shopping_items', function (Blueprint $table) {
        $table->dropColumn(['quantity_amount', 'quantity_unit', 'quantity_mode']);
    });
    $id = DB::table('shopping_items')->insertGetId([
        'family_id' => $list->family_id,
        'shopping_list_id' => $list->id,
        'name' => 'Cola',
        'quantity' => '3 zgrzewki',
        'department' => 'other',
        'bought' => 0,
        'position' => 0,
        'created_by' => $users[0]->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $migration = require base_path('modules/shopping/database/migrations/2026_12_05_120000_add_structured_quantity.php');
    $migration->up();

    $row = DB::table('shopping_items')->where('id', $id)->first();
    expect($row->quantity)->toBe('3 zgrzewki')
        ->and($row->quantity_amount)->toBeNull()
        ->and($row->quantity_unit)->toBeNull()
        ->and($row->quantity_mode)->toBeNull()
        ->and(Schema::hasTable('shopping_units'))->toBeTrue();
});

it('accepts structured quantity over MCP and still accepts a quantity string alone', function () {
    [, , $token] = shoppingToken();
    [, $list] = mcpTool($token, 'shopping_create_list', ['name' => 'Groceries']);

    [$err, $text] = mcpTool($token, 'shopping_add_item', ['list_id' => $list['id'], 'name' => 'Milk', 'quantity' => 'a few']);
    expect($err)->toBeFalse()
        ->and($text['quantity'])->toBe('a few')
        ->and($text['quantity_mode'])->toBeNull()
        ->and($text['quantity_amount'])->toBeNull();

    [$err, $item] = mcpTool($token, 'shopping_add_item', [
        'list_id' => $list['id'], 'name' => 'Flour', 'quantity_mode' => 'structured', 'quantity_amount' => '1,5', 'quantity_unit' => 'kg',
    ]);
    expect($err)->toBeFalse()
        ->and($item['quantity'])->toBe('1.5 kg')
        ->and($item['quantity_amount'])->toBe('1.5')
        ->and($item['quantity_unit'])->toBe('kg')
        ->and($item['quantity_mode'])->toBe('structured');

    [$err, $noted] = mcpTool($token, 'shopping_update_item', ['item_id' => $item['id'], 'note' => 'cold']);
    expect($err)->toBeFalse()
        ->and($noted['note'])->toBe('cold')
        ->and($noted['quantity'])->toBe('1.5 kg')
        ->and($noted['quantity_mode'])->toBe('structured')
        ->and($noted['quantity_amount'])->toBe('1.5')
        ->and($noted['quantity_unit'])->toBe('kg');

    [$err, $upd] = mcpTool($token, 'shopping_update_item', ['item_id' => $item['id'], 'quantity' => 'some']);
    expect($err)->toBeFalse()
        ->and($upd['quantity'])->toBe('some')
        ->and($upd['quantity_mode'])->toBeNull()
        ->and($upd['quantity_amount'])->toBeNull()
        ->and($upd['quantity_unit'])->toBeNull();
});

it('keeps one custom unit per normalized name inside a family', function () {
    [$familyA, $usersA] = shoppingFamily();
    $first = actingAs($usersA[0])->postJson('/m/shopping/units', ['name' => '  Źdźbła   źdźbła  '])->assertOk();
    expect($first->json('name'))->toBe('Źdźbła źdźbła')
        ->and($first->json('reused'))->toBeFalse()
        ->and($first->json('slug'))->not->toBe('');

    actingAs($usersA[0])->postJson('/m/shopping/units', ['name' => 'źdźbła ŹDŹBŁA'])->assertStatus(422)->assertJsonValidationErrors('name');
    $again = actingAs($usersA[0])->postJson('/m/shopping/units', ['name' => '  źdźbła   źdźbła ', 'reuse' => true])->assertOk();
    expect($again->json('slug'))->toBe($first->json('slug'))
        ->and($again->json('reused'))->toBeTrue()
        ->and($again->json('name'))->toBe('Źdźbła źdźbła');
    expect(ShoppingUnit::withoutGlobalScopes()->where('family_id', $familyA->id)->count())->toBe(1);

    [$familyB, $usersB] = shoppingFamily();
    actingAs($usersB[0])->postJson('/m/shopping/units', ['name' => 'Źdźbła źdźbła'])->assertOk();
    expect(ShoppingUnit::withoutGlobalScopes()->where('name_key', 'źdźbła źdźbła')->count())->toBe(2)
        ->and(ShoppingUnit::withoutGlobalScopes()->where('family_id', $familyB->id)->count())->toBe(1);

    if (class_exists(Normalizer::class)) {
        $composed = "a\u{0308}";
        actingAs($usersB[0])->postJson('/m/shopping/units', ['name' => 'ä'])->assertOk();
        actingAs($usersB[0])->postJson('/m/shopping/units', ['name' => $composed, 'reuse' => true])->assertOk()->assertJsonPath('reused', true);
    }
});

it('adds the grocery units and keeps a custom unit that already uses one of those names', function () {
    [$family, $users] = shoppingFamily();
    CurrentFamily::set($family->id);
    expect(array_keys(Quantity::BUILTIN))->toContain('bag', 'sachet', 'tray', 'tube', 'set', 'portion');

    $unit = new ShoppingUnit([
        'slug' => 'bags-shop',
        'name' => 'Bags',
        'name_key' => Quantity::nameKey(Quantity::displayName('Bags')),
    ]);
    $unit->family_id = $family->id;
    $unit->save();

    actingAs($users[0])->postJson('/m/shopping/units', ['name' => 'Bags'])->assertStatus(422)->assertJsonValidationErrors('name');
    expect(ShoppingUnit::withoutGlobalScopes()->where('family_id', $family->id)->count())->toBe(1)
        ->and(ShoppingUnit::withoutGlobalScopes()->first()->slug)->toBe('bags-shop')
        ->and(ShoppingUnit::withoutGlobalScopes()->first()->name)->toBe('Bags');

    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Rice',
        'quantity_mode' => 'structured',
        'quantity_amount' => '2',
        'quantity_unit' => 'bags-shop',
    ])->assertRedirect();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Flour',
        'quantity_mode' => 'structured',
        'quantity_amount' => '1',
        'quantity_unit' => 'bag',
    ])->assertRedirect();

    expect(ShoppingItem::withoutGlobalScopes()->where('name', 'Rice')->value('quantity_unit'))->toBe('bags-shop')
        ->and(ShoppingItem::withoutGlobalScopes()->where('name', 'Rice')->value('quantity'))->toBe('2 Bags')
        ->and(ShoppingItem::withoutGlobalScopes()->where('name', 'Flour')->value('quantity'))->toBe('1 bag');
});

it('rejects a custom unit that matches a built-in symbol or a shipped label', function () {
    [, $users] = shoppingFamily();
    foreach (['KG', 'pcs', 'Kilograms', 'Kilogrammes', 'No unit', 'Zgrzewki', 'Butelki'] as $name) {
        actingAs($users[0])->postJson('/m/shopping/units', ['name' => $name])->assertStatus(422)->assertJsonValidationErrors('name');
    }
    expect(ShoppingUnit::withoutGlobalScopes()->count())->toBe(0);
    expect(Quantity::nameIsReserved(Quantity::nameKey('Zgrzewki')))->toBeTrue();
});

it('reserves an archived name and refuses a rename onto another unit', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->postJson('/m/shopping/units', ['name' => 'wiązki'])->assertOk();
    actingAs($users[0])->postJson('/m/shopping/units', ['name' => 'paczki'])->assertOk();
    $wiazki = ShoppingUnit::withoutGlobalScopes()->where('slug', 'wiazki')->first();
    $paczki = ShoppingUnit::withoutGlobalScopes()->where('slug', 'paczki')->first();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Cola', 'quantity_mode' => 'structured', 'quantity_amount' => '3', 'quantity_unit' => 'paczki',
    ])->assertRedirect();

    actingAs($users[0])->patchJson("/m/shopping/units/{$paczki->id}", ['name' => '  wiązki '])->assertStatus(422);
    expect($paczki->fresh()->slug)->toBe('paczki')->and($paczki->fresh()->name)->toBe('paczki');
    expect(ShoppingItem::withoutGlobalScopes()->where('name', 'Cola')->first()->quantity)->toBe('3 paczki');

    // Polish multipack label stays reserved even when no custom unit owns that name.
    actingAs($users[0])->patchJson("/m/shopping/units/{$paczki->id}", ['name' => '  Zgrzewki '])->assertStatus(422);

    actingAs($users[0])->patchJson("/m/shopping/units/{$wiazki->id}", ['archived' => true])->assertOk();
    actingAs($users[0])->postJson('/m/shopping/units', ['name' => 'wiązki'])->assertStatus(422);
    actingAs($users[0])->postJson('/m/shopping/units', ['name' => 'wiązki', 'reuse' => true])->assertStatus(422);
    actingAs($users[0])->patchJson("/m/shopping/units/{$paczki->id}", ['name' => 'wiązki'])->assertStatus(422);
    expect(ShoppingUnit::withoutGlobalScopes()->count())->toBe(2);

    actingAs($users[0])->patchJson("/m/shopping/units/{$wiazki->id}", ['archived' => false])->assertOk();
    expect($wiazki->fresh()->archived_at)->toBeNull()->and($wiazki->fresh()->slug)->toBe('wiazki');
});

it('rewrites the quantity string when a rename only changes case or spacing', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->postJson('/m/shopping/units', ['name' => 'Wiązki'])->assertOk();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Cola', 'quantity_mode' => 'structured', 'quantity_amount' => '3', 'quantity_unit' => 'wiazki',
    ])->assertRedirect();

    $unit = ShoppingUnit::withoutGlobalScopes()->where('slug', 'wiazki')->first();
    actingAs($users[0])->patchJson("/m/shopping/units/{$unit->id}", ['name' => '  wiązki  '])->assertOk();
    $item = ShoppingItem::withoutGlobalScopes()->where('name', 'Cola')->first();
    expect($unit->fresh()->slug)->toBe('wiazki')
        ->and($unit->fresh()->name)->toBe('wiązki')
        ->and($unit->fresh()->name_key)->toBe('wiązki')
        ->and($item->quantity)->toBe('3 wiązki')
        ->and($item->quantity_unit)->toBe('wiazki');

    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", ['note' => 'cold'])->assertRedirect();
    expect($item->fresh()->note)->toBe('cold')
        ->and($item->fresh()->quantity)->toBe('3 wiązki')
        ->and($item->fresh()->quantity_amount)->toBe('3')
        ->and($item->fresh()->quantity_mode)->toBe('structured');

    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", [
        'quantity_mode' => 'structured', 'quantity_amount' => '4', 'quantity_unit' => 'wiazki',
    ])->assertRedirect();
    expect($item->fresh()->quantity)->toBe('4 wiązki');
});

it('stores the widest safe decimal and rejects one that does not fit', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    $name = str_repeat('ą', 40);
    actingAs($users[0])->postJson('/m/shopping/units', ['name' => $name])->assertOk();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Rice', 'quantity_mode' => 'structured', 'quantity_amount' => '999999999999.999999', 'quantity_unit' => ShoppingUnit::withoutGlobalScopes()->first()->slug,
    ])->assertRedirect();
    $item = ShoppingItem::withoutGlobalScopes()->where('name', 'Rice')->first();
    expect($item->quantity_amount)->toBe('999999999999.999999')
        ->and(mb_strlen($item->quantity))->toBe(60);

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Too big', 'quantity_mode' => 'structured', 'quantity_amount' => '1000000000000', 'quantity_unit' => 'kg',
    ])->assertSessionHasErrors('quantity_amount');
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Too fine', 'quantity_mode' => 'structured', 'quantity_amount' => '1.1234567', 'quantity_unit' => 'kg',
    ])->assertSessionHasErrors('quantity_amount');
    actingAs($users[0])->postJson('/m/shopping/units', ['name' => str_repeat('b', 41)])->assertStatus(422);
    expect(ShoppingItem::withoutGlobalScopes()->whereIn('name', ['Too big', 'Too fine'])->count())->toBe(0);
});

it('reuses the unit that won a concurrent create', function () {
    [$family, $users] = shoppingFamily();
    $inserted = false;
    // Insert the winner after the initial name lookup and before the unique insert,
    // so the later savepoint rollback cannot undo the winning row.
    DB::listen(function ($query) use (&$inserted, $family) {
        if ($inserted) {
            return;
        }
        $sql = strtolower($query->sql);
        if (! str_contains($sql, 'shopping_units') || ! str_contains($sql, 'name_key')) {
            return;
        }
        $inserted = true;
        ShoppingUnit::withoutEvents(function () use ($family) {
            $winner = new ShoppingUnit(['slug' => 'winner', 'name' => 'wiązki', 'name_key' => 'wiązki']);
            $winner->family_id = $family->id;
            $winner->save();
        });
    });

    $created = actingAs($users[0])->postJson('/m/shopping/units', ['name' => 'wiązki', 'reuse' => true])->assertOk();
    expect($created->json('slug'))->toBe('winner')->and($created->json('reused'))->toBeTrue();
    expect(ShoppingUnit::withoutGlobalScopes()->where('family_id', $family->id)->count())->toBe(1);

    expect(function () use ($family) {
        DB::transaction(function () use ($family) {
            $dup = new ShoppingUnit(['slug' => 'other', 'name' => 'wiązki', 'name_key' => 'wiązki']);
            $dup->family_id = $family->id;
            $dup->save();
        });
    })->toThrow(UniqueConstraintViolationException::class);
});

// A family that already stored "Zgrzewki" before Polish reserved that multipack label keeps the row.
it('keeps a pre-Polish custom Zgrzewki unit usable beside the built-in multipack label', function () {
    [$family, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();

    $unit = new ShoppingUnit(['slug' => 'zgrzewki', 'name' => 'Zgrzewki', 'name_key' => 'zgrzewki']);
    $unit->family_id = $family->id;
    $unit->save();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Cola', 'quantity_mode' => 'structured', 'quantity_amount' => '3', 'quantity_unit' => 'zgrzewki',
    ])->assertRedirect();
    $item = ShoppingItem::withoutGlobalScopes()->where('name', 'Cola')->first();
    expect($item->quantity)->toBe('3 Zgrzewki')->and($item->quantity_unit)->toBe('zgrzewki');

    actingAs($users[0])->patchJson("/m/shopping/units/{$unit->id}", ['name' => '  zgrzewki  '])->assertOk();
    expect($unit->fresh()->slug)->toBe('zgrzewki')
        ->and($unit->fresh()->name)->toBe('zgrzewki')
        ->and($unit->fresh()->name_key)->toBe('zgrzewki')
        ->and($item->fresh()->quantity)->toBe('3 zgrzewki');

    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", [
        'quantity_mode' => 'structured', 'quantity_amount' => '4', 'quantity_unit' => 'zgrzewki',
    ])->assertRedirect();
    expect($item->fresh()->quantity)->toBe('4 zgrzewki');

    actingAs($users[0])->postJson('/m/shopping/units', ['name' => 'Zgrzewki'])->assertStatus(422);
    actingAs($users[0])->postJson('/m/shopping/units', ['name' => 'Zgrzewki', 'reuse' => true])->assertStatus(422);

    actingAs($users[0])->postJson('/m/shopping/units', ['name' => 'wiązki'])->assertOk();
    $other = ShoppingUnit::withoutGlobalScopes()->where('slug', 'wiazki')->first();
    actingAs($users[0])->patchJson("/m/shopping/units/{$other->id}", ['name' => 'Zgrzewki'])->assertStatus(422);
    expect($other->fresh()->name)->toBe('wiązki');

    actingAs($users[0])->patchJson("/m/shopping/units/{$unit->id}", ['archived' => true])->assertOk();
    actingAs($users[0])->patchJson("/m/shopping/units/{$unit->id}", ['archived' => false])->assertOk();
    expect($unit->fresh()->archived_at)->toBeNull()->and($unit->fresh()->slug)->toBe('zgrzewki');
    expect(ShoppingUnit::withoutGlobalScopes()->where('slug', 'zgrzewki')->value('name'))->toBe('zgrzewki');
    expect(Quantity::nameIsReserved('zgrzewki'))->toBeTrue();
    expect(Translations::get('shopping.unit_multipack', 'pl'))->toBe('Zgrzewki');
});

it('keeps both rows when a later migration meets duplicate labels', function () {
    [$family, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();

    Schema::table('shopping_units', function (Blueprint $table) {
        $table->dropUnique(['family_id', 'name_key']);
        $table->dropColumn('name_key');
    });
    $now = now();
    DB::table('shopping_units')->insert([
        ['family_id' => $family->id, 'slug' => 'zgrzewki', 'name' => 'zgrzewki', 'created_at' => $now, 'updated_at' => $now],
        ['family_id' => $family->id, 'slug' => 'zgrzewki-2', 'name' => 'zgrzewki', 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('shopping_items')->insert([
        'family_id' => $family->id,
        'shopping_list_id' => $list->id,
        'name' => 'Cola',
        'quantity' => '3 zgrzewki',
        'quantity_amount' => '3',
        'quantity_unit' => 'zgrzewki-2',
        'quantity_mode' => 'structured',
        'department' => 'other',
        'bought' => 0,
        'position' => 0,
        'created_by' => $users[0]->id,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $before = DB::table('shopping_items')->count();
    $migration = require base_path('modules/shopping/database/migrations/2026_12_05_130000_unique_shopping_unit_names.php');
    $migration->up();

    $units = DB::table('shopping_units')->where('family_id', $family->id)->orderBy('id')->get();
    expect($units)->toHaveCount(2)
        ->and($units[0]->slug)->toBe('zgrzewki')
        ->and($units[0]->name)->toBe('zgrzewki')
        ->and($units[1]->slug)->toBe('zgrzewki-2')
        ->and($units[1]->name_key)->not->toBe($units[0]->name_key);
    $item = DB::table('shopping_items')->where('quantity_unit', 'zgrzewki-2')->first();
    expect($item->quantity)->toBe('3 '.$units[1]->name)
        ->and($item->quantity_mode)->toBe('structured')
        ->and(mb_strlen($item->quantity))->toBeLessThanOrEqual(60)
        ->and(mb_strlen($units[1]->name))->toBeLessThanOrEqual(40)
        ->and(DB::table('shopping_items')->count())->toBe($before);
});

it('shortens only a duplicate 40 character name and keeps the quantity string in step', function () {
    [$family, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    $long = str_repeat('N', 40);
    $amount = '123456789012.123456';

    Schema::table('shopping_units', function (Blueprint $table) {
        $table->dropUnique(['family_id', 'name_key']);
        $table->dropColumn('name_key');
    });
    $now = now();
    DB::table('shopping_units')->insert([
        ['family_id' => $family->id, 'slug' => 'crate', 'name' => $long, 'created_at' => $now, 'updated_at' => $now],
        ['family_id' => $family->id, 'slug' => 'crate-2', 'name' => $long, 'created_at' => $now, 'updated_at' => $now],
    ]);
    DB::table('shopping_items')->insert([
        'family_id' => $family->id,
        'shopping_list_id' => $list->id,
        'name' => 'Water',
        'quantity' => $amount.' '.$long,
        'quantity_amount' => $amount,
        'quantity_unit' => 'crate-2',
        'quantity_mode' => 'structured',
        'department' => 'other',
        'bought' => 0,
        'position' => 0,
        'created_by' => $users[0]->id,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $migration = require base_path('modules/shopping/database/migrations/2026_12_05_130000_unique_shopping_unit_names.php');
    $migration->up();

    $units = DB::table('shopping_units')->where('family_id', $family->id)->orderBy('id')->get();
    $item = DB::table('shopping_items')->where('quantity_unit', 'crate-2')->first();
    expect($units)->toHaveCount(2)
        ->and($units[0]->slug)->toBe('crate')
        ->and($units[0]->name)->toBe($long)
        ->and($units[1]->slug)->toBe('crate-2')
        ->and(mb_strlen($units[1]->name))->toBeLessThanOrEqual(40)
        ->and($units[1]->name)->not->toBe($units[0]->name)
        ->and($units[1]->name_key)->not->toBe($units[0]->name_key)
        ->and($item->quantity_unit)->toBe('crate-2')
        ->and($item->quantity_amount)->toBe($amount)
        ->and($item->quantity)->toBe($amount.' '.$units[1]->name)
        ->and(mb_strlen($item->quantity))->toBeLessThanOrEqual(60)
        ->and($item->quantity_mode)->toBe('structured');
});

it('lists custom units from shopping settings', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->postJson('/m/shopping/units', ['name' => 'Crate'])->assertOk();
    actingAs($users[0])->get('/m/shopping/settings/units')->assertOk()->assertInertia(fn ($page) => $page
        ->component('shopping/units')
        ->has('units', 1)
        ->where('units.0.name', 'Crate'));
    actingAs($users[0])->get('/m/shopping/settings')->assertOk()->assertInertia(fn ($page) => $page->where('unitCount', 1));
});

it('defaults a new item to 1 pcs when quantity is omitted', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week', 'store' => 'Lidl']);
    $list = ShoppingList::withoutGlobalScopes()->first();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", ['name' => 'Milk'])->assertRedirect();
    $milk = ShoppingItem::withoutGlobalScopes()->where('name', 'Milk')->first();
    expect($milk->quantity)->toBe('1 pcs')
        ->and($milk->quantity_amount)->toBe('1')
        ->and($milk->quantity_unit)->toBe('pcs')
        ->and($milk->quantity_mode)->toBe('structured');

    $shop = ShoppingShop::withoutGlobalScopes()->where('name', 'Lidl')->first();
    actingAs($users[0])->post("/m/shopping/shops/{$shop->id}/items", ['name' => 'Butter'])->assertRedirect();
    $butter = ShoppingItem::withoutGlobalScopes()->where('name', 'Butter')->first();
    expect($butter->quantity)->toBe('1 pcs')->and($butter->quantity_unit)->toBe('pcs');

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items/bulk", [
        'items' => [
            ['name' => 'Bread'],
            ['name' => 'Apples', 'quantity' => '2 kg'],
        ],
    ])->assertRedirect();
    expect(ShoppingItem::withoutGlobalScopes()->where('name', 'Bread')->first()->quantity)->toBe('1 pcs')
        ->and(ShoppingItem::withoutGlobalScopes()->where('name', 'Apples')->first()->quantity)->toBe('2 kg');
});

it('keeps an explicit empty quantity and does not re-default on edit', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Salt', 'quantity_mode' => 'text', 'quantity' => null,
    ])->assertRedirect();
    $salt = ShoppingItem::withoutGlobalScopes()->where('name', 'Salt')->first();
    expect($salt->quantity)->toBeNull()->and($salt->quantity_mode)->toBeNull();

    actingAs($users[0])->patch("/m/shopping/items/{$salt->id}", ['name' => 'Sea salt'])->assertRedirect();
    expect($salt->fresh()->quantity)->toBeNull()->and($salt->fresh()->name)->toBe('Sea salt');
});

it('does not rewrite a historical empty quantity or a copied null quantity', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    $old = $list->items()->create(['name' => 'Legacy', 'created_by' => $users[0]->id]);
    expect($old->quantity)->toBeNull();

    actingAs($users[0])->patch("/m/shopping/items/{$old->id}", ['note' => 'keep'])->assertRedirect();
    expect($old->fresh()->quantity)->toBeNull()->and($old->fresh()->quantity_mode)->toBeNull();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/duplicate")->assertRedirect();
    $copy = ShoppingItem::withoutGlobalScopes()->where('name', 'Legacy')->where('shopping_list_id', '!=', $list->id)->first();
    expect($copy->quantity)->toBeNull()->and($copy->quantity_unit)->toBeNull();
});

it('defaults an MCP add that omits quantity and keeps an explicit unit choice', function () {
    [, , $token] = shoppingToken();
    [, $list] = mcpTool($token, 'shopping_create_list', ['name' => 'Groceries']);

    [$err, $eggs] = mcpTool($token, 'shopping_add_item', ['list_id' => $list['id'], 'name' => 'Eggs']);
    expect($err)->toBeFalse()
        ->and($eggs['quantity'])->toBe('1 pcs')
        ->and($eggs['quantity_amount'])->toBe('1')
        ->and($eggs['quantity_unit'])->toBe('pcs');

    [$err, $plain] = mcpTool($token, 'shopping_add_item', [
        'list_id' => $list['id'], 'name' => 'Rice', 'quantity_mode' => 'structured', 'quantity_amount' => '2', 'quantity_unit' => null,
    ]);
    expect($err)->toBeFalse()->and($plain['quantity'])->toBe('2')->and($plain['quantity_unit'])->toBeNull();

    [$err, $kg] = mcpTool($token, 'shopping_add_item', [
        'list_id' => $list['id'], 'name' => 'Flour', 'quantity_mode' => 'structured', 'quantity_amount' => '2',
    ]);
    expect($err)->toBeFalse()->and($kg['quantity'])->toBe('2 pcs')->and($kg['quantity_unit'])->toBe('pcs');

    [$err, $upd] = mcpTool($token, 'shopping_update_item', ['item_id' => $eggs['id'], 'note' => 'dozen']);
    expect($err)->toBeFalse()->and($upd['quantity'])->toBe('1 pcs')->and($upd['note'])->toBe('dozen');
});

it('ships short shopping unit labels for every locale', function () {
    expect(Translations::get('shopping.unit_pcs_short', 'pl'))->toBe('szt.')
        ->and(Translations::get('shopping.unit_pkg_short', 'pl'))->toBe('opak.')
        ->and(Translations::get('shopping.unit_kg_short', 'pl'))->toBe('kg')
        ->and(Translations::get('shopping.unit_g_short', 'pl'))->toBe('g')
        ->and(Translations::get('shopping.unit_l_short', 'pl'))->toBe('l')
        ->and(Translations::get('shopping.unit_ml_short', 'pl'))->toBe('ml')
        ->and(Translations::get('shopping.unit_jar_short', 'pl'))->toBe('słoik')
        ->and(Translations::get('shopping.unit_bag_short', 'pl'))->toBe('torebka')
        ->and(Translations::choice('shopping.unit_jar_short', 1, 'pl'))->toBe('słoik')
        ->and(Translations::choice('shopping.unit_jar_short', 2, 'pl'))->toBe('słoiki')
        ->and(Translations::choice('shopping.unit_jar_short', 5, 'pl'))->toBe('słoików')
        ->and(Translations::choice('shopping.unit_bag_short', 1, 'pl'))->toBe('torebka')
        ->and(Translations::choice('shopping.unit_bag_short', 3, 'pl'))->toBe('torebki')
        ->and(Translations::choice('shopping.unit_bag_short', 5, 'pl'))->toBe('torebek')
        ->and(Translations::get('shopping.unit_pcs_short', 'en'))->toBe('pcs')
        ->and(Translations::get('shopping.unit_pkg_short', 'en'))->toBe('pkg')
        ->and(Translations::get('shopping.unit_jar_short', 'en'))->toBe('jar')
        ->and(Translations::get('shopping.unit_bag_short', 'en'))->toBe('bag');

    foreach (array_keys(Translations::LOCALES) as $locale) {
        foreach (array_keys(Quantity::BUILTIN) as $unit) {
            $short = Translations::get('shopping.unit_'.$unit.'_short', $locale);
            expect($short)->not->toBe('shopping.unit_'.$unit.'_short');
        }
    }

    foreach (['multipack', 'bottle', 'can', 'jar', 'carton', 'bunch', 'roll', 'pair', 'bag', 'sachet', 'tray', 'tube', 'set', 'portion'] as $unit) {
        foreach (['one', 'few', 'many', 'other'] as $form) {
            expect(Translations::get('shopping.unit_'.$unit.'_short_'.$form, 'pl'))->not->toBe('shopping.unit_'.$unit.'_short_'.$form);
        }
        expect(Translations::get('shopping.unit_'.$unit.'_short', 'pl'))->not->toMatch('/^(sł|tor|zgrz|but|pusz|kart|pęcz|rol|sasz|kpl|porc)\.$/');
    }
});
