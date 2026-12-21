<?php

use App\Support\Tenancy\CurrentFamily;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssetDocument;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryPurchases;
use Modules\Inventory\InventoryShoppingOccurrence;
use Modules\Inventory\InventoryStock;
use Modules\Shopping\Quantity;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

function assetMcpFamily(): array
{
    [$family, $users] = mcpFamily(['inventory', 'shopping']);
    CurrentFamily::set($family->id);
    InventoryLocation::ensureDefaults($family->id);
    $token = mcpConnect($users[0], $family->id, ['inventory' => 'write', 'shopping' => 'write'])['access_token'];

    return [$family, $users, $token];
}

function assetMcpProduct(string $name = 'SSD'): InventoryProduct
{
    $item = InventoryItem::create(['name' => $name, 'quantity' => null, 'unit' => 'pieces', 'location' => 'office']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $product->update(['tracking_mode' => 'asset', 'auto_replenish' => false]);

    return $product->fresh();
}

it('refuses quantity-only MCP receive for an asset product and registers identified instances from a shopping occurrence', function () {
    [, $users, $token] = assetMcpFamily();
    $product = assetMcpProduct();
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    $list = ShoppingList::create(['name' => 'Shop', 'created_by' => $users[0]->id]);
    $shop = ShoppingItem::create([
        'shopping_list_id' => $list->id,
        'name' => $product->name,
        'created_by' => $users[0]->id,
        'inventory_product_id' => $product->id,
        'quantity_mode' => Quantity::STRUCTURED,
        'quantity_amount' => '2',
        'quantity_unit' => 'pcs',
        'quantity' => '2 pcs',
        'bought' => true,
        'bought_at' => now(),
    ]);
    InventoryPurchases::recordPurchase($shop->fresh());
    $occurrence = InventoryShoppingOccurrence::query()->where('shopping_item_id', $shop->id)->firstOrFail();

    [$err] = mcpTool($token, 'inventory_receive', [
        'product_public_id' => $product->public_id,
        'quantity' => '2',
        'location_id' => $office->id,
        'idempotency_key' => 'qty-only',
        'occurrence_id' => $occurrence->id,
    ]);
    expect($err)->toBeTrue()
        ->and(InventoryAsset::query()->count())->toBe(0)
        ->and(InventoryStock::onHand($product->fresh()) ?? '0')->toBe('0');

    [$err, $got] = mcpTool($token, 'inventory_receive', [
        'product_public_id' => $product->public_id,
        'quantity' => '2',
        'count' => 2,
        'location_id' => $office->id,
        'idempotency_key' => 'asset-putaway',
        'occurrence_id' => $occurrence->id,
    ]);
    expect($err)->toBeFalse()
        ->and(InventoryAsset::query()->count())->toBe(2)
        ->and(InventoryStock::onHand($product->fresh()))->toBe('2')
        ->and($occurrence->fresh()->status)->toBe('complete');

    [$err] = mcpTool($token, 'inventory_receive', [
        'product_public_id' => $product->public_id,
        'quantity' => '2',
        'count' => 2,
        'location_id' => $office->id,
        'idempotency_key' => 'asset-putaway',
        'occurrence_id' => $occurrence->id,
    ]);
    expect($err)->toBeFalse()->and(InventoryAsset::query()->count())->toBe(2);
    unset($got);
});

it('lists assets with a cursor beyond the first page and keeps get_asset free of spending and document paths', function () {
    [, $users, $token] = assetMcpFamily();
    $product = assetMcpProduct('Bulk');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    for ($i = 0; $i < 101; $i++) {
        InventoryAssets::register($product, [
            'location_id' => $office->id,
            'name' => 'Unit '.$i,
            'idempotency_key' => 'mcp-'.$i,
        ], $users[0]->id);
    }
    [$err, $page] = mcpTool($token, 'inventory_list_assets', ['limit' => 100]);
    expect($err)->toBeFalse()
        ->and($page['assets'])->toHaveCount(100)
        ->and($page['next_cursor'])->not->toBeNull();
    [$err, $rest] = mcpTool($token, 'inventory_list_assets', ['limit' => 100, 'cursor' => $page['next_cursor']]);
    expect($err)->toBeFalse()
        ->and($rest['assets'])->toHaveCount(1)
        ->and($rest['next_cursor'])->toBeNull();

    $asset = InventoryAsset::query()->orderBy('id')->firstOrFail();
    $asset->forceFill(['purchase_amount' => 19900, 'purchase_currency' => 'PLN'])->save();
    [$err, $got] = mcpTool($token, 'inventory_get_asset', ['asset_public_id' => $asset->public_id]);
    expect($err)->toBeFalse()
        ->and($got)->not->toHaveKey('spends')
        ->and($got)->not->toHaveKey('conversion')
        ->and(json_encode($got))->not->toContain('storage_name')
        ->and($got['purchaseAmount'] ?? null)->toBe(19900);

    for ($i = 0; $i < 51; $i++) {
        InventoryAssetDocument::query()->create([
            'family_id' => $asset->family_id,
            'asset_id' => $asset->id,
            'public_id' => str_pad((string) $i, 32, 'd', STR_PAD_LEFT),
            'category' => 'manual',
            'title' => 'MCP manual '.$i,
            'storage_name' => 'mcp'.$i.'.pdf',
            'mime' => 'application/pdf',
            'byte_size' => 12,
            'sha256' => str_repeat('b', 64),
            'uploaded_by' => $users[0]->id,
        ]);
    }
    [$err, $docs] = mcpTool($token, 'inventory_get_asset', ['asset_public_id' => $asset->public_id, 'limit' => 50]);
    expect($err)->toBeFalse()
        ->and($docs['documents'])->toHaveCount(50)
        ->and($docs['documents_next_cursor'])->not->toBeNull()
        ->and($docs['maintenance_next_cursor'] ?? null)->toBeNull();
    [$err, $rest] = mcpTool($token, 'inventory_get_asset', [
        'asset_public_id' => $asset->public_id,
        'limit' => 50,
        'documents_cursor' => $docs['documents_next_cursor'],
    ]);
    expect($err)->toBeFalse()
        ->and($rest['documents'])->toHaveCount(1)
        ->and($rest['documents_next_cursor'])->toBeNull();
});

it('hides another family asset and refuses a generic quantity mutation on an asset product', function () {
    [, $users, $token] = assetMcpFamily();
    $product = assetMcpProduct();
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    [$err, $registered] = mcpTool($token, 'inventory_register_asset', [
        'product_public_id' => $product->public_id,
        'location_id' => $office->id,
        'count' => 1,
        'idempotency_key' => 'reg-1',
    ]);
    expect($err)->toBeFalse();
    $publicId = $registered['assets'][0]['id'] ?? InventoryAsset::query()->value('public_id');

    [$err] = mcpTool($token, 'inventory_adjust_quantity', [
        'item_id' => $product->legacy_item_id,
        'change' => '1',
    ]);
    expect($err)->toBeTrue()->and(InventoryStock::onHand($product->fresh()))->toBe('1');

    [$otherFamily, $otherUsers] = mcpFamily(['inventory']);
    CurrentFamily::set($otherFamily->id);
    InventoryLocation::ensureDefaults($otherFamily->id);
    $otherToken = mcpConnect($otherUsers[0], $otherFamily->id, ['inventory' => 'read'])['access_token'];
    [$err] = mcpTool($otherToken, 'inventory_get_asset', ['asset_public_id' => $publicId]);
    expect($err)->toBeTrue();
    unset($users);
});
