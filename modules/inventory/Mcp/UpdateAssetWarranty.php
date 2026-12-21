<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssetCare;

class UpdateAssetWarranty extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_update_asset_warranty';

    protected string $description = 'Use this when the user wants to record or change optional warranty information on one asset. Warranty expiry never changes stock.';

    protected string $title = 'Update asset warranty';

    public function schema(JsonSchema $schema): array
    {
        return [
            'asset_public_id' => $schema->string()->description('Asset public id.')->required(),
            'warranty_provider' => $schema->string()->description('Warranty provider.'),
            'warranty_starts_on' => $schema->string()->description('Start date YYYY-MM-DD.'),
            'warranty_expires_on' => $schema->string()->description('Expiry date YYYY-MM-DD. Covered through this family-local day.'),
            'warranty_months' => $schema->integer()->description('Optional duration helper. Requires a start date. The calculated expiry can be edited.'),
            'warranty_reference' => $schema->string()->description('Warranty reference number.'),
            'warranty_notes' => $schema->string()->description('Warranty notes.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'asset_public_id' => ['required', 'string'],
            'warranty_provider' => ['nullable', 'string'],
            'warranty_starts_on' => ['nullable', 'date'],
            'warranty_expires_on' => ['nullable', 'date'],
            'warranty_months' => ['nullable', 'integer'],
            'warranty_reference' => ['nullable', 'string'],
            'warranty_notes' => ['nullable', 'string'],
        ]);
        $asset = InventoryAsset::query()->where('public_id', $data['asset_public_id'])->first();
        if (! $asset) {
            return $this->notFound('Asset');
        }

        return Response::structured(InventoryAssetCare::saveWarranty($asset, $data, $this->user()->id));
    }
}
