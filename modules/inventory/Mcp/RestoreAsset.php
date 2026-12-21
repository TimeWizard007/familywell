<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssets;

class RestoreAsset extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_restore_asset';

    protected string $description = 'Use this when the user wants to restore ownership of a sold, disposed or lost asset. Purchase, warranty, documents and maintenance history stay with the original identity.';

    protected string $title = 'Restore asset ownership';

    public function schema(JsonSchema $schema): array
    {
        return [
            'asset_public_id' => $schema->string()->description('Asset public id.')->required(),
            'location_id' => $schema->integer()->description('Location to restore into.')->required(),
            'idempotency_key' => $schema->string()->description('Idempotency key.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'asset_public_id' => ['required', 'string'],
            'location_id' => ['required', 'integer'],
            'idempotency_key' => ['required', 'string', 'max:80'],
        ]);
        $asset = InventoryAsset::query()->where('public_id', $data['asset_public_id'])->first();
        if (! $asset) {
            return $this->notFound('Asset');
        }

        return Response::structured(InventoryAssets::restore($asset, $data, $this->user()->id));
    }
}
