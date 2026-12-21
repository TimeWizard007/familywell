<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Inventory\InventoryCategory;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Shopping\SharedProductCategories;

#[IsReadOnly]
class ListItems extends Tool
{
    protected string $module = 'inventory';

    protected string $name = 'inventory_list';

    protected ?string $app = 'inventory';

    protected string $description = 'Use this when the user asks what the household has in stock, or how much of something is left. Returns items with quantity, unit and state, filtered by state, category, location or name, plus the family\'s category and location keys. Read-only.';

    protected string $title = 'List stock items';

    public function schema(JsonSchema $schema): array
    {
        return [
            'state' => $schema->string()->enum([...InventoryItem::STATES, 'needs_attention', 'needs_replenishing'])
                ->description('needs_attention = expired/empty/expiring/low; needs_replenishing = low/empty (what buying more fixes).'),
            'category' => $schema->string()->description('Category key. After the shared-taxonomy upgrade, a bare household filter is rejected; send supplies or household with category_contract.'),
            'category_contract' => $schema->string()->description('canonical or legacy. Required when category is the ambiguous key household on a migrated family.'),
            'location' => $schema->string()->description('Location key.'),
            'warehouse_id' => $schema->integer()->description('Optional warehouse id. Location keys still work without it.'),
            'search' => $schema->string()->description('Part of the item name.'),
        ] + $this->pageSchema($schema);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $q = InventoryItem::query()->orderBy('name');
        if ($v = $request->get('category')) {
            InventoryCategory::ensureDefaults();
            $familyId = (int) CurrentFamily::id();
            $canonical = SharedProductCategories::canonicalKey(
                $familyId,
                (string) $v,
                'inventory',
                $request->get('category_contract')
            );
            $q->where('category', $canonical ?: (string) $v);
        }
        if ($v = $request->get('location')) {
            $q->where('location', $v);
        }
        if ($warehouseId = $request->get('warehouse_id')) {
            $keys = InventoryLocation::query()->where('warehouse_id', (int) $warehouseId)->pluck('key');
            $q->whereIn('location', $keys);
        }
        if ($s = trim((string) $request->get('search'))) {
            $q->where('name', 'like', '%'.addcslashes($s, '%_\\').'%');
        }

        // State is derived in PHP (one source of truth, InventoryItem::state()), so it filters the
        // collection, not the query. ponytail: in-memory, fine for household-sized stock.
        $state = $request->get('state');
        $items = $q->get()->filter(fn (InventoryItem $i) => match ($state) {
            null, '' => true,
            'needs_attention' => $i->needsAttention(),
            'needs_replenishing' => $i->wantsReplenishment(),
            default => $i->state() === $state,
        })->values();
        $page = $this->page($items, $request);

        return Response::structured([
            'items' => $page['items']->map(fn (InventoryItem $i) => InventoryData::payload($i))->values(),
            'next_cursor' => $page['next_cursor'],
            'categories' => InventoryCategory::forFamily()->pluck('name', 'key'),
            'locations' => InventoryLocation::forFamily()->pluck('name', 'key'),
        ]);
    }
}
