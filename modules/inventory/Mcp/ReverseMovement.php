<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryStock;

#[IsDestructive]
class ReverseMovement extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_reverse_movement';

    protected string $description = 'Use this when the user wants to undo a posted stock movement. confirm must be true. Reversal is refused when the inverse would make stock negative or the movement cannot be reversed. Requires idempotency_key.';

    protected string $title = 'Reverse stock movement';

    public function schema(JsonSchema $schema): array
    {
        return [
            'movement_id' => $schema->integer()->description('Posted movement id to reverse.')->required(),
            'confirm' => $schema->boolean()->description('Must be true after the person confirms.')->required(),
            'idempotency_key' => $schema->string()->description('Unique key so a repeated call does not reverse twice.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'movement_id' => ['required', 'integer'],
            'confirm' => ['accepted'],
            'idempotency_key' => ['required', 'string', 'max:80'],
        ]);
        $row = InventoryMovement::query()->find($data['movement_id']);
        if (! $row) {
            return $this->notFound('Movement');
        }
        $product = InventoryProduct::withTrashed()->find($row->product_id);
        if (! $product) {
            return $this->notFound('Product');
        }
        $result = InventoryStock::operate($product, 'reverse', [
            'movement_id' => $row->id,
            'idempotency_key' => $data['idempotency_key'],
        ], $this->user()->id);

        return Response::structured($result + ['reversed_movement_id' => $row->id]);
    }
}
