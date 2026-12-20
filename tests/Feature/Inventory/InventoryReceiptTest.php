<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\ExactQty;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryPurchases;
use Modules\Inventory\InventoryReceipt;
use Modules\Inventory\InventoryReceipts;
use Modules\Inventory\InventoryReplenishment;
use Modules\Inventory\InventorySetting;
use Modules\Inventory\InventoryShoppingOccurrence;
use Modules\Inventory\InventoryStock;
use Modules\Shopping\Quantity;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

use function Pest\Laravel\actingAs;

function receiptFamily(): array
{
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    InventoryLocation::ensureDefaults($family->id);

    return [$family, $user];
}

function receiptItem(array $attrs = []): InventoryItem
{
    return InventoryItem::create(array_merge([
        'name' => 'Milk',
        'quantity' => 1,
        'unit' => 'bottles',
        'location' => 'fridge',
        'min_quantity' => 2,
        'target_quantity' => 4,
        'auto_replenish' => true,
    ], $attrs));
}

function buyLinked(InventoryItem $item, User $user, ?string $amount = null, ?string $unit = null): ShoppingItem
{
    actingAs($user)->post("/m/inventory/items/{$item->id}/shopping")->assertRedirect();
    $shop = ShoppingItem::query()->findOrFail($item->fresh()->shopping_item_id);
    if ($amount !== null) {
        $shop->quantityIntent = Quantity::STRUCTURED;
        $shop->quantity_mode = Quantity::STRUCTURED;
        $shop->quantity_amount = $amount;
        $shop->quantity_unit = $unit;
        $shop->save();
    }
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => true])->assertRedirect();

    return $shop->fresh();
}

it('creates a durable occurrence on purchase and does not top stock up to target', function () {
    [, $user] = receiptFamily();
    $item = receiptItem();
    $shop = buyLinked($item, $user);
    $occurrence = InventoryShoppingOccurrence::query()->where('shopping_item_id', $shop->id)->first();

    expect($occurrence)->not->toBeNull()
        ->and($occurrence->occurrence_no)->toBe(1)
        ->and($occurrence->status)->toBe('pending')
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('1')
        ->and(InventorySetting::current()->auto_receive)->toBeFalse();
});

it('does not create a second occurrence when bought stays true', function () {
    [, $user] = receiptFamily();
    $shop = buyLinked(receiptItem(), $user);
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => true, 'note' => 'again'])->assertRedirect();

    expect(InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->count())->toBe(1);
});

it('receives a partial quantity into one location and the rest later', function () {
    [, $user] = receiptFamily();
    $item = receiptItem(['quantity' => 0, 'min_quantity' => 1, 'target_quantity' => 4]);
    $shop = buyLinked($item, $user, '4', 'bottle');
    $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    $pantry = InventoryLocation::where('key', 'pantry')->firstOrFail();

    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'quantity' => '2',
        'location_id' => $fridge->id,
        'idempotency_key' => 'p1',
    ])->assertRedirect();

    expect($occurrence->fresh()->status)->toBe('partial')
        ->and($occurrence->fresh()->remainingQuantity())->toBe('2')
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('2');

    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'lines' => [
            ['location_id' => $pantry->id, 'quantity' => '2', 'expires_on' => now()->addDays(10)->toDateString(), 'lot_code' => 'A1'],
        ],
        'idempotency_key' => 'p2',
    ])->assertRedirect();

    expect($occurrence->fresh()->status)->toBe('complete')
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('4');
});

it('rejects a receipt that would exceed the purchased quantity', function () {
    [, $user] = receiptFamily();
    $item = receiptItem(['quantity' => 0]);
    $shop = buyLinked($item, $user, '2', 'bottle');
    $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();

    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'quantity' => '3',
        'location_id' => $fridge->id,
        'idempotency_key' => 'over',
    ])->assertSessionHasErrors('quantity');

    expect(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('0');
});

