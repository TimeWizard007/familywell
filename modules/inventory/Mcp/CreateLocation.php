<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use App\Models\Family;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryLocationTree;
use Modules\Inventory\InventoryWarehouse;
use Modules\Inventory\InventoryWarehouseCatalog;

class CreateLocation extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_create_location';

    protected ?string $app = 'inventory';

    protected string $description = 'Use this when an adult administrator adds a storage location. warehouse_id is optional when parent_id already determines the warehouse.';

    protected string $title = 'Create location';

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Location name.')->required(),
            'warehouse_id' => $schema->integer()->description('Warehouse id. Optional when parent_id is set.'),
            'parent_id' => $schema->integer()->description('Parent location id.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $this->user();
        abort_unless($user && $user->can('manageMembers', Family::findOrFail(CurrentFamily::id())), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40'],
            'warehouse_id' => ['nullable', 'integer'],
            'parent_id' => ['nullable', 'integer'],
        ]);
        InventoryLocation::ensureDefaults();
        $existing = InventoryLocation::forFamily();
        $location = new InventoryLocation([
            'key' => InventoryLocation::makeKey($data['name'], (int) CurrentFamily::id()),
            'name' => trim($data['name']),
            'icon' => InventoryLocation::CUSTOM_ICON,
            'is_default' => false,
            'position' => ($existing->max('position') ?? 0) + 1,
            'family_id' => (int) CurrentFamily::id(),
            'warehouse_id' => $data['warehouse_id'] ?? InventoryWarehouse::defaultId(),
        ]);
        if (! empty($data['parent_id'])) {
            $parent = InventoryLocation::query()->find((int) $data['parent_id']);
            if ($parent) {
                $location->warehouse_id = $parent->warehouse_id;
            }
        }
        InventoryLocationTree::prepareCreate($location, isset($data['parent_id']) ? (int) $data['parent_id'] : null);
        if ($location->warehouse_id) {
            $warehouse = InventoryWarehouse::query()->where('id', $location->warehouse_id)->first();
            abort_unless($warehouse && ! $warehouse->archived_at, 422);
        }
        $location->save();
        InventoryWarehouseCatalog::broadcastChanged();

        return Response::structured(['location' => [...$location->toPayload(), 'id' => $location->id]]);
    }
}
