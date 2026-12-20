<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryStock;

class Waste extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_waste';

    protected string $description = 'Use this when stock is discarded. Requires a reason, an exact quantity string and idempotency_key. Expired stock may be wasted.';

    protected string $title = 'Waste stock';

    public function schema(JsonSchema $schema): array
    {
        return [
            'product_public_id' => $schema->string()->description('Product public id.')->required(),
            'quantity' => $schema->string()->description('Exact decimal string in the product stock unit.')->required(),
            'reason' => $schema->string()->description('Why the stock is being discarded.')->required(),
            'location_id' => $schema->integer()->description('Location to waste from. Omit to use the default location.'),
            'idempotency_key' => $schema->string()->description('Unique key so a repeated call does not waste twice.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'product_public_id' => ['required', 'string'],
            'quantity' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:255'],
            'location_id' => ['nullable', 'integer'],
            'idempotency_key' => ['required', 'string', 'max:80'],
        ]);
        $product = InventoryData::product($data['product_public_id']);
        if (! $product) {
            return $this->notFound('Product');
        }
        $result = InventoryStock::operate($product, 'waste', $data, $this->user()->id);

        return Response::structured($result + InventoryData::productPayload($product->fresh()));
    }
}
