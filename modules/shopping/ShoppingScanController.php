<?php

namespace Modules\Shopping;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Inventory\Barcode;
use Modules\Inventory\InventoryScan;

class ShoppingScanController extends Controller
{
    public function resolve(Request $request): JsonResponse
    {
        abort_unless(ShoppingInventoryLink::available(), 404);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:'.InventoryScan::MAX_INPUT],
            'format' => ['nullable', 'string', Rule::in([...Barcode::FORMATS, 'qr', 'qr_code'])],
        ]);
        $format = $data['format'] ?? null;
        if (in_array($format, ['qr', 'qr_code'], true)) {
            $format = null;
        }
        $payload = InventoryScan::resolve($data['code'], $format, false);
        unset($payload['stock'], $payload['locations']);

        return response()->json($payload);
    }
}
