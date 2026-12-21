<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssetCare;
use Modules\Inventory\InventoryAssetDocument;
use Modules\Inventory\InventoryAssetPhoto;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryMovementAsset;

class GetAsset extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'read';

    protected string $name = 'inventory_get_asset';

    protected string $description = 'Use this when the user asks about one individually tracked asset. Send the asset public id. Returns identity, location, purchase, warranty, maintenance and movement history, plus document metadata without file contents or paths. Read-only.';

    protected string $title = 'Get asset';

    public function schema(JsonSchema $schema): array
    {
        return [
            'asset_public_id' => $schema->string()->description('Asset public id.')->required(),
            'history_cursor' => $schema->string()->description('Cursor for movement history. Defaults to cursor.'),
            'maintenance_cursor' => $schema->string()->description('Cursor for maintenance history.'),
            'documents_cursor' => $schema->string()->description('Cursor for document metadata.'),
            'photos_cursor' => $schema->string()->description('Cursor for photo metadata.'),
            'timeline_cursor' => $schema->string()->description('Cursor for the combined timeline.'),
        ] + $this->pageSchema($schema);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate(['asset_public_id' => ['required', 'string']]);
        $asset = InventoryAsset::query()->with(['product', 'location'])->where('public_id', $data['asset_public_id'])->first();
        if (! $asset) {
            return $this->notFound('Asset');
        }
        $history = $this->page(
            InventoryMovementAsset::query()->where('asset_id', $asset->id)->orderBy('id'),
            $request,
            $request->get('history_cursor', $request->get('cursor', 0)),
        );
        $payload = InventoryAssetCare::schemaReady()
            ? InventoryAssetCare::payload($asset, $this->user()->id, false)
            : InventoryAssets::payload($asset);
        if (InventoryAssetCare::schemaReady()) {
            $maintenance = $this->page(InventoryAssetCare::maintenanceQuery($asset), $request, $request->get('maintenance_cursor', 0));
            $payload['maintenance'] = $maintenance['items']->map(fn ($row) => InventoryAssetCare::maintenancePayload($row))->values()->all();
            $payload['maintenance_next_cursor'] = $maintenance['next_cursor'];
            $documents = $this->page(InventoryAssetDocument::query()->where('asset_id', $asset->id)->orderByDesc('id'), $request, $request->get('documents_cursor', 0));
            $payload['documents'] = $documents['items']->map(fn ($row) => collect(InventoryAssetCare::documentPayload($row))->except(['url'])->all())->values()->all();
            $payload['documents_next_cursor'] = $documents['next_cursor'];
            $photos = $this->page(InventoryAssetPhoto::query()->where('asset_id', $asset->id)->orderByDesc('id'), $request, $request->get('photos_cursor', 0));
            $payload['photos'] = $photos['items']->map(fn ($row) => collect(InventoryAssetCare::photoPayload($row))->except(['url'])->all())->values()->all();
            $payload['photos_next_cursor'] = $photos['next_cursor'];
            $timeline = $this->page(collect(InventoryAssetCare::timeline($asset)), $request, $request->get('timeline_cursor', 0));
            $payload['timeline'] = $timeline['items']->values()->all();
            $payload['timeline_next_cursor'] = $timeline['next_cursor'];
        }
        unset($payload['spends'], $payload['conversion']);

        return Response::structured($payload + [
            'history' => $history['items']->map(fn (InventoryMovementAsset $row) => [
                'action' => $row->action,
                'movement_id' => $row->movement_id,
                'from_status' => $row->from_status,
                'to_status' => $row->to_status,
                'from_location_id' => $row->from_location_id,
                'to_location_id' => $row->to_location_id,
            ])->values()->all(),
            'history_next_cursor' => $history['next_cursor'],
        ]);
    }
}
