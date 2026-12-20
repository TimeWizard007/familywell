<?php

namespace Modules\Inventory\Mcp;

use App\Mcp\Tool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Modules\Inventory\Barcode;

#[IsReadOnly]
class LookupBarcode extends Tool
{
    protected string $module = 'inventory';

    protected string $name = 'inventory_lookup_barcode';

    protected string $description = 'Use this when the user wants to identify a retail barcode or FamilyWell product/location QR. Read-only: never changes stock, shopping or the catalog. Open Food Facts is contacted only when look_up_off is true and the family enabled that setting.';

    protected string $title = 'Look up barcode';

    public function schema(JsonSchema $schema): array
    {
        return [
            'code' => $schema->string()->description('Barcode digits or a FamilyWell QR URL.')->required(),
            'format' => $schema->string()->description('Required for 8-digit codes: ean8 or upce.')->enum(Barcode::FORMATS),
            'look_up_off' => $schema->boolean()->description('Explicit Open Food Facts lookup for an unknown barcode. Default false.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:512'],
            'format' => ['nullable', 'string'],
            'look_up_off' => ['sometimes', 'boolean'],
        ]);

        return Response::structured(InventoryData::lookup($data['code'], $data['format'] ?? null, (bool) ($data['look_up_off'] ?? false)));
    }
}
