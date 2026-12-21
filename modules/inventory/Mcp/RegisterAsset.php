<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAssets;

class RegisterAsset extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_register_asset';

    protected string $description = 'Use this when the user wants to register one or more identical individually tracked assets. Receives integer piece stock in the same operation. Requires idempotency_key. Serial numbers are optional.';

    protected string $title = 'Register asset';

    public function schema(JsonSchema $schema): array
    {
        return [
            'product_public_id' => $schema->string()->description('Asset-tracked product public id.')->required(),
            'location_id' => $schema->integer()->description('Physical location id.')->required(),
            'count' => $schema->integer()->description('Number of identical instances when assets is omitted.'),
            'serial_number' => $schema->string()->description('Optional serial for a single instance.'),
            'asset_tag' => $schema->string()->description('Optional family-unique asset tag for a single instance.'),
            'name' => $schema->string()->description('Optional friendly asset name.'),
            'condition' => $schema->string()->description('Optional condition.'),
            'notes' => $schema->string()->description('Optional notes.'),
            'idempotency_key' => $schema->string()->description('Unique key so a repeated call does not register twice.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'product_public_id' => ['required', 'string'],
            'location_id' => ['required', 'integer'],
            'count' => ['nullable', 'integer', 'min:1', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:120'],
            'asset_tag' => ['nullable', 'string', 'max:80'],
            'name' => ['nullable', 'string', 'max:120'],
            'condition' => ['nullable', 'string'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['required', 'string', 'max:80'],
        ]);
        $product = InventoryData::product($data['product_public_id']);
        if (! $product) {
            return $this->notFound('Product');
        }

        return Response::structured(InventoryAssets::register($product, $data, $this->user()->id));
    }
}
