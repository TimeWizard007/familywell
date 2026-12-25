<?php

namespace Modules\Inventory;

use App\Http\Controllers\Controller;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class InventoryStockController extends Controller
{
    public function movements(Request $request): Response
    {
        $query = InventoryMovement::query()
            ->with(['product:id,name,public_id,stock_unit_id', 'product.stockUnit:id,key', 'user:id,name', 'lines'])
            ->latest('created_at')
            ->orderByDesc('id');
        $paged = InventoryPage::take($query, $request);
        $movements = $paged['items']->map(fn (InventoryMovement $m) => $this->movementPayload($m))->values();

        return Inertia::render('inventory/movements', [
            'movements' => $movements,
            'page' => $paged['page'],
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }

    public function preview(Request $request, string $product): JsonResponse
    {
        $model = $this->product($product);
        $data = $request->validate([
            'quantity' => ['required'],
            'location_id' => ['nullable', 'integer'],
            'use_expired' => ['boolean'],
            'batches' => ['nullable', 'array'],
        ]);
        $allocation = InventoryStock::fefoPreview(
            $model,
            ExactQty::fromInput($data['quantity']),
            isset($data['location_id']) ? (int) $data['location_id'] : null,
            (bool) ($data['use_expired'] ?? false),
            $data['batches'] ?? null,
        );

        return response()->json([
            'allocation' => $allocation,
            'allocationHash' => InventoryStock::allocationHash($allocation),
        ]);
    }

    public function operate(Request $request, string $product, string $type): RedirectResponse|JsonResponse
    {
        $model = $this->product($product);
        $data = $request->all();
        $data['idempotency_key'] = trim((string) ($data['idempotency_key'] ?? ''));
        if ($data['idempotency_key'] === '') {
            $data['idempotency_key'] = 'ui:'.bin2hex(random_bytes(12));
        }
        try {
            InventoryStock::operate($model, $type, $data, $request->user()->id);
        } catch (InventoryConflictException $e) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $e->getMessage(), 'preview' => $e->preview], 409);
            }

            return back()->withErrors(['quantity' => $e->getMessage()])->with('stockPreview', $e->preview);
        }

        return back();
    }

    public function reverse(Request $request, int $movement): RedirectResponse
    {
        $row = InventoryMovement::query()->findOrFail($movement);
        abort_unless((int) $row->family_id === (int) CurrentFamily::id(), 404);
        $product = InventoryProduct::withTrashed()->findOrFail($row->product_id);
        InventoryStock::operate($product, 'reverse', [
            'movement_id' => $row->id,
            'idempotency_key' => $request->input('idempotency_key', 'rev:'.$row->id.':'.bin2hex(random_bytes(8))),
        ], $request->user()->id);

        return back();
    }

    private function product(string $publicId): InventoryProduct
    {
        $product = InventoryProduct::query()->where('public_id', $publicId)->firstOrFail();
        abort_unless((int) $product->family_id === (int) CurrentFamily::id(), 404);
        $product->load('stockUnit');

        return $product;
    }

    /** @return array<string, mixed> */
    private function movementPayload(InventoryMovement $movement): array
    {
        return [
            'id' => $movement->id,
            'type' => $movement->type,
            'product' => $movement->product?->name,
            'productId' => $movement->product?->public_id,
            'unit' => $movement->product?->stockUnit?->key,
            'note' => $movement->note,
            'user' => $movement->user?->name,
            'at' => optional($movement->created_at)->toIso8601String(),
            'reversesId' => $movement->reverses_id,
            'canReverse' => ! in_array($movement->type, ['opening', 'reverse'], true)
                && ! InventoryMovement::query()->where('reverses_id', $movement->id)->exists(),
            'lines' => $movement->lines->map(fn (InventoryMovementLine $l) => [
                'delta' => (string) $l->delta,
                'locationId' => $l->location_id,
                'batchId' => $l->batch_id,
            ])->values(),
        ];
    }
}
