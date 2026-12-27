<?php

namespace Modules\Inventory;

use App\Http\Controllers\Controller;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class InventoryLabelController extends Controller
{
    public function index(Request $request): Response
    {
        $q = trim((string) $request->query('q', ''));

        $products = InventoryProduct::query()
            ->with('defaultPackage')
            ->whereNull('archived_at')
            ->when($q !== '', fn ($query) => $query->where(function ($inner) use ($q) {
                $inner->where('name', 'like', '%'.$q.'%')->orWhere('brand', 'like', '%'.$q.'%')->orWhere('model', 'like', '%'.$q.'%');
            }))
            ->orderBy('name')
            ->orderBy('id');
        $productPage = InventoryPage::take($products, $request, InventoryPage::DEFAULT, 'product_page');

        $locations = InventoryLocation::forFamily()
            ->filter(fn (InventoryLocation $location) => $location->archived_at === null)
            ->when($q !== '', fn ($rows) => $rows->filter(fn (InventoryLocation $location) => str_contains(mb_strtolower($location->name), mb_strtolower($q))))
            ->map(fn (InventoryLocation $location) => [
                'id' => $location->public_id,
                'key' => $location->key,
                'name' => $location->name,
                'isDefault' => (bool) $location->is_default,
                'qrUrl' => InventoryQr::locationUrl((string) $location->public_id),
            ])
            ->values();
        $locationPage = InventoryPage::slice($locations, $request, InventoryPage::DEFAULT, 'location_page');

        $warehouses = InventoryWarehouse::schemaReady()
            ? InventoryWarehouse::forFamily()
                ->when($q !== '', fn ($rows) => $rows->filter(fn (InventoryWarehouse $warehouse) => str_contains(mb_strtolower($warehouse->name), mb_strtolower($q))))
                ->map(fn (InventoryWarehouse $warehouse) => [
                    'id' => $warehouse->public_id,
                    'key' => $warehouse->key,
                    'name' => $warehouse->name,
                    'qrUrl' => InventoryQr::warehouseUrl((string) $warehouse->public_id),
                ])->values()
            : collect();
        $warehousePage = InventoryPage::slice($warehouses, $request, InventoryPage::DEFAULT, 'warehouse_page');

        $assets = collect();
        $assetPage = ['items' => [], 'page' => ['page' => 1, 'perPage' => InventoryPage::DEFAULT, 'total' => 0, 'hasMore' => false, 'nextPage' => null]];
        if (InventoryAssets::schemaReady()) {
            $assetQuery = InventoryAsset::query()->with('product')->whereNull('archived_at')
                ->when($q !== '', function ($query) use ($q) {
                    $query->where(function ($inner) use ($q) {
                        $inner->where('name', 'like', '%'.$q.'%')
                            ->orWhere('asset_tag', 'like', '%'.$q.'%')
                            ->orWhereHas('product', fn ($p) => $p->where('name', 'like', '%'.$q.'%')->orWhere('model', 'like', '%'.$q.'%'));
                    });
                })
                ->orderBy('id');
            $taken = InventoryPage::take($assetQuery, $request, InventoryPage::DEFAULT, 'asset_page');
            $assetPage = [
                'items' => $taken['items']->map(fn (InventoryAsset $asset) => [
                    'id' => $asset->public_id,
                    'name' => $asset->name ?: ($asset->product?->name ?? ''),
                    'model' => $asset->product?->model,
                    'assetTag' => $asset->asset_tag,
                    'serialNumber' => $asset->serial_number,
                    'qrUrl' => InventoryQr::assetUrl($asset->public_id),
                ])->values()->all(),
                'page' => $taken['page'],
            ];
        }

        return Inertia::render('inventory/labels', [
            'products' => $productPage['items']->map(fn (InventoryProduct $product) => [
                'id' => $product->public_id,
                'name' => $product->name,
                'brand' => $product->brand,
                'package' => $product->defaultPackage?->name,
                'qrUrl' => InventoryQr::productUrl($product->public_id),
            ])->values(),
            'productPage' => $productPage['page'],
            'locations' => $locationPage['items'],
            'locationPage' => $locationPage['page'],
            'warehouses' => $warehousePage['items'],
            'warehousePage' => $warehousePage['page'],
            'assets' => $assetPage['items'],
            'assetPage' => $assetPage['page'],
            'query' => $q,
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }
}
