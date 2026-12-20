<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryStock;

class Transfer extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_transfer';

    protected string $description = 'Use this when stock moves from one location to another. Requires from_location_id, to_location_id, batch_id, an exact quantity string and idempotency_key.';

    protected string $title = 'Transfer stock';

    public function schema(JsonSchema $schema): array
    {
        return [
            'product_public_id' => $schema->string()->description('Product public id.')->required(),
            'quantity' => $schema->string()->description('Exact decimal string in the product stock unit.')->required(),
            'from_location_id' => $schema->integer()->description('Source location id.')->required(),
            'to_location_id' => $schema->integer()->description('Destination location id.')->required(),
            'batch_id' => $schema->integer()->description('Batch id to move.')->required(),
            'idempotency_key' => $schema->string()->description('Unique key so a repeated call does not transfer twice.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'product_public_id' => ['required', 'string'],
            'quantity' => ['required', 'string'],
            'from_location_id' => ['required', 'integer'],
            'to_location_id' => ['required', 'integer'],
            'batch_id' => ['required', 'integer'],
            'idempotency_key' => ['required', 'string', 'max:80'],
        ]);
        $product = InventoryData::product($data['product_public_id']);
        if (! $product) {
            return $this->notFound('Product');
        }
        $result = InventoryStock::operate($product, 'transfer', $data, $this->user()->id);

        return Response::structured($result + InventoryData::productPayload($product->fresh()));
    }
}
