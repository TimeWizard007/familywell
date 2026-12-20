<?php

namespace Modules\Inventory;

use App\Http\Controllers\Controller;
use App\Support\Tenancy\CurrentFamily;
use Inertia\Inertia;
use Inertia\Response;

class InventoryLabelController extends Controller
{
    public function index(): Response
    {
        $products = InventoryProduct::query()
            ->with('defaultPackage')
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get()
            ->map(fn (InventoryProduct $product) => [
                'id' => $product->public_id,
                'name' => $product->name,
                'brand' => $product->brand,
                'package' => $product->defaultPackage?->name,
                'qrUrl' => InventoryQr::productUrl($product->public_id),
            ])
            ->values();

        $locations = InventoryLocation::forFamily()
            ->filter(fn (InventoryLocation $location) => $location->archived_at === null)
            ->map(fn (InventoryLocation $location) => [
                'id' => $location->public_id,
                'name' => $location->name,
                'qrUrl' => InventoryQr::locationUrl((string) $location->public_id),
            ])
            ->values();

        return Inertia::render('inventory/labels', [
            'products' => $products,
            'locations' => $locations,
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }
}