it('requires an explicit confirmed quantity when the purchase quantity is unresolved', function () {
    [, $user] = receiptFamily();
    $item = receiptItem(['quantity' => 0]);
    actingAs($user)->post("/m/inventory/items/{$item->id}/shopping")->assertRedirect();
    $shop = ShoppingItem::query()->findOrFail($item->fresh()->shopping_item_id);
    $shop->forceFill(['quantity' => 'some', 'quantity_amount' => null, 'quantity_unit' => null, 'quantity_mode' => null])->save();
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => true])->assertRedirect();
    $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();

    expect($occurrence->limitQuantity())->toBeNull();

    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'quantity' => '2',
        'location_id' => $fridge->id,
        'idempotency_key' => 'unresolved',
    ])->assertSessionHasErrors('quantity');

    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'confirm_stock' => '2',
        'quantity' => '1',
        'location_id' => $fridge->id,
        'idempotency_key' => 'confirmed',
    ])->assertRedirect();

    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'confirm_stock' => '5',
        'quantity' => '1',
        'location_id' => $fridge->id,
        'idempotency_key' => 'expand',
    ])->assertSessionHasErrors('confirm_stock');
});

it('does not reverse stock when a purchase is restored, and repurchase creates a new occurrence', function () {
    [, $user] = receiptFamily();
    $item = receiptItem(['quantity' => 0]);
    $shop = buyLinked($item, $user, '4', 'bottle');
    $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();

    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'quantity' => '2',
        'location_id' => $fridge->id,
        'idempotency_key' => 'half',
    ])->assertRedirect();

    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => false])->assertRedirect();
    expect($occurrence->fresh()->status)->toBe('cancelled')
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('2');

    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'idempotency_key' => 'after-restore',
    ])->assertSessionHasErrors('occurrence');

    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => true])->assertRedirect();
    expect(InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->count())->toBe(2)
        ->and(InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->orderByDesc('occurrence_no')->value('occurrence_no'))->toBe(2);
});

it('leaves a complete occurrence complete after restore and does not change stock', function () {
    [, $user] = receiptFamily();
    $item = receiptItem(['quantity' => 0]);
    $shop = buyLinked($item, $user, '2', 'bottle');
    $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'quantity' => '2',
        'location_id' => $fridge->id,
        'idempotency_key' => 'all',
    ])->assertRedirect();

    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => false])->assertRedirect();
    expect($occurrence->fresh()->status)->toBe('complete')
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('2');
});

it('updates remaining receivable quantity when a receipt is reversed', function () {
    [, $user] = receiptFamily();
    $item = receiptItem(['quantity' => 0]);
    $shop = buyLinked($item, $user, '3', 'bottle');
    $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'quantity' => '3',
        'location_id' => $fridge->id,
        'idempotency_key' => 'full',
    ])->assertRedirect();
    $receipt = InventoryReceipt::where('occurrence_id', $occurrence->id)->firstOrFail();

    actingAs($user)->post("/m/inventory/movements/{$receipt->movement_id}/reverse")->assertRedirect();
    expect(ExactQty::fromDb($occurrence->fresh()->received_stock_quantity))->toBe('0')
        ->and($occurrence->fresh()->status)->toBe('pending')
        ->and(InventoryReceipt::where('id', $receipt->id)->value('reversed_at'))->not->toBeNull()
        ->and(InventoryMovement::where('id', $receipt->movement_id)->exists())->toBeTrue();

    actingAs($user)->post("/m/inventory/movements/{$receipt->movement_id}/reverse")->assertSessionHasErrors();
});

it('does not reopen cancelled outstanding quantity after a restored receipt is reversed', function () {
    [, $user] = receiptFamily();
    $item = receiptItem(['quantity' => 0]);
    $shop = buyLinked($item, $user, '3', 'bottle');
    $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'idempotency_key' => 'one',
    ])->assertRedirect();
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => false])->assertRedirect();
    $receipt = InventoryReceipt::where('occurrence_id', $occurrence->id)->firstOrFail();
    actingAs($user)->post("/m/inventory/movements/{$receipt->movement_id}/reverse")->assertRedirect();

    expect($occurrence->fresh()->status)->toBe('cancelled');
    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'idempotency_key' => 'reopen',
    ])->assertSessionHasErrors('occurrence');
});

