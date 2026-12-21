<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryProduct;

#[IsDestructive]
class DeleteItem extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_delete_item';

    protected string $description = 'Use this when the user wants to stop tracking a stock item. The item and its history go to the trash and can be restored for 30 days with inventory_restore. A shopping-list row it added stays on that list.';

    protected string $title = 'Delete stock item';

    public function schema(JsonSchema $schema): array
    {
        return ['item_id' => $schema->integer()->description('Stock item id, from inventory_list.')->required()];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $item = InventoryData::item($request->get('item_id'));
        if (! $item) {
            return $this->notFound('Item');
        }
        $product = $item->product_id ? InventoryProduct::query()->find($item->product_id) : InventoryProduct::query()->where('legacy_item_id', $item->id)->first();
        if ($product) {
            InventoryAssets::assertNoPossessed($product);
        }
        $item->delete(); // same as the web delete (30-day trash)

        return Response::structured(['deleted' => true, 'item_id' => $item->id, 'name' => $item->name]);
    }
}
