<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssetCare;

class ListAssetMaintenance extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'read';

    protected string $name = 'inventory_list_asset_maintenance';

    protected string $description = 'Use this when the user asks for the service history of one individually tracked asset. Read-only.';

    protected string $title = 'List asset maintenance';

    public function schema(JsonSchema $schema): array
    {
        return [
            'asset_public_id' => $schema->string()->description('Asset public id.')->required(),
        ] + $this->pageSchema($schema);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate(['asset_public_id' => ['required', 'string']]);
        $asset = InventoryAsset::query()->where('public_id', $data['asset_public_id'])->first();
        if (! $asset) {
            return $this->notFound('Asset');
        }
        $page = $this->page(InventoryAssetCare::maintenanceQuery($asset), $request);
        $plans = InventoryAssetCare::payload($asset->load(['product', 'location']), $this->user()->id, false)['plans'] ?? [];

        return Response::structured([
            'maintenance' => $page['items']->map(fn ($row) => InventoryAssetCare::maintenancePayload($row))->values()->all(),
            'plans' => $plans,
            'next_cursor' => $page['next_cursor'],
        ]);
    }
}
