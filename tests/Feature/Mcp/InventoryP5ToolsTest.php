<?php

use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Facades\Http;
use Modules\Inventory\InventoryBarcodes;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventorySetting;
use Modules\Inventory\InventoryStock;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

it('looks up a barcode without changing stock and does not call Open Food Facts by default', function () {
    Http::fake();
    [$family, $users] = mcpFamily(['inventory']);
    CurrentFamily::set($family->id);
    InventoryLocation::ensureDefaults($family->id);
    $item = InventoryItem::create(['name' => 'Milk', 'quantity' => 2, 'unit' => 'L', 'location' => 'fridge']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    InventoryBarcodes::register($product, '4006381333931', 'ean13');
    $token = mcpConnect($users[0], $family->id, ['inventory' => 'read'])['access_token'];

    [$err, $got] = mcpTool($token, 'inventory_lookup_barcode', ['code' => '4006381333931']);
    expect($err)->toBeFalse()->and($got['kind'])->toBe('product')
        ->and(InventoryStock::onHand($product->fresh()))->toBe('2');
    Http::assertNothingSent();

    [$err] = mcpTool($token, 'inventory_lookup_barcode', ['code' => 'not-a-code']);
    expect($err)->toBeTrue();
});

it('contacts Open Food Facts from MCP only with explicit intent and the family setting', function () {
    Http::fake(['world.openfoodfacts.org/*' => Http::response([
        'status' => 'success',
        'result' => ['id' => 'product_found'],
        'product' => ['product_name' => 'Spread', 'brands' => 'Brand', 'quantity' => '400 g'],
    ], 200)]);
    [$family, $users] = mcpFamily(['inventory']);
    CurrentFamily::set($family->id);
    $token = mcpConnect($users[0], $family->id, ['inventory' => 'read'])['access_token'];
    mcpTool($token, 'inventory_lookup_barcode', ['code' => '3017620422003', 'look_up_off' => true]);
    Http::assertNothingSent();

    InventorySetting::current($family->id)->update(['off_enabled' => true]);
    [$err, $got] = mcpTool($token, 'inventory_lookup_barcode', ['code' => '3017620422003', 'look_up_off' => true]);
    expect($err)->toBeFalse()->and($got['off']['kind'] ?? null)->toBe('suggestion');
});

it('receives, consumes, transfers, wastes and reverses through InventoryStock', function () {
    [$family, $users] = mcpFamily(['inventory']);
    CurrentFamily::set($family->id);
    InventoryLocation::ensureDefaults($family->id);
    $item = InventoryItem::create(['name' => 'Rice', 'quantity' => 0, 'unit' => 'kg', 'location' => 'pantry']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $pantry = InventoryLocation::where('key', 'pantry')->firstOrFail();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    $token = mcpConnect($users[0], $family->id, ['inventory' => 'write'])['access_token'];

    [$err, $got] = mcpTool($token, 'inventory_receive', [
        'product_public_id' => $product->public_id,
        'quantity' => '2.5',
        'location_id' => $pantry->id,
        'idempotency_key' => 'mcp-r1',
    ]);
    expect($err)->toBeFalse()->and($got['quantity'])->toBe('2.5');

    [$err] = mcpTool($token, 'inventory_receive', [
        'product_public_id' => $product->public_id,
        'quantity' => '2.5',
        'location_id' => $pantry->id,
        'idempotency_key' => 'mcp-r1',
    ]);
    expect($err)->toBeFalse()->and(InventoryStock::onHand($product->fresh()))->toBe('2.5');

    [$err] = mcpTool($token, 'inventory_consume', [
        'product_public_id' => $product->public_id,
        'quantity' => '9',
        'idempotency_key' => 'mcp-c-bad',
    ]);
    expect($err)->toBeTrue();

    $batchId = InventoryStock::snapshot($product->fresh())['balances'][0]['batchId'];
    [$err] = mcpTool($token, 'inventory_transfer', [
        'product_public_id' => $product->public_id,
        'quantity' => '1',
        'from_location_id' => $pantry->id,
        'to_location_id' => $fridge->id,
        'batch_id' => $batchId,
        'idempotency_key' => 'mcp-t1',
    ]);
    expect($err)->toBeFalse();

    [$err] = mcpTool($token, 'inventory_transfer', [
        'product_public_id' => $product->public_id,
        'quantity' => '1',
        'from_location_id' => $pantry->id,
        'to_location_id' => 999999,
        'batch_id' => $batchId,
        'idempotency_key' => 'mcp-t-bad',
    ]);
    expect($err)->toBeTrue();

    [$err] = mcpTool($token, 'inventory_waste', [
        'product_public_id' => $product->public_id,
        'quantity' => '0.5',
        'reason' => 'spilled',
        'location_id' => $fridge->id,
        'idempotency_key' => 'mcp-w1',
    ]);
    expect($err)->toBeFalse();

    $movement = InventoryMovement::query()->where('idempotency_key', 'mcp-w1')->firstOrFail();
    [$err] = mcpTool($token, 'inventory_reverse_movement', [
        'movement_id' => $movement->id,
        'confirm' => false,
        'idempotency_key' => 'mcp-rev-no',
    ]);
    expect($err)->toBeTrue();
    [$err] = mcpTool($token, 'inventory_reverse_movement', [
        'movement_id' => $movement->id,
        'confirm' => true,
        'idempotency_key' => 'mcp-rev',
    ]);
    expect($err)->toBeFalse();
});

it('refuses expired consume without confirmation and hides another family product', function () {
    [$family, $users] = mcpFamily(['inventory']);
    CurrentFamily::set($family->id);
    InventoryLocation::ensureDefaults($family->id);
    $item = InventoryItem::create(['name' => 'Ham', 'quantity' => 2, 'unit' => 'pieces', 'location' => 'fridge', 'expires_at' => now()->subDay()]);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $token = mcpConnect($users[0], $family->id, ['inventory' => 'write'])['access_token'];
    [$err] = mcpTool($token, 'inventory_consume', [
        'product_public_id' => $product->public_id,
        'quantity' => '1',
        'idempotency_key' => 'exp-c',
    ]);
    expect($err)->toBeTrue();

    [$other] = mcpFamily(['inventory']);
    CurrentFamily::set($other->id);
    InventoryLocation::ensureDefaults($other->id);
    $theirs = InventoryItem::create(['name' => 'Coffee', 'quantity' => 1, 'unit' => 'packs']);
    $foreign = InventoryProduct::query()->where('legacy_item_id', $theirs->id)->firstOrFail();
    [$err] = mcpTool($token, 'inventory_receive', [
        'product_public_id' => $foreign->public_id,
        'quantity' => '1',
        'idempotency_key' => 'cross',
    ]);
    expect($err)->toBeTrue();
});

it('hides inventory tools from a teen token and a disabled module', function () {
    [$family, $users] = mcpFamily(['inventory']);
    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);
    $this->actingAs($teen)->withSession(['active_family_id' => $family->id])->get('/m/inventory')->assertNotFound();
    foreach (app('router')->getRoutes() as $route) {
        $route->flushController();
    }
    auth()->forgetGuards();
    auth()->shouldUse('web');
    $clientId = mcpClient();
    [$query] = mcpAuthorizeQuery($clientId);
    $this->actingAs($teen, 'web')->get("/oauth/authorize?{$query}")->assertOk();
    $teenConsent = $this->actingAs($teen, 'web')->post('/oauth/authorize', [
        'auth_token' => session('authToken'), 'family_id' => $family->id, 'access' => ['inventory' => 'write'],
    ])->assertRedirect();
    parse_str((string) parse_url((string) $teenConsent->headers->get('Location'), PHP_URL_QUERY), $teenParams);
    expect($teenParams)->not->toHaveKey('code');

    $token = mcpConnect($users[0], $family->id, ['inventory' => 'read'])['access_token'];
    expect(mcpToolNames($token))->toContain('inventory_list');
    app(ModuleRegistry::class)->disable('inventory', $family->id);
    expect(mcpToolNames($token))->not->toContain('inventory_list')
        ->and(mcpToolNames($token))->not->toContain('inventory_lookup_barcode');
});

it('converts packages, rejects inexact quantities and archived stock targets', function () {
    [$family, $users] = mcpFamily(['inventory']);
    CurrentFamily::set($family->id);
    InventoryLocation::ensureDefaults($family->id);
    $item = InventoryItem::create(['name' => 'Flour', 'quantity' => 0, 'unit' => 'g', 'location' => 'pantry']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $pack = $product->packages()->create([
        'name' => '1 kg bag',
        'purchase_unit_id' => $product->default_purchase_unit_id ?? $product->stock_unit_id,
        'stock_quantity' => '1000',
    ]);
    $pantry = InventoryLocation::where('key', 'pantry')->firstOrFail();
    $token = mcpConnect($users[0], $family->id, ['inventory' => 'write'])['access_token'];

    [$err, $got] = mcpTool($token, 'inventory_receive', [
        'product_public_id' => $product->public_id,
        'quantity' => '1',
        'package_id' => $pack->id,
        'packages' => '2',
        'location_id' => $pantry->id,
        'idempotency_key' => 'pkg-r1',
    ]);
    expect($err)->toBeFalse()->and(InventoryStock::onHand($product->fresh()))->toBe('2000');

    [$err] = mcpTool($token, 'inventory_receive', [
        'product_public_id' => $product->public_id,
        'quantity' => '1.23456789',
        'location_id' => $pantry->id,
        'idempotency_key' => 'bad-qty',
    ]);
    expect($err)->toBeTrue();

    [$err, $precise] = mcpTool($token, 'inventory_receive', [
        'product_public_id' => $product->public_id,
        'quantity' => '1.000001',
        'location_id' => $pantry->id,
        'idempotency_key' => 'precise-qty',
    ]);
    expect($err)->toBeFalse()
        ->and($precise['on_hand'])->toBe('2001.000001')
        ->and($precise['quantity'] ?? $precise['on_hand'])->toBe('2001.000001');

    [$err, $gotItem] = mcpTool($token, 'inventory_get', ['item_id' => $item->id]);
    expect($err)->toBeFalse()
        ->and($gotItem['quantity_exact'])->toBe('2001.000001')
        ->and($gotItem['quantity'])->toBe('2001.000001');

    $product->update(['archived_at' => now()]);
    [$err] = mcpTool($token, 'inventory_consume', [
        'product_public_id' => $product->public_id,
        'quantity' => '1',
        'idempotency_key' => 'arch-c',
    ]);
    expect($err)->toBeTrue();

    $product->update(['archived_at' => null]);
    $pantry->update(['archived_at' => now()]);
    [$err] = mcpTool($token, 'inventory_receive', [
        'product_public_id' => $product->public_id,
        'quantity' => '1',
        'location_id' => $pantry->id,
        'idempotency_key' => 'arch-l',
    ]);
    expect($err)->toBeTrue();
});

it('does not leak private shopping list names through inventory lookup', function () {
    [$family, $users] = mcpFamily(['inventory', 'shopping'], 2);
    CurrentFamily::set($family->id);
    InventoryLocation::ensureDefaults($family->id);
    $item = InventoryItem::create(['name' => 'Milk', 'quantity' => 1, 'unit' => 'L']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    InventoryBarcodes::register($product, '4006381333931', 'ean13');
    $list = ShoppingList::createFor($users[0], ['name' => 'Secret gifts'], 'private');
    ShoppingItem::create(['shopping_list_id' => $list->id, 'name' => 'Milk', 'quantity' => '1', 'created_by' => $users[0]->id]);
    $token = mcpConnect($users[1], $family->id, ['inventory' => 'read'])['access_token'];
    [, $got] = mcpTool($token, 'inventory_lookup_barcode', ['code' => '4006381333931']);
    expect(json_encode($got))->not->toContain('Secret gifts');
});
