<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Inventory\InventoryWarehouse;

#[IsReadOnly]
class ListWarehouses extends Tool
{
    protected string $module = 'inventory';

    protected string $name = 'inventory_list_warehouses';

    protected ?string $app = 'inventory';

    protected string $description = 'Use this when the user asks which warehouses the household has. Read-only.';

    protected string $title = 'List warehouses';

    public function schema(JsonSchema $schema): array
    {
        return [
            'include_archived' => $schema->boolean()->description('Include archived warehouses.'),
        ] + $this->pageSchema($schema);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $include = (bool) $request->get('include_archived', false);
        $page = $this->page(collect(InventoryWarehouse::payloadFor(null, $include)), $request);

        return Response::structured([
            'warehouses' => $page['items']->values()->all(),
            'next_cursor' => $page['next_cursor'],
        ]);
    }
}
