<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\ExactQty;
use Modules\Inventory\InventoryConditions;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryMovementLine;
use Modules\Inventory\InventoryOff;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryReceipt;
use Modules\Inventory\InventorySetting;
use Modules\Inventory\InventoryShoppingOccurrence;
use Modules\Inventory\InventoryStock;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

use function Pest\Laravel\actingAs;

function p6Family(): array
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

it('refuses to mutate or delete posted ledger rows', function () {
    [, $user] = p6Family();
    $item = InventoryItem::create(['name' => 'Milk', 'quantity' => 2, 'unit' => 'L', 'location' => 'fridge']);
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    $movement = InventoryMovement::where('product_id', $product->id)->firstOrFail();
    $line = InventoryMovementLine::where('movement_id', $movement->id)->first();

    $sqlFails = function (callable $write): void {
        try {
            DB::transaction($write);
            expect(false)->toBeTrue('Expected the ledger write to fail.');
        } catch (QueryException) {
        }
    };

    expect(fn () => $movement->update(['note' => 'changed']))->toThrow(RuntimeException::class)
        ->and(fn () => $movement->delete())->toThrow(RuntimeException::class);
    $sqlFails(fn () => DB::table('inventory_movements')->where('id', $movement->id)->update(['note' => 'sql']));
    $sqlFails(fn () => DB::table('inventory_movements')->where('id', $movement->id)->delete());

    if ($line) {
        expect(fn () => $line->update(['delta' => '9']))->toThrow(RuntimeException::class)
            ->and(fn () => $line->delete())->toThrow(RuntimeException::class);
        $sqlFails(fn () => DB::table('inventory_movement_lines')->where('id', $line->id)->delete());
    }

    InventoryStock::operate($product->fresh(), 'receipt', [
        'quantity' => '1',
        'location_id' => InventoryLocation::where('key', 'fridge')->value('id'),
        'idempotency_key' => 'p6-r1',
    ], $user->id);
    expect(InventoryStock::reconstruct($product->fresh())['match'])->toBeTrue();
});

it('keeps ledger history after trash, restore and force-delete', function () {
    [, $user] = p6Family();
    $item = InventoryItem::create(['name' => 'Soap', 'quantity' => 3, 'unit' => 'pieces', 'location' => 'kitchen']);
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    $before = InventoryMovement::where('product_id', $product->id)->count();

    actingAs($user)->delete("/m/inventory/items/{$item->id}")->assertRedirect();
    expect(InventoryMovement::where('product_id', $product->id)->count())->toBe($before);

    $item->restore();
    expect(InventoryStock::onHand($product->fresh()))->toBe('3')
        ->and(InventoryMovement::where('product_id', $product->id)->count())->toBe($before);

    $item->forceDelete();
    expect(InventoryProduct::withTrashed()->find($product->id))->not->toBeNull()
        ->and(InventoryMovement::where('product_id', $product->id)->count())->toBe($before)
        ->and(InventoryStock::reconstruct($product->fresh())['match'])->toBeTrue();
});

it('rejects overflow, excess precision and new fractional count stock', function () {
    expect(ExactQty::parse('0.000001', 6))->toBe('0.000001')
        ->and(fn () => ExactQty::parse('1.0000001', 6))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ExactQty::add('99999999999999.999999', '0.000001'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ExactQty::mulExact('10000000000000', '10', 6))->toThrow(InvalidArgumentException::class)
        ->and(ExactQty::fitsLegacyProjection('10000000000.00'))->toBeFalse()
        ->and(ExactQty::fitsLegacyProjection('1.001'))->toBeFalse();

    [, $user] = p6Family();
    $product = InventoryProduct::where('legacy_item_id', InventoryItem::create([
        'name' => 'Eggs', 'quantity' => 2, 'unit' => 'pieces', 'location' => 'fridge',
    ])->id)->firstOrFail();
    expect(fn () => InventoryStock::operate($product, 'receipt', [
        'quantity' => '1.5',
        'location_id' => InventoryLocation::where('key', 'fridge')->value('id'),
        'idempotency_key' => 'frac-new',
    ], $user->id))->toThrow(ValidationException::class);
});

it('rolls back a purchase when occurrence persistence fails before commit', function () {
    [, $user] = p6Family();
    $item = InventoryItem::create(['name' => 'Milk', 'quantity' => 1, 'unit' => 'bottles', 'location' => 'fridge', 'min_quantity' => 2]);
    actingAs($user)->post("/m/inventory/items/{$item->id}/shopping")->assertRedirect();
    $shop = ShoppingItem::query()->findOrFail($item->fresh()->shopping_item_id);

    InventoryShoppingOccurrence::creating(function () {
        throw new RuntimeException('injected occurrence failure');
    });
    try {
        actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => true]);
    } catch (RuntimeException) {
    }

    expect($shop->fresh()->bought)->toBeFalse()
        ->and(InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->count())->toBe(0);
});

