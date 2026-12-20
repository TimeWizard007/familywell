<?php

use App\Events\ShoppingChanged;
use App\Models\Family;
use App\Models\User;
use App\Support\Modules\Hooks;
use App\Support\Translations;
use Illuminate\Support\Facades\Event;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/helpers.php';

function bulkList(User $user, string $name = 'Weekly'): ShoppingList
{
    actingAs($user)->post('/m/shopping/lists', ['name' => $name])->assertRedirect();

    return ShoppingList::withoutGlobalScopes()->where('name', $name)->first();
}

function bulkItem(ShoppingList $list, User $user, string $name, array $extra = []): ShoppingItem
{
    return $list->items()->create(['name' => $name, 'created_by' => $user->id] + $extra);
}

it('purchases and restores selected items without changing single-item ticks', function () {
    [, $users] = shoppingFamily();
    $list = bulkList($users[0]);
    $milk = bulkItem($list, $users[0], 'Milk', ['quantity' => '2 l', 'note' => 'cold']);
    $bread = bulkItem($list, $users[0], 'Bread');
    $eggs = bulkItem($list, $users[0], 'Eggs');

    actingAs($users[0])->patch("/m/shopping/items/{$eggs->id}", ['bought' => true])->assertRedirect();
    expect($eggs->fresh()->bought)->toBeTrue();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => [$milk->id, $bread->id],
        'bought' => true,
    ])->assertRedirect();

    expect($milk->fresh()->bought)->toBeTrue()
        ->and($bread->fresh()->bought)->toBeTrue()
        ->and($milk->fresh()->quantity)->toBe('2 l')
        ->and($milk->fresh()->note)->toBe('cold')
        ->and($eggs->fresh()->bought)->toBeTrue();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => [$milk->id, $eggs->id],
        'bought' => false,
    ])->assertRedirect();

    expect($milk->fresh()->bought)->toBeFalse()
        ->and($milk->fresh()->bought_at)->toBeNull()
        ->and($eggs->fresh()->bought)->toBeFalse()
        ->and($eggs->fresh()->bought_at)->toBeNull()
        ->and($bread->fresh()->bought)->toBeTrue();
});

it('deduplicates ids and keeps purchase timestamps on repeated requests', function () {
    [, $users] = shoppingFamily();
    $list = bulkList($users[0]);
    $milk = bulkItem($list, $users[0], 'Milk');

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => [$milk->id, $milk->id],
        'bought' => true,
    ])->assertRedirect();
    $first = $milk->fresh()->bought_at;
    expect($first)->not->toBeNull();

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => [$milk->id],
        'bought' => true,
    ])->assertRedirect();

    expect($milk->fresh()->bought)->toBeTrue()
        ->and($milk->fresh()->bought_at?->equalTo($first))->toBeTrue();
});

it('does not rewrite bought_at when restoring an already active item', function () {
    [, $users] = shoppingFamily();
    $list = bulkList($users[0]);
    $milk = bulkItem($list, $users[0], 'Milk');

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => [$milk->id],
        'bought' => false,
    ])->assertRedirect();

    expect($milk->fresh()->bought)->toBeFalse()->and($milk->fresh()->bought_at)->toBeNull();
});

it('rejects a cross-list id without mutating the valid item', function () {
    [, $users] = shoppingFamily();
    $ours = bulkList($users[0], 'Ours');
    $other = bulkList($users[0], 'Other');
    $milk = bulkItem($ours, $users[0], 'Milk');
    $soap = bulkItem($other, $users[0], 'Soap');

    actingAs($users[0])->postJson("/m/shopping/lists/{$ours->id}/items/state", [
        'ids' => [$milk->id, $soap->id],
        'bought' => true,
    ])->assertStatus(422);

    expect($milk->fresh()->bought)->toBeFalse()->and($soap->fresh()->bought)->toBeFalse();
});

it('rejects another family without mutating the item', function () {
    [, $users] = shoppingFamily();
    $list = bulkList($users[0]);
    $milk = bulkItem($list, $users[0], 'Milk');

    $stranger = User::factory()->create();
    $other = Family::factory()->create(['owner_id' => $stranger->id]);
    $other->members()->attach($stranger, ['role' => 'admin']);

    actingAs($stranger)->withSession(['active_family_id' => $other->id])
        ->postJson("/m/shopping/lists/{$list->id}/items/state", ['ids' => [$milk->id], 'bought' => true])
        ->assertNotFound();
    expect($milk->fresh()->bought)->toBeFalse();
});

it('rejects a hidden list without mutating the item', function () {
    [$family, $users] = shoppingFamily();
    $list = bulkList($users[0]);
    $milk = bulkItem($list, $users[0], 'Milk');
    $list->setVisibility('private');

    actingAs($users[1])->withSession(['active_family_id' => $family->id])
        ->postJson("/m/shopping/lists/{$list->id}/items/state", [
            'ids' => [$milk->id],
            'bought' => true,
        ])->assertForbidden();
    expect($milk->fresh()->bought)->toBeFalse();
});

