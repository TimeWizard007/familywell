<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAssetCare;

class ListAssetWarranties extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'read';

    protected string $name = 'inventory_list_asset_warranties';

    protected string $description = 'Use this when the user asks which assets have warranty information, including active, expiring, expired or unknown warranties. Read-only.';

    protected string $title = 'List asset warranties';

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->description('all, active, expiring, expired, upcoming, unknown or none.'),
            'q' => $schema->string()->description('Optional search.'),
            'warehouse_id' => $schema->integer()->description('Warehouse id.'),
            'category' => $schema->string()->description('Product category key.'),
        ] + $this->pageSchema($schema);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'status' => ['nullable', 'string'],
            'q' => ['nullable', 'string'],
            'warehouse_id' => ['nullable', 'integer'],
            'category' => ['nullable', 'string'],
        ]);

        $page = $this->page(InventoryAssetCare::warrantyQuery($data['status'] ?? 'all', $data['q'] ?? null, $data['warehouse_id'] ?? null, $data['category'] ?? null), $request);

        return Response::structured([
            'assets' => $page['items']->map(fn ($asset) => InventoryAssetCare::payload($asset, $this->user()->id, false))->values()->all(),
            'next_cursor' => $page['next_cursor'],
        ]);
    }
}
