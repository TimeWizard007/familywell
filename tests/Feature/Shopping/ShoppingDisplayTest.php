<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Shopping\Quantity;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;
use Modules\Shopping\ShoppingUi;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/helpers.php';

it('stores shopping display preferences per user and merges concurrent fields', function () {
    [, $users] = shoppingFamily(2);
    actingAs($users[0])->patch('/m/shopping/appearance', ['display' => 'tile'])->assertRedirect();
    actingAs($users[0])->patch('/m/shopping/appearance', ['grouping' => 'name'])->assertRedirect();

    expect(ShoppingUi::forUser($users[0]->fresh()))->toMatchArray([
        'display' => 'tile',
        'grouping' => 'name',
        'confirmPurchase' => false,
        'confirmRestore' => false,
    ])->and($users[1]->fresh()->shopping_ui)->toBeNull();

    actingAs($users[1])->patch('/m/shopping/appearance', [
        'confirm_purchase' => true,
        'confirm_restore' => true,
    ])->assertRedirect();
    expect(ShoppingUi::forUser($users[1]->fresh())['confirmPurchase'])->toBeTrue()
        ->and(ShoppingUi::forUser($users[0]->fresh())['confirmPurchase'])->toBeFalse();

    actingAs($users[0])->patch('/m/shopping/appearance', ['display' => 'gallery'])->assertSessionHasErrors('display');
    actingAs($users[0])->patch('/m/shopping/appearance', ['grouping' => 'color'])->assertSessionHasErrors('grouping');
});

it('steps the stored quantity and leaves an unreadable quantity unchanged', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Flour',
        'quantity_mode' => 'structured',
        'quantity_amount' => '1.50',
        'quantity_unit' => 'kg',
    ])->assertRedirect();
    $flour = ShoppingItem::withoutGlobalScopes()->where('name', 'Flour')->first();

    actingAs($users[0])->patch("/m/shopping/items/{$flour->id}", [
        'quantity_step' => 1,
        'quantity' => '1',
    ])->assertRedirect();
    $flour->refresh();
    expect($flour->quantity_amount)->toBe('2.50')->and($flour->quantity)->toBe('2.50 kg')->and($flour->quantity_mode)->toBe('structured');

    actingAs($users[0])->patch("/m/shopping/items/{$flour->id}", ['quantity_step' => -1])->assertRedirect();
    expect($flour->fresh()->quantity_amount)->toBe('1.50');

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Milk',
        'quantity' => '2 bottles',
    ])->assertRedirect();
    $milk = ShoppingItem::withoutGlobalScopes()->where('name', 'Milk')->first();
    actingAs($users[0])->patch("/m/shopping/items/{$milk->id}", ['quantity_step' => 1])->assertRedirect();
    expect($milk->fresh()->quantity)->toBe('3 bottles')->and($milk->fresh()->quantity_mode)->toBeNull();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Herbs',
        'quantity' => 'a handful',
    ])->assertRedirect();
    $herbs = ShoppingItem::withoutGlobalScopes()->where('name', 'Herbs')->first();
    actingAs($users[0])->patchJson("/m/shopping/items/{$herbs->id}", ['quantity_step' => 1])->assertStatus(422);
    expect($herbs->fresh()->quantity)->toBe('a handful');

    expect(Quantity::stepText('1,5 kg', 1))->toBe('2,5 kg')
        ->and(Quantity::stepText('0', -1))->toBe('0');
});

it('keeps a newer quantity when an open editor saves an unrelated field', function () {
    [, $users] = shoppingFamily(2);
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Flour',
        'quantity_mode' => 'structured',
        'quantity_amount' => '1.50',
        'quantity_unit' => 'kg',
    ])->assertRedirect();
    $flour = ShoppingItem::withoutGlobalScopes()->where('name', 'Flour')->first();

    actingAs($users[1])->patch("/m/shopping/items/{$flour->id}", ['quantity_step' => 1])->assertRedirect();
    actingAs($users[0])->patch("/m/shopping/items/{$flour->id}", [
        'note' => 'organic',
        'quantity_changed' => false,
        'quantity_mode' => 'structured',
        'quantity_amount' => '1.50',
        'quantity_unit' => 'kg',
    ])->assertRedirect();
    $flour->refresh();
    expect($flour->quantity_amount)->toBe('2.50')->and($flour->note)->toBe('organic');

    actingAs($users[0])->patch("/m/shopping/items/{$flour->id}", [
        'quantity_changed' => true,
        'quantity_mode' => 'structured',
        'quantity_amount' => '4',
        'quantity_unit' => 'kg',
    ])->assertRedirect();
    expect($flour->fresh()->quantity_amount)->toBe('4');

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", [
        'name' => 'Milk',
        'quantity' => '2 bottles',
    ])->assertRedirect();
    $milk = ShoppingItem::withoutGlobalScopes()->where('name', 'Milk')->first();
    actingAs($users[1])->patch("/m/shopping/items/{$milk->id}", ['quantity_step' => 1])->assertRedirect();
    actingAs($users[0])->patch("/m/shopping/items/{$milk->id}", [
        'note' => 'cold',
        'quantity_changed' => false,
        'quantity' => '2 bottles',
    ])->assertRedirect();
    expect($milk->fresh()->quantity)->toBe('3 bottles')->and($milk->fresh()->note)->toBe('cold');

    actingAs($users[0])->patch("/m/shopping/items/{$flour->id}", ['quantity_step' => 1])->assertRedirect();
    actingAs($users[1])->patch("/m/shopping/items/{$flour->id}", ['quantity_step' => 1])->assertRedirect();
    expect($flour->fresh()->quantity_amount)->toBe('6');

    actingAs($users[0])->patch("/m/shopping/items/{$flour->id}", ['quantity_step' => -1])->assertRedirect();
    actingAs($users[1])->patch("/m/shopping/items/{$flour->id}", ['quantity_step' => 1])->assertRedirect();
    expect($flour->fresh()->quantity_amount)->toBe('6');
});

