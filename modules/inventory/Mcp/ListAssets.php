<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryLocation;

class ListAssets extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'read';

    protected string $name = 'inventory_list_assets';

    protected string $description = 'Use this when the user asks which individually tracked household assets they have. Optional filters: product_public_id, status, location_id, warehouse_id. Read-only.';

    protected string $title = 'List assets';

    public function schema(JsonSchema $schema): array
    {
        return [
            'product_public_id' => $schema->string()->description('Catalog product public id.'),
            'status' => $schema->string()->description('Lifecycle status.'),
            'location_id' => $schema->integer()->description('Physical location id.'),
            'warehouse_id' => $schema->integer()->description('Warehouse id.'),
        ] + $this->pageSchema($schema);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'product_public_id' => ['nullable', 'string'],
            'status' => ['nullable', 'string'],
            'location_id' => ['nullable', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
        ]);
        $page = $this->page(InventoryAsset::query()->with(['product', 'location'])
            ->when($data['product_public_id'] ?? null, fn ($q, $id) => $q->whereHas('product', fn ($p) => $p->where('public_id', $id)))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['location_id'] ?? null, fn ($q, $id) => $q->where('location_id', $id))
            ->when($data['warehouse_id'] ?? null, function ($q, $id) {
                $locationIds = InventoryLocation::query()->where('warehouse_id', $id)->pluck('id');
                $q->whereIn('location_id', $locationIds);
            })
            ->orderBy('id'), $request);
        $rows = $page['items']->map(fn (InventoryAsset $asset) => InventoryAssets::payload($asset))->values()->all();

        return Response::structured(['assets' => $rows, 'next_cursor' => $page['next_cursor']]);
    }
}
