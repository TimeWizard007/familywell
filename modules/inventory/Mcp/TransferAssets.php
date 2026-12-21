<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryProduct;

class TransferAssets extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_transfer_assets';

    protected string $description = 'Use this when the user wants to move selected possessed assets of one product to another location. Requires asset_ids, to_location_id and idempotency_key.';

    protected string $title = 'Transfer assets';

    public function schema(JsonSchema $schema): array
    {
        return [
            'asset_ids' => $schema->array()->description('Internal asset ids.')->required(),
            'to_location_id' => $schema->integer()->description('Destination location id.')->required(),
            'idempotency_key' => $schema->string()->description('Unique key so a repeated call does not transfer twice.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'asset_ids' => ['required', 'array', 'min:1'],
            'asset_ids.*' => ['integer'],
            'to_location_id' => ['required', 'integer'],
            'idempotency_key' => ['required', 'string', 'max:80'],
        ]);
        $first = InventoryAsset::query()->where('id', $data['asset_ids'][0])->first();
        if (! $first) {
            return $this->notFound('Asset');
        }
        $product = InventoryProduct::query()->find($first->product_id);
        if (! $product) {
            return $this->notFound('Product');
        }

        return Response::structured(InventoryAssets::transfer($product, $data, $this->user()->id));
    }
}
