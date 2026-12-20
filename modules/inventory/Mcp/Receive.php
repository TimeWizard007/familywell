<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryStock;

class Receive extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_receive';

    protected string $description = 'Use this when the user put stock onto a shelf. Quantity is an exact decimal string in the product stock unit, or packages of a known package_id. Requires idempotency_key. Does not change shopping lists.';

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
        ]);
        $product = InventoryData::product($data['product_public_id']);
        if (! $product) {
            return $this->notFound('Product');
        }
        $result = InventoryStock::operate($product, 'receipt', $data, $this->user()->id);

        return Response::structured($result + InventoryData::productPayload($product->fresh()));
    }
}
