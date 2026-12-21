<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryWarehouseCatalog;

#[IsReadOnly]
class ListLocations extends Tool
{
    protected string $module = 'inventory';

    protected string $name = 'inventory_list_locations';

    protected ?string $app = 'inventory';

    protected string $description = 'Use this when the user asks for storage locations. Optional warehouse_id filters the list. Existing clients can omit warehouse_id.';

    protected string $title = 'List locations';

    public function schema(JsonSchema $schema): array
    {
        return [
            'warehouse_id' => $schema->integer()->description('Optional warehouse id.'),
        ] + $this->pageSchema($schema);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $warehouseId = $request->get('warehouse_id');
        $query = InventoryLocation::query()->orderBy('position')->orderBy('id');
        if ($warehouseId) {
            $query->where('warehouse_id', (int) $warehouseId);
        } else {
            InventoryLocation::ensureDefaults();
            $query = InventoryLocation::query()->orderBy('position')->orderBy('id');
        }

        $page = $this->page($query, $request);

        return Response::structured([
            'locations' => $page['items']->map(fn (InventoryLocation $location) => [
                ...$location->toPayload(),
                'id' => $location->id,
                'breadcrumb' => InventoryWarehouseCatalog::breadcrumb($location),
            ])->values()->all(),
            'next_cursor' => $page['next_cursor'],
        ]);
    }
}