it('buys and restores by explicit intent without refreshing an unchanged purchase', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week']);
    $list = ShoppingList::withoutGlobalScopes()->first();
    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", ['name' => 'Soap'])->assertRedirect();
    $item = ShoppingItem::withoutGlobalScopes()->where('name', 'Soap')->first();

    $this->travelTo(now()->subHour());
    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", ['bought' => true])->assertRedirect();
    $first = $item->fresh()->bought_at;
    expect($item->fresh()->bought)->toBeTrue()->and($first)->not->toBeNull();

    $this->travelBack();
    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", ['bought' => true])->assertRedirect();
    expect($item->fresh()->bought_at?->equalTo($first))->toBeTrue();

    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", ['bought' => false])->assertRedirect();
    expect($item->fresh()->bought)->toBeFalse()->and($item->fresh()->bought_at)->toBeNull();

    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", ['bought' => true])->assertRedirect();
    expect($item->fresh()->bought_at)->not->toBeNull()
        ->and($item->fresh()->bought_at?->equalTo($first))->toBeFalse();
});

it('orders purchased items by purchase time and keeps a null timestamp last', function () {
    [, $users] = shoppingFamily();
    actingAs($users[0])->post('/m/shopping/lists', ['name' => 'Week'])->assertRedirect();
    $list = ShoppingList::withoutGlobalScopes()->first();
    foreach (['Older', 'Newer', 'Undated'] as $name) {
        actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items", ['name' => $name])->assertRedirect();
    }
    $older = ShoppingItem::withoutGlobalScopes()->where('name', 'Older')->first();
    $newer = ShoppingItem::withoutGlobalScopes()->where('name', 'Newer')->first();
    $undated = ShoppingItem::withoutGlobalScopes()->where('name', 'Undated')->first();
    foreach ([$older, $newer, $undated] as $row) {
        $row->forceFill(['bought' => true])->save();
    }
    DB::table('shopping_items')->where('id', $older->id)->update(['bought_at' => '2026-12-01 10:00:00']);
    DB::table('shopping_items')->where('id', $newer->id)->update(['bought_at' => '2026-12-06 10:00:00']);
    DB::table('shopping_items')->where('id', $undated->id)->update(['bought_at' => null]);

    actingAs($users[0])->get("/m/shopping/lists/{$list->id}")->assertOk()->assertInertia(fn ($page) => $page
        ->where('shoppingUi.display', 'list')
        ->where('shoppingUi.grouping', 'shop_order')
        ->where('items', function ($items) {
            $byName = collect($items)->keyBy('name');

            return $byName['Newer']['boughtAt'] !== null
                && $byName['Older']['boughtAt'] !== null
                && $byName['Undated']['boughtAt'] === null
                && $byName['Newer']['boughtAt'] > $byName['Older']['boughtAt'];
        }));
});

it('does not let one member change another member shopping preferences', function () {
    [, $users] = shoppingFamily(2);
    $users[0]->forceFill(['shopping_ui' => ['display' => 'tile', 'grouping' => 'shop_order']])->save();
    actingAs($users[1])->patch('/m/shopping/appearance', ['display' => 'list', 'confirm_purchase' => true])->assertRedirect();

    expect($users[0]->fresh()->shopping_ui['display'])->toBe('tile')
        ->and(User::query()->find($users[1]->id)->shopping_ui['confirm_purchase'])->toBeTrue();

    expect(DB::getSchemaBuilder()->hasColumn('users', 'shopping_ui'))->toBeTrue();
});
