<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryConflictException;
use Modules\Inventory\InventoryStock;

class Consume extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_consume';

    protected string $description = 'Use this when the household used some stock. Quantity is an exact decimal string. FEFO applies unless batches are listed. If any selected batch is expired, use_expired must be true. Requires idempotency_key.';

    protected string $title = 'Consume stock';

    public function schema(JsonSchema $schema): array
    {
        return [
            'product_public_id' => $schema->string()->description('Product public id.')->required(),
            'quantity' => $schema->string()->description('Exact decimal string.')->required(),
            'location_id' => $schema->integer()->description('Location to consume from. Omit to use FEFO across locations.'),
            'use_expired' => $schema->boolean()->description('Must be true to consume expired stock.'),
            'idempotency_key' => $schema->string()->description('Unique key so a repeated call does not consume twice.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'product_public_id' => ['required', 'string'],
            'quantity' => ['required', 'string'],
            'location_id' => ['nullable', 'integer'],
            'use_expired' => ['sometimes', 'boolean'],
            'idempotency_key' => ['required', 'string', 'max:80'],
        ]);
        $product = InventoryData::product($data['product_public_id']);
        if (! $product) {
            return $this->notFound('Product');
        }
        try {
            $result = InventoryStock::operate($product, 'consume', $data, $this->user()->id);
        } catch (InventoryConflictException $e) {
            return Response::error($e->getMessage());
        }

        return Response::structured($result + InventoryData::productPayload($product->fresh()));
    }
}
