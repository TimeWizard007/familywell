<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryTracking;

class CloseAsset extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_close_asset';

    protected string $description = 'Use this when the user sold, disposed of or lost an individually tracked asset. This updates stock through the authoritative asset service. It does not create a Spending record.';

    protected string $title = 'Close asset ownership';

    public function schema(JsonSchema $schema): array
    {
        return [
            'asset_public_id' => $schema->string()->description('Asset public id.')->required(),
            'status' => $schema->string()->description('sold, disposed or lost.')->required(),
            'reason' => $schema->string()->description('Why ownership ended.')->required(),
            'closed_on' => $schema->string()->description('Optional event date YYYY-MM-DD. Stock movement time stays the record time.'),
            'close_notes' => $schema->string()->description('Optional notes.'),
            'sale_amount' => $schema->string()->description('Optional sale amount in major units.'),
            'sale_currency' => $schema->string()->description('Sale currency when an amount is known.'),
            'sale_recipient' => $schema->string()->description('Optional buyer or recipient.'),
            'idempotency_key' => $schema->string()->description('Idempotency key.')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'asset_public_id' => ['required', 'string'],
            'status' => ['required', 'in:'.implode(',', InventoryTracking::CLOSED)],
            'reason' => ['required', 'string', 'max:255'],
            'closed_on' => ['nullable', 'date'],
            'close_notes' => ['nullable', 'string'],
            'sale_amount' => ['nullable', 'string'],
            'sale_currency' => ['nullable', 'string'],
            'sale_recipient' => ['nullable', 'string'],
            'idempotency_key' => ['required', 'string', 'max:80'],
        ]);
        $asset = InventoryAsset::query()->where('public_id', $data['asset_public_id'])->first();
        if (! $asset) {
            return $this->notFound('Asset');
        }

        return Response::structured(InventoryAssets::close($asset, $data, $this->user()->id));
    }
}