it('auto-receives only when the family setting is on and the purchase is fully known', function () {
    [$family, $user] = receiptFamily();
    InventorySetting::current($family->id)->update(['auto_receive' => true]);
    $item = receiptItem(['quantity' => 0]);
    $shop = buyLinked($item, $user, '2', 'bottle');
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();

    expect(InventoryStock::onHand($product->fresh()))->toBe('2')
        ->and(InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->value('status'))->toBe('complete');

    InventoryReceipts::tryAutomatic(InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail(), null);
    expect(InventoryReceipt::count())->toBe(1);
});

it('leaves automatic receipt pending when conversion is unknown', function () {
    [$family, $user] = receiptFamily();
    InventorySetting::current($family->id)->update(['auto_receive' => true]);
    $item = receiptItem(['quantity' => 0]);
    actingAs($user)->post("/m/inventory/items/{$item->id}/shopping")->assertRedirect();
    $shop = ShoppingItem::query()->findOrFail($item->fresh()->shopping_item_id);
    $shop->forceFill(['quantity' => 'bag', 'quantity_amount' => null, 'quantity_unit' => null, 'quantity_mode' => null])->save();
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => true])->assertRedirect();

    expect(InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->value('status'))->toBe('pending')
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('0');
});

it('does not convert historical bought shopping rows into receipts', function () {
    [, $user] = receiptFamily();
    $item = receiptItem();
    $list = ShoppingList::defaultFor($user);
    $shopId = DB::table('shopping_items')->insertGetId([
        'family_id' => $item->family_id,
        'shopping_list_id' => $list->id,
        'name' => 'Milk',
        'created_by' => $user->id,
        'inventory_product_id' => InventoryProduct::where('legacy_item_id', $item->id)->value('id'),
        'bought' => true,
        'bought_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
        'department' => 'other',
    ]);
    InventoryPurchases::recover();

    expect(InventoryShoppingOccurrence::where('shopping_item_id', $shopId)->count())->toBe(0)
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('1');
});

it('recovers a missing repurchase occurrence and retries automatic receipt after a crash', function () {
    [$family, $user] = receiptFamily();
    $item = receiptItem(['quantity' => 0]);
    $shop = buyLinked($item, $user, '2', 'bottle');
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => false])->assertRedirect();
    DB::table('shopping_items')->where('id', $shop->id)->update(['bought' => true, 'bought_at' => now()]);
    expect(InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->count())->toBe(1);

    InventoryPurchases::recover();
    $second = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->orderByDesc('occurrence_no')->firstOrFail();
    expect($second->occurrence_no)->toBe(2);

    InventorySetting::current($family->id)->update(['auto_receive' => true]);
    $second->forceFill(['status' => 'pending', 'auto_pending' => true, 'received_stock_quantity' => 0])->save();
    InventoryReceipts::recoverAutomatic();
    InventoryReceipts::recoverAutomatic();
    expect(InventoryReceipt::where('occurrence_id', $second->id)->whereNull('reversed_at')->count())->toBe(1);
});

it('subtracts open shopping and awaiting put-away from replenishment need', function () {
    [, $user] = receiptFamily();
    $item = receiptItem(['quantity' => 1, 'min_quantity' => 2, 'target_quantity' => 6]);
    $replenish = app(InventoryReplenishment::class);
    $before = $replenish->coverage($item, $user);
    expect($before['need'])->toBe('5');

    actingAs($user)->post("/m/inventory/items/{$item->id}/shopping")->assertRedirect();
    $open = $replenish->coverage($item->fresh(), $user);
    expect($open['open'])->not->toBe('0')
        ->and($open['need'])->toBe('0');

    $shop = ShoppingItem::query()->findOrFail($item->fresh()->shopping_item_id);
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => true])->assertRedirect();
    $awaiting = $replenish->coverage($item->fresh(), $user);
    expect($awaiting['open'])->toBe('0')
        ->and($awaiting['awaiting'])->not->toBe('0')
        ->and(bccomp($awaiting['need'], '0', 6))->toBe(0);
});

