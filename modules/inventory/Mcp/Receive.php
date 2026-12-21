<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use App\Support\Translations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryReceipts;
use Modules\Inventory\InventoryShoppingOccurrence;
use Modules\Inventory\InventoryStock;
use Modules\Inventory\InventoryTracking;

class Receive extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_receive';

    protected string $description = 'Use this when the user put stock onto a shelf. Quantity is an exact decimal string in the product stock unit, or packages of a known package_id. Individually tracked products require asset instances or occurrence_id plus assets; generic quantity receive is refused. Requires idempotency_key. Does not change shopping lists.';

    protected string $title = 'Receive stock';

    public function schema(JsonSchema $schema): array
    {
        return [
            'product_public_id' => $schema->string()->description('Product public id.')->required(),
            'quantity' => $schema->string()->description('Exact stock quantity as a decimal string.')->required(),
            'location_id' => $schema->integer()->description('Destination location id.'),
            'expires_on' => $schema->string()->description('YYYY-MM-DD for a dated batch.'),
            'lot_code' => $schema->string()->description('Optional lot or batch code for this receipt.'),
            'package_id' => $schema->integer()->description('Known package id when receiving whole packages.'),
            'packages' => $schema->string()->description('Number of packages as a decimal string when package_id is set.'),
            'idempotency_key' => $schema->string()->description('Unique key so a repeated call does not receive twice.')->required(),
            'occurrence_id' => $schema->integer()->description('Shopping purchase occurrence id when putting away a bought item.'),
            'assets' => $schema->array()->description('Individual asset instances for an asset-tracked product. Each received piece needs one instance.'),
            'count' => $schema->integer()->description('Number of identical asset instances when assets is omitted.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'product_public_id' => ['required', 'string'],
            'quantity' => ['required', 'string'],
            'location_id' => ['nullable', 'integer'],
            'expires_on' => ['nullable', 'date'],
            'lot_code' => ['nullable', 'string', 'max:80'],
            'package_id' => ['nullable', 'integer'],
            'packages' => ['nullable', 'string'],
            'idempotency_key' => ['required', 'string', 'max:80'],
            'occurrence_id' => ['nullable', 'integer'],
            'assets' => ['nullable', 'array', 'max:100'],
            'count' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $product = InventoryData::product($data['product_public_id']);
        if (! $product) {
            return $this->notFound('Product');
        }
        if (InventoryTracking::isAsset($product)) {
            if (empty($data['assets']) && empty($data['count'])) {
                return Response::error(Translations::get('inventory.asset_receipt_required'));
            }
            if (! empty($data['occurrence_id'])) {
                $occurrence = InventoryShoppingOccurrence::query()->find((int) $data['occurrence_id']);
                if (! $occurrence) {
                    return $this->notFound('Occurrence');
                }
                $result = InventoryReceipts::receive($occurrence, $data, $this->user()->id);

                return Response::structured($result + InventoryData::productPayload($product->fresh()));
            }
            $result = InventoryAssets::register($product, $data, $this->user()->id);

            return Response::structured($result + InventoryData::productPayload($product->fresh()));
        }
        $result = InventoryStock::operate($product, 'receipt', $data, $this->user()->id);

        return Response::structured($result + InventoryData::productPayload($product->fresh()));
    }
}
