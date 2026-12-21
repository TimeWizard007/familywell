<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryWarehouse;
use Modules\Inventory\InventoryWarehouseCatalog;

#[IsReadOnly]
class GetWarehouse extends Tool
{
    protected string $module = 'inventory';

    protected string $name = 'inventory_get_warehouse';

    protected ?string $app = 'inventory';

    protected string $description = 'Use this when the user asks what is in one warehouse. Send warehouse_id or public_id. Read-only.';

    protected string $title = 'Get warehouse';

    public function schema(JsonSchema $schema): array
    {
        return [
            'warehouse_id' => $schema->integer()->description('Warehouse id.'),
            'public_id' => $schema->string()->description('Warehouse public id.'),
        ] + $this->pageSchema($schema);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'warehouse_id' => ['nullable', 'integer'],
            'public_id' => ['nullable', 'string'],
        ]);
        $warehouse = null;
        if (! empty($data['warehouse_id'])) {
            $warehouse = InventoryWarehouse::query()->where('id', $data['warehouse_id'])->first();
        } elseif (! empty($data['public_id'])) {
            $warehouse = InventoryWarehouse::query()->where('public_id', $data['public_id'])->first();
        }
        if (! $warehouse) {
            return $this->notFound('Warehouse');
        }
        $page = $this->page(InventoryLocation::query()->where('warehouse_id', $warehouse->id)->orderBy('position')->orderBy('id'), $request);

        return Response::structured([
            'warehouse' => $warehouse->toPayload(),
            'locations' => $page['items']->map(fn (InventoryLocation $location) => [
                ...$location->toPayload(),
                'id' => $location->id,
                'breadcrumb' => InventoryWarehouseCatalog::breadcrumb($location),
            ])->values()->all(),
            'next_cursor' => $page['next_cursor'],
        ]);
    }
}
