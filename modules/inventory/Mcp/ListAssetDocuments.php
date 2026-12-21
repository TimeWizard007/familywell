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

class ListAssetDocuments extends Tool
{
    protected string $module = 'inventory';

    protected string $access = 'read';

    protected string $name = 'inventory_list_asset_documents';

    protected string $description = 'Use this when the user asks which private documents are attached to one asset. Returns metadata only: no file contents and no storage paths. Read-only.';

    protected string $title = 'List asset documents';

    public function schema(JsonSchema $schema): array
    {
        return [
            'asset_public_id' => $schema->string()->description('Asset public id.')->required(),
        ] + $this->pageSchema($schema);
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate(['asset_public_id' => ['required', 'string']]);
        $asset = InventoryAsset::query()->where('public_id', $data['asset_public_id'])->first();
        if (! $asset) {
            return $this->notFound('Asset');
        }
        $page = $this->page(InventoryAssetDocument::query()->where('asset_id', $asset->id)->orderByDesc('id'), $request);

        return Response::structured([
            'documents' => $page['items']->map(fn ($row) => collect(InventoryAssetCare::documentPayload($row))->except(['url'])->all())->values()->all(),
            'next_cursor' => $page['next_cursor'],
        ]);
    }
}
