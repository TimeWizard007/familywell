<?php

namespace Modules\Shopping\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

class AddItem extends Tool
{
    protected string $module = 'shopping';

    protected string $access = 'write';

    protected string $name = 'shopping_add_item';

    protected string $description = 'Use this when the user wants something put on a shopping list. The aisle is guessed automatically. If the same item is already on the list unbought it is still added, and `warning` says so, so you can tell the person or update the existing one. Optionally sets the shop to buy it at (`store`) and other shops that sell it (`alt_stores`).';

    protected string $title = 'Add shopping item';

    public function schema(JsonSchema $schema): array
    {
        return [
            'list_id' => $schema->integer()->description('Shopping list id, from shopping_list_shopping_lists.')->required(),
            'name' => $schema->string()->description('What to buy, e.g. "Milk".')->required(),
            'quantity' => $schema->string()->description('Free text, e.g. "2", "1 kg", "a bunch". Omit every quantity field to store 1 pcs. An empty quantity is stored as empty.'),
            'quantity_mode' => $schema->string()->description('structured stores quantity_amount and quantity_unit and rewrites quantity. text stores quantity and clears structured fields. Omit for the free-text quantity.'),
            'quantity_amount' => $schema->string()->description('Decimal amount when quantity_mode is structured. Comma or dot, e.g. "1,5".'),
            'quantity_unit' => $schema->string()->description('Stable unit key when quantity_mode is structured: pcs, pkg, multipack, kg, g, l, ml, bottle, can, jar, carton, bunch, roll, pair, bag, sachet, tray, tube, set, portion, or a family custom unit slug. Omit on create to default to pcs. Send null for no unit.')->nullable(),
            'note' => $schema->string()->description('Short note, e.g. "lactose-free".'),
            'store' => $schema->string()->description('Primary shop to buy it at, e.g. "Lidl". Omit to inherit the list\'s shop.'),
            'alt_stores' => $schema->array()->items($schema->string())->description('Other shops that also sell it, e.g. ["Kaufland", "Mega Image"].'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'list_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'quantity' => ['nullable', 'string', 'max:60'],
            'quantity_mode' => ['nullable', 'in:structured,text'],
            'quantity_amount' => ['nullable', 'string', 'max:24'],
            'quantity_unit' => ['nullable', 'string', 'max:60'],
            'note' => ['nullable', 'string', 'max:255'],
            // Same rules as the web add sheet (ShoppingController::storeItem / storeShopItem).
            'store' => ['nullable', 'string', 'max:120'],
            'alt_stores' => ['nullable', 'array'],
            'alt_stores.*' => ['string', 'max:120'],
        ]);
        $user = $this->user();
        $list = ShoppingData::list($user, $data['list_id']);
        if (! $list) {
            return $this->notFound('List');
        }

        foreach (['quantity', 'quantity_mode', 'quantity_amount', 'quantity_unit'] as $key) {
            if (! array_key_exists($key, $request->all())) {
                unset($data[$key]);
            }
        }

        [$item, $dup] = ShoppingData::addItem($user, $list, $data);

        return Response::structured(ShoppingData::itemPayload($item->fresh()) + ($dup ? [
            'warning' => "{$dup->name} was already on this list (item {$dup->id}".($dup->quantity ? ", quantity {$dup->quantity}" : '').').',
        ] : []));
    }
}