it('does not treat unknown shopping quantity as zero coverage', function () {
    [, $user] = receiptFamily();
    $item = receiptItem(['quantity' => 1, 'min_quantity' => 2, 'target_quantity' => 6]);
    actingAs($user)->post("/m/inventory/items/{$item->id}/shopping")->assertRedirect();
    $shop = ShoppingItem::query()->findOrFail($item->fresh()->shopping_item_id);
    $shop->forceFill(['quantity' => 'some', 'quantity_amount' => null, 'quantity_unit' => null, 'quantity_mode' => null])->save();

    $coverage = app(InventoryReplenishment::class)->coverage($item->fresh(), $user);
    expect($coverage['unknownOpen'])->toBeTrue();
    expect(app(InventoryReplenishment::class)->addToShopping($item->fresh(), $user)?->id)->toBe($shop->id);
});

it('blocks teens from put-away and still records their linked purchase', function () {
    [$family, $user] = receiptFamily();
    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);
    $item = receiptItem(['quantity' => 0]);
    actingAs($user)->post("/m/inventory/items/{$item->id}/shopping")->assertRedirect();
    $shop = ShoppingItem::query()->findOrFail($item->fresh()->shopping_item_id);
    $list = $shop->list;
    $list->shares()->firstOrCreate(['user_id' => $teen->id], ['role' => 'editor']);

    actingAs($teen)->withSession(['active_family_id' => $family->id])
        ->patch("/m/shopping/items/{$shop->id}", ['bought' => true])
        ->assertRedirect();
    actingAs($teen)->withSession(['active_family_id' => $family->id])
        ->get('/m/inventory/receive')
        ->assertNotFound();

    expect(InventoryShoppingOccurrence::withoutGlobalScopes()->where('shopping_item_id', $shop->id)->exists())->toBeTrue()
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('0');
});

it('lets a family-enabled automatic receipt follow a teen purchase without granting inventory access', function () {
    [$family, $user] = receiptFamily();
    InventorySetting::current($family->id)->update(['auto_receive' => true]);
    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);
    $item = receiptItem(['quantity' => 0]);
    actingAs($user)->post("/m/inventory/items/{$item->id}/shopping")->assertRedirect();
    $shop = ShoppingItem::query()->findOrFail($item->fresh()->shopping_item_id);
    $shop->quantityIntent = Quantity::STRUCTURED;
    $shop->quantity_mode = Quantity::STRUCTURED;
    $shop->quantity_amount = '2';
    $shop->quantity_unit = 'bottle';
    $shop->save();
    $shop->list->shares()->firstOrCreate(['user_id' => $teen->id], ['role' => 'editor']);

    actingAs($teen)->withSession(['active_family_id' => $family->id])
        ->patch("/m/shopping/items/{$shop->id}", ['bought' => true])
        ->assertRedirect();
    actingAs($teen)->withSession(['active_family_id' => $family->id])
        ->get('/m/inventory/receive')
        ->assertNotFound();
    actingAs($teen)->withSession(['active_family_id' => $family->id])
        ->get('/m/inventory')
        ->assertNotFound();

    expect(InventoryShoppingOccurrence::withoutGlobalScopes()->where('shopping_item_id', $shop->id)->value('status'))->toBe('complete')
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('2');
});

it('cancels an unreceived occurrence on restore and leaves stock unchanged', function () {
    [, $user] = receiptFamily();
    $item = receiptItem(['quantity' => 1]);
    $shop = buyLinked($item, $user, '2', 'bottle');
    $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();

    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => false])->assertRedirect();

    expect($occurrence->fresh()->status)->toBe('cancelled')
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('1');
});

it('refuses put-away into an archived location and keeps the occurrence pending', function () {
    [, $user] = receiptFamily();
    $item = receiptItem(['quantity' => 0]);
    $shop = buyLinked($item, $user, '2', 'bottle');
    $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    $fridge->forceFill(['archived_at' => now()])->save();

    actingAs($user)->post("/m/inventory/receive/{$occurrence->id}", [
        'quantity' => '2',
        'location_id' => $fridge->id,
        'idempotency_key' => 'archived-loc',
    ])->assertSessionHasErrors('location_id');

    expect($occurrence->fresh()->status)->toBe('pending')
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('0');
});

