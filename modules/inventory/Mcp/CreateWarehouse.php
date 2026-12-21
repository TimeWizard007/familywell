<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use App\Models\Family;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryWarehouse;
use Modules\Inventory\InventoryWarehouseCatalog;

class CreateWarehouse extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_create_warehouse';

    protected ?string $app = 'inventory';

    protected string $description = 'Use this when an adult administrator adds a warehouse. A new warehouse may start empty.';

    protected string $title = 'Create warehouse';

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Warehouse name.')->required(),
            'description' => $schema->string()->description('Optional description.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $this->user();
        abort_unless($user && $user->can('manageMembers', Family::findOrFail(CurrentFamily::id())), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);
        InventoryWarehouseCatalog::ensure();
        $warehouse = InventoryWarehouse::query()->create([
            'name' => trim($data['name']),
            'description' => $data['description'] ?? null,
            'position' => ((int) InventoryWarehouse::query()->max('position')) + 1,
            'is_default' => false,
        ]);
        InventoryWarehouseCatalog::broadcastChanged();

        return Response::structured(['warehouse' => $warehouse->toPayload()]);
    }
}
