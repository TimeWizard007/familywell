<?php

namespace Modules\Inventory;

use App\Http\Controllers\Controller;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class InventoryReceiptController extends Controller
{
    public function index(): Response
    {
        $queue = InventoryReceipts::queue();

        return Inertia::render('inventory/receive', [
            'queue' => $queue,
            'locations' => InventoryLocation::forFamily()
                ->filter(fn (InventoryLocation $location) => $location->archived_at === null)
                ->map(fn (InventoryLocation $location) => [...$location->toPayload(), 'id' => $location->id])
                ->values(),
            'familyId' => (int) CurrentFamily::id(),
            'pendingCount' => count($queue),
        ]);
    }

    public function store(Request $request, int $occurrence): RedirectResponse
    {
        $row = InventoryShoppingOccurrence::query()->findOrFail($occurrence);
        abort_unless((int) $row->family_id === (int) CurrentFamily::id(), 404);
        InventoryReceipts::receive($row, $request->validate([
            'quantity' => ['sometimes', 'nullable', 'string', 'max:32'],
            'location_id' => ['sometimes', 'nullable', 'integer'],
            'expires_on' => ['sometimes', 'nullable', 'date'],
            'lot_code' => ['sometimes', 'nullable', 'string', 'max:80'],
            'confirm_stock' => ['sometimes', 'nullable', 'string', 'max:32'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'max:80'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'lines' => ['sometimes', 'array'],
            'lines.*.location_id' => ['required_with:lines', 'integer'],
            'lines.*.quantity' => ['required_with:lines', 'string', 'max:32'],
            'lines.*.expires_on' => ['sometimes', 'nullable', 'date'],
            'lines.*.lot_code' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]), $request->user()->id);

        return back();
    }

    public function bulk(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.occurrence_id' => ['required', 'integer'],
            'items.*.quantity' => ['sometimes', 'nullable', 'string', 'max:32'],
            'items.*.location_id' => ['sometimes', 'nullable', 'integer'],
            'items.*.expires_on' => ['sometimes', 'nullable', 'date'],
            'items.*.lot_code' => ['sometimes', 'nullable', 'string', 'max:80'],
            'items.*.confirm_stock' => ['sometimes', 'nullable', 'string', 'max:32'],
            'items.*.idempotency_key' => ['sometimes', 'nullable', 'string', 'max:80'],
            'items.*.lines' => ['sometimes', 'array'],
        ]);
        $result = InventoryReceipts::receiveMany($request->input('items'), $request->user()->id);
        if ($request->wantsJson()) {
            return response()->json($result, $result['failed'] === [] ? 200 : 207);
        }
        if ($result['failed'] !== []) {
            return back()->withErrors(['receive' => collect($result['failed'])->pluck('error')->implode(' ')])
                ->with('receiveResults', $result);
        }

        return back()->with('receiveResults', $result);
    }
}
