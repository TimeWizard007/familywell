<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssetCare;
use Modules\Inventory\InventoryAssetMaintenance;

class RecordAssetMaintenance extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'write';

    protected string $name = 'inventory_record_asset_maintenance';

    protected string $description = 'Use this when the user wants to record completed maintenance for one individually tracked asset. This does not change stock or asset status.';

    protected string $title = 'Record asset maintenance';

    public function schema(JsonSchema $schema): array
    {
        return [
            'asset_public_id' => $schema->string()->description('Asset public id.')->required(),
            'serviced_on' => $schema->string()->description('Service date YYYY-MM-DD.')->required(),
            'type' => $schema->string()->description('inspection, preventive, repair, replacement, cleaning, upgrade or other.')->required(),
            'title' => $schema->string()->description('Short description.')->required(),
            'description' => $schema->string()->description('Detailed description.'),
            'provider' => $schema->string()->description('Service provider.'),
            'cost_amount' => $schema->string()->description('Optional cost in major units. Unknown stays empty. Zero is allowed.'),
            'cost_currency' => $schema->string()->description('Currency when cost is known.'),
            'next_service_on' => $schema->string()->description('Optional next service date. Creates a planned occurrence.'),
            'notes' => $schema->string()->description('Notes.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'asset_public_id' => ['required', 'string'],
            'serviced_on' => ['required', 'date'],
            'type' => ['required', 'in:'.implode(',', InventoryAssetMaintenance::TYPES)],
            'title' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string'],
            'provider' => ['nullable', 'string'],
            'cost_amount' => ['nullable', 'string'],
            'cost_currency' => ['nullable', 'string'],
            'next_service_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
        ]);
        $asset = InventoryAsset::query()->where('public_id', $data['asset_public_id'])->first();
        if (! $asset) {
            return $this->notFound('Asset');
        }

        return Response::structured(InventoryAssetCare::addMaintenance($asset, $data, $this->user()->id));
    }
}