it('rejects a shop bulk id from a hidden list without mutating a visible item', function () {
    [$family, $users] = shoppingFamily();
    $ours = bulkList($users[1], 'Mine');
    $secret = bulkList($users[0], 'Secret');
    $milk = bulkItem($ours, $users[1], 'Milk');
    $soap = bulkItem($secret, $users[0], 'Soap');
    $secret->setVisibility('private');

    actingAs($users[1])->withSession(['active_family_id' => $family->id])
        ->postJson('/m/shopping/items/state', [
            'ids' => [$milk->id, $soap->id],
            'bought' => true,
        ])->assertForbidden();

    expect($milk->fresh()->bought)->toBeFalse()->and($soap->fresh()->bought)->toBeFalse();
});

it('rejects deleted items and writes nothing', function () {
    [, $users] = shoppingFamily();
    $list = bulkList($users[0]);
    $milk = bulkItem($list, $users[0], 'Milk');
    $bread = bulkItem($list, $users[0], 'Bread');
    $bread->delete();

    actingAs($users[0])->postJson("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => [$milk->id, $bread->id],
        'bought' => true,
    ])->assertStatus(422);

    expect($milk->fresh()->bought)->toBeFalse()
        ->and(ShoppingItem::withTrashed()->find($bread->id)->bought)->toBeFalse();
});

it('preserves structured quantity metadata on bulk purchase', function () {
    [, $users] = shoppingFamily();
    $list = bulkList($users[0]);
    $milk = bulkItem($list, $users[0], 'Milk', [
        'quantity' => '2 l',
        'quantity_amount' => '2',
        'quantity_unit' => 'l',
        'quantity_mode' => 'structured',
        'department' => 'dairy',
        'store' => 'Lidl',
        'alt_stores' => ['Aldi'],
        'assigned_to' => $users[1]->id,
        'note' => 'semi',
    ]);

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => [$milk->id],
        'bought' => true,
    ])->assertRedirect();

    $fresh = $milk->fresh();
    expect($fresh->bought)->toBeTrue()
        ->and($fresh->quantity)->toBe('2 l')
        ->and($fresh->quantity_amount)->toBe('2')
        ->and($fresh->quantity_unit)->toBe('l')
        ->and($fresh->quantity_mode)->toBe('structured')
        ->and($fresh->department)->toBe('dairy')
        ->and($fresh->store)->toBe('Lidl')
        ->and($fresh->alt_stores)->toBe(['Aldi'])
        ->and($fresh->assigned_to)->toBe($users[1]->id)
        ->and($fresh->note)->toBe('semi');
});

it('broadcasts after a successful bulk change and fires the bought hook once per newly bought item', function () {
    [, $users] = shoppingFamily();
    $list = bulkList($users[0]);
    $milk = bulkItem($list, $users[0], 'Milk');
    $bread = bulkItem($list, $users[0], 'Bread');
    $fired = 0;
    app(Hooks::class)->listen('shopping.item.bought', function () use (&$fired) {
        $fired++;
    });
    Event::fake([ShoppingChanged::class]);

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => [$milk->id, $bread->id],
        'bought' => true,
    ])->assertRedirect();

    Event::assertDispatched(ShoppingChanged::class);
    expect($fired)->toBe(2);

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => [$milk->id, $bread->id],
        'bought' => true,
    ])->assertRedirect();
    expect($fired)->toBe(2);
});

it('lets the shop bulk endpoint purchase items from two visible lists together', function () {
    [, $users] = shoppingFamily();
    $one = bulkList($users[0], 'One');
    $two = bulkList($users[0], 'Two');
    $milk = bulkItem($one, $users[0], 'Milk');
    $bread = bulkItem($two, $users[0], 'Bread');

    actingAs($users[0])->post('/m/shopping/items/state', [
        'ids' => [$milk->id, $bread->id],
        'bought' => true,
    ])->assertRedirect();

    expect($milk->fresh()->bought)->toBeTrue()->and($bread->fresh()->bought)->toBeTrue();
});

it('purchases a full batch of 100 and rejects 101 or 250 unique ids without writing', function () {
    [, $users] = shoppingFamily();
    $list = bulkList($users[0]);
    $ids = [];
    for ($i = 1; $i <= 250; $i++) {
        $ids[] = bulkItem($list, $users[0], "Item {$i}")->id;
    }

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => array_slice($ids, 0, 100),
        'bought' => true,
    ])->assertRedirect();
    expect($list->items()->where('bought', true)->count())->toBe(100);

    actingAs($users[0])->postJson("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => array_slice($ids, 100, 101),
        'bought' => true,
    ])->assertStatus(422)->assertJsonPath('errors.ids.0', str_replace(':count', '100', Translations::get('shopping.bulk_limit')));
    expect($list->items()->where('bought', true)->count())->toBe(100);

    actingAs($users[0])->postJson("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => $ids,
        'bought' => true,
    ])->assertStatus(422);
    expect($list->items()->where('bought', true)->count())->toBe(100)
        ->and($list->items()->where('bought', false)->count())->toBe(150);
});

it('counts duplicate ids once against the batch limit', function () {
    [, $users] = shoppingFamily();
    $list = bulkList($users[0]);
    $ids = [];
    for ($i = 1; $i <= 100; $i++) {
        $ids[] = bulkItem($list, $users[0], "Dup {$i}")->id;
    }

    actingAs($users[0])->post("/m/shopping/lists/{$list->id}/items/state", [
        'ids' => [...$ids, $ids[0], $ids[1]],
        'bought' => true,
    ])->assertRedirect();

    expect($list->items()->where('bought', true)->count())->toBe(100);
});
