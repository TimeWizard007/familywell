<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssets;

class UpdateAsset extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_update_asset';

    protected string $description = 'Use this when the user wants to change an asset name, notes or condition. Status, location, serial number and asset tag stay unchanged.';

    protected string $title = 'Update asset';

    public function schema(JsonSchema $schema): array
    {
        return [
            'asset_public_id' => $schema->string()->description('Asset public id.')->required(),
            'name' => $schema->string()->description('Optional friendly name.'),
            'notes' => $schema->string()->description('Optional notes.'),
            'condition' => $schema->string()->description('Optional condition.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'asset_public_id' => ['required', 'string'],
            'name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'condition' => ['nullable', 'string'],
        ]);
        $asset = InventoryAsset::query()->where('public_id', $data['asset_public_id'])->first();
        if (! $asset) {
            return $this->notFound('Asset');
        }

        return Response::structured(InventoryAssets::updateMetadata($asset, $data));
    }
}
