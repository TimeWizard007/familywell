<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\ExactQty;

// Not #[IsIdempotent]: a relative `change` applied twice moves the stock twice.
class AdjustQuantity extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_adjust_quantity';

    protected string $description = 'Use this when the user used up or restocked some of an item. Send `change` (negative = used, positive = restocked, in the item\'s unit) or `quantity` (the new total after counting). The change is logged in the item\'s history.';

    protected string $title = 'Adjust stock quantity';

    public function schema(JsonSchema $schema): array
    {
        return [
            'item_id' => $schema->integer()->description('Stock item id, from inventory_list.')->required(),
            'change' => $schema->string()->description('Signed exact decimal string, e.g. "-1" for one used, "6" for six bought. JSON numbers remain accepted.'),
            'quantity' => $schema->string()->description('The new total in stock as an exact decimal string (instead of change). JSON numbers remain accepted.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'item_id' => ['required', 'integer'],
            'change' => ['nullable', 'required_without:quantity', 'prohibits:quantity'],
            'quantity' => ['nullable', 'required_without:change'],
        ]);
        $item = InventoryData::item($data['item_id']);
        if (! $item) {
            return $this->notFound('Item');
        }

        $current = $item->authoritativeQuantity() ?? '0';
        if (isset($data['quantity'])) {
            $after = ExactQty::fromInput($data['quantity']);
        } else {
            $rawChange = $data['change'];
            if (is_int($rawChange)) {
                $signed = ExactQty::signed((string) $rawChange);
            } elseif (is_float($rawChange)) {
                $signed = ExactQty::signed(rtrim(rtrim(sprintf('%.6F', $rawChange), '0'), '.') ?: '0');
            } else {
                $signed = ExactQty::signed((string) $rawChange);
            }
            $negative = ExactQty::isNegative($signed);
            $magnitude = ExactQty::abs($signed);
            $after = $negative ? ExactQty::sub($current, $magnitude) : ExactQty::add($current, $magnitude);
        }
        if (ExactQty::isNegative($after)) {
            return Response::error("Only {$current} {$item->unit} of {$item->name} in stock, so it cannot go down by ".ExactQty::abs((string) $data['change']).'.');
        }
        $item->setQuantity($after, $this->user()->id);

        return Response::structured(InventoryData::payload($item->fresh()));
    }
}
