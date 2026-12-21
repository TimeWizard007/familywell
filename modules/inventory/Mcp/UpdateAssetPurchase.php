<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssetCare;

class UpdateAssetPurchase extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_update_asset_purchase';

    protected string $description = 'Use this when the user wants to add or change optional purchase information on one individually tracked asset. Unknown price stays empty. This does not create a Spending record.';

    protected string $title = 'Update asset purchase';

    public function schema(JsonSchema $schema): array
    {
        return [
            'asset_public_id' => $schema->string()->description('Asset public id.')->required(),
            'purchased_on' => $schema->string()->description('Purchase date YYYY-MM-DD.'),
            'purchase_amount' => $schema->string()->description('Purchase price in major units, e.g. 12.50. Omit to leave unknown.'),
            'purchase_currency' => $schema->string()->description('ISO currency when a price is known.'),
            'seller' => $schema->string()->description('Seller name.'),
            'invoice_number' => $schema->string()->description('Invoice or receipt number.'),
            'purchase_notes' => $schema->string()->description('Purchase notes.'),
            'purchase_reference' => $schema->string()->description('Optional purchase reference.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'asset_public_id' => ['required', 'string'],
            'purchased_on' => ['nullable', 'date'],
            'purchase_amount' => ['nullable', 'string'],
            'purchase_currency' => ['nullable', 'string'],
            'seller' => ['nullable', 'string'],
            'invoice_number' => ['nullable', 'string'],
            'purchase_notes' => ['nullable', 'string'],
            'purchase_reference' => ['nullable', 'string'],
        ]);
        $asset = InventoryAsset::query()->where('public_id', $data['asset_public_id'])->first();
        if (! $asset) {
            return $this->notFound('Asset');
        }

        return Response::structured(InventoryAssetCare::savePurchase($asset, $data, $this->user()->id));
    }
}