it('recovers automatic receipt through inventory:check after a crash window', function () {
    [$family, $user] = p6Family();
    $item = InventoryItem::create(['name' => 'Milk', 'quantity' => 0, 'unit' => 'bottles', 'location' => 'fridge', 'min_quantity' => 2]);
    actingAs($user)->post("/m/inventory/items/{$item->id}/shopping")->assertRedirect();
    $shop = ShoppingItem::query()->findOrFail($item->fresh()->shopping_item_id);
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => true])->assertRedirect();

    $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    expect(InventoryReceipt::where('occurrence_id', $occurrence->id)->count())->toBe(0)
        ->and(InventoryStock::onHand($product))->toBe('0');

    InventorySetting::current($family->id)->update(['auto_receive' => true]);
    $occurrence->forceFill(['status' => 'pending', 'auto_pending' => true, 'received_stock_quantity' => 0])->save();

    test()->artisan('inventory:check')->assertExitCode(0);
    expect(InventoryReceipt::where('occurrence_id', $occurrence->id)->whereNull('reversed_at')->count())->toBe(1)
        ->and(InventoryStock::onHand($product->fresh()))->not->toBe('0');
});

it('does not invent receipts from historical bought shopping rows during scheduled recovery', function () {
    [, $user] = p6Family();
    $item = InventoryItem::create(['name' => 'Milk', 'quantity' => 1, 'unit' => 'bottles', 'location' => 'fridge']);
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
    test()->artisan('inventory:check')->assertExitCode(0);
    expect(InventoryShoppingOccurrence::where('shopping_item_id', $shopId)->count())->toBe(0)
        ->and(InventoryStock::onHand(InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail()))->toBe('1');
});

it('keeps Open Food Facts image acceptance off by default and enforces a shared lookup budget', function () {
    Http::fake(['world.openfoodfacts.org/*' => Http::response([
        'status' => 'success',
        'result' => ['id' => 'product_found'],
        'product' => [
            'code' => '3017620422003',
            'product_name' => 'Spread',
            'brands' => 'Brand',
            'quantity' => '400 g',
            'image_front_url' => 'https://images.openfoodfacts.org/images/products/301/762/042/2003/front_en.400.jpg',
        ],
    ], 200)]);
    [$family, $user] = p6Family();
    InventorySetting::current($family->id)->update(['off_enabled' => true]);
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003'])->assertOk()->assertJsonPath('hasImage', false);

    actingAs($user)->post('/m/inventory/scan/create', [
        'name' => 'Spread',
        'barcode' => '3017620422003',
        'format' => 'ean13',
        'stock_unit' => 'g',
        'confirm' => true,
        'accept_off' => true,
        'accept_image' => true,
    ])->assertSessionHasErrors('accept_image');

    expect(InventoryOff::imagesAccepted())->toBeFalse();

    Http::fake(['world.openfoodfacts.org/*' => Http::response(['status' => 'failure', 'result' => ['id' => 'product_not_found']], 200)]);
    for ($i = 0; $i < 12; $i++) {
        actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '4006381333931', 'refresh' => true])->assertOk();
    }
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '4006381333931', 'refresh' => true])
        ->assertOk()
        ->assertJsonPath('kind', 'unavailable');
});

it('registers inventory recovery with the existing scheduler commands', function () {
    $events = collect(Schedule::events());
    $daily = $events->first(fn ($e) => str_contains($e->command ?? '', 'inventory:check') && ! str_contains($e->command ?? '', '--retry'));
    $retry = $events->first(fn ($e) => str_contains($e->command ?? '', 'inventory:check --retry'));
    expect($daily)->not->toBeNull()
        ->and($daily->expression)->toBe('0 7 * * *')
        ->and($retry)->not->toBeNull()
        ->and($retry->expression)->toBe('*/10 * * * *')
        ->and($events->contains(fn ($e) => str_contains($e->command ?? '', 'task-reminders:tick')))->toBeTrue()
        ->and($events->contains(fn ($e) => str_contains($e->command ?? '', 'vehicles:fuel-cards-tick')))->toBeTrue();
});

it('honours Retry-After and does not send another Open Food Facts request during the pause', function () {
    Http::fake(['world.openfoodfacts.org/*' => Http::response('slow down', 429, ['Retry-After' => '120'])]);
    [$family, $user] = p6Family();
    InventorySetting::current($family->id)->update(['off_enabled' => true]);
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003', 'refresh' => true])
        ->assertOk()
        ->assertJsonPath('kind', 'unavailable');
    Http::assertSentCount(1);

    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '4006381333931', 'refresh' => true])
        ->assertOk()
        ->assertJsonPath('kind', 'unavailable');
    Http::assertSentCount(1);
});

it('keeps one notification condition per product using the approved priority', function () {
    [, $user] = p6Family();
    $item = InventoryItem::create([
        'name' => 'Yogurt', 'quantity' => 0, 'unit' => 'pots', 'location' => 'fridge',
        'min_quantity' => 2, 'expires_at' => now()->subDay()->toDateString(),
    ]);
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    InventoryStock::operate($product, 'receipt', [
        'quantity' => '2',
        'location_id' => InventoryLocation::where('key', 'fridge')->value('id'),
        'expires_on' => now()->subDay()->toDateString(),
        'idempotency_key' => 'p6-expired',
    ], $user->id);
    InventoryStock::operate($product->fresh(), 'consume', [
        'quantity' => '2',
        'use_expired' => true,
        'idempotency_key' => 'p6-empty',
    ], $user->id);

    expect(InventoryConditions::forProduct($product->fresh())['condition'])->toBe('empty');

    InventoryStock::operate($product->fresh(), 'receipt', [
        'quantity' => '1',
        'location_id' => InventoryLocation::where('key', 'fridge')->value('id'),
        'expires_on' => now()->subDay()->toDateString(),
        'idempotency_key' => 'p6-expired-again',
    ], $user->id);
    expect(InventoryConditions::forProduct($product->fresh())['condition'])->toBe('expired');
});