it('omits an inaccessible private shopping line from coverage without revealing it', function () {
    [$family, $user] = receiptFamily();
    $other = User::factory()->create();
    $family->members()->attach($other, ['role' => 'member']);
    $item = receiptItem(['quantity' => 1, 'min_quantity' => 2, 'target_quantity' => 6]);
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    $private = ShoppingList::create(['name' => 'Secret milk', 'created_by' => $user->id]);
    $private->shares()->firstOrCreate(['user_id' => $user->id], ['role' => 'owner']);
    $private->setVisibility('private');
    $line = $private->items()->create([
        'name' => 'Milk',
        'created_by' => $user->id,
        'inventory_product_id' => $product->id,
        'quantity_mode' => Quantity::STRUCTURED,
        'quantity_amount' => '4',
        'quantity_unit' => 'bottle',
        'quantity' => '4 bottle',
    ]);
    $line->quantityIntent = Quantity::STRUCTURED;
    $line->save();

    $owner = app(InventoryReplenishment::class)->coverage($item->fresh(), $user);
    $guest = app(InventoryReplenishment::class)->coverage($item->fresh(), $other);
    $scheduler = app(InventoryReplenishment::class)->coverage($item->fresh(), null, true);

    expect($owner['open'])->toBe('4')
        ->and($guest['open'])->toBe('0')
        ->and($scheduler['open'])->toBe('0')
        ->and($guest)->not->toHaveKey('privateLists')
        ->and(json_encode($guest))->not->toContain('Secret milk');
});

it('returns per-item bulk put-away results and does not duplicate a retry', function () {
    [, $user] = receiptFamily();
    $milk = receiptItem(['name' => 'Milk', 'quantity' => 0]);
    $eggs = receiptItem(['name' => 'Eggs', 'quantity' => 0, 'unit' => 'pieces']);
    $milkShop = buyLinked($milk, $user, '2', 'bottle');
    $eggShop = buyLinked($eggs, $user, '2', 'pcs');
    $milkOcc = InventoryShoppingOccurrence::where('shopping_item_id', $milkShop->id)->firstOrFail();
    $eggOcc = InventoryShoppingOccurrence::where('shopping_item_id', $eggShop->id)->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();

    actingAs($user)->postJson('/m/inventory/receive-bulk', [
        'items' => [
            ['occurrence_id' => $milkOcc->id, 'quantity' => '2', 'location_id' => $fridge->id, 'idempotency_key' => 'b-milk'],
            ['occurrence_id' => $eggOcc->id, 'quantity' => '9', 'location_id' => $fridge->id, 'idempotency_key' => 'b-eggs'],
        ],
    ])->assertStatus(207);

    expect($milkOcc->fresh()->status)->toBe('complete')
        ->and($eggOcc->fresh()->status)->toBe('pending');

    actingAs($user)->postJson('/m/inventory/receive-bulk', [
        'items' => [
            ['occurrence_id' => $milkOcc->id, 'quantity' => '2', 'location_id' => $fridge->id, 'idempotency_key' => 'b-milk'],
        ],
    ])->assertOk();
    expect(InventoryReceipt::where('occurrence_id', $milkOcc->id)->count())->toBe(1);
});

it('keeps free-text shopping purchases shopping-only', function () {
    [, $user] = receiptFamily();
    $list = ShoppingList::defaultFor($user);
    $loose = $list->items()->create(['name' => 'Bananas', 'created_by' => $user->id]);
    actingAs($user)->patch("/m/shopping/items/{$loose->id}", ['bought' => true])->assertRedirect();

    expect(InventoryShoppingOccurrence::count())->toBe(0)
        ->and(InventoryReceipt::count())->toBe(0);
});

it('renders the put-away queue', function () {
    [, $user] = receiptFamily();
    actingAs($user)->get('/m/inventory/receive')->assertOk()->assertInertia(fn ($p) => $p->component('inventory/receive')->has('queue'));
});
