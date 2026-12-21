<?php

namespace Modules\Inventory;

use App\Http\Controllers\Controller;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class InventoryScanController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('inventory/scan', [
            'intent' => $request->query('intent'),
            'returnTo' => InventoryQr::safeReturnPath($request->query('return')),
            'familyId' => (int) CurrentFamily::id(),
            'offEnabled' => InventorySetting::current()->off_enabled,
            'offImagesEnabled' => InventoryOff::imagesAccepted(),
            'products' => InventoryProduct::query()->with('packages')->whereNull('archived_at')->orderBy('name')->get(['id', 'public_id', 'name', 'brand'])
                ->map(fn (InventoryProduct $product) => [
                    'id' => $product->id,
                    'publicId' => $product->public_id,
                    'name' => $product->name,
                    'brand' => $product->brand,
                    'packages' => $product->packages->map(fn ($pack) => ['id' => $pack->id, 'name' => $pack->name])->values(),
                ])->values(),
        ]);
    }

    public function resolve(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:'.InventoryScan::MAX_INPUT],
            'format' => ['nullable', 'string', Rule::in([...Barcode::FORMATS, 'qr', 'qr_code'])],
        ]);
        $format = $data['format'] ?? null;
        if (in_array($format, ['qr', 'qr_code'], true)) {
            $format = null;
        }

        return response()->json(InventoryScan::resolve($data['code'], $format, true));
    }

    public function create(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'barcode' => ['required', 'string', 'max:32'],
            'format' => ['required', 'string', Rule::in(Barcode::FORMATS)],
            'stock_unit' => ['required', 'string', Rule::in(InventoryItem::UNITS)],
            'confirm' => ['accepted'],
            'brand' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:80'],
            'category_contract' => ['nullable', 'string', 'in:canonical,legacy'],
            'package_quantity' => ['nullable', 'string', 'max:32'],
            'package_unit' => ['nullable', 'string', 'max:16'],
            'confirm_package' => ['sometimes', 'boolean'],
            'accept_off' => ['sometimes', 'boolean'],
            'accept_image' => ['sometimes', 'boolean'],
            'tracking_mode' => ['nullable', 'string', Rule::in(['consumable', 'durable', 'asset'])],
            'default_location_id' => ['nullable', 'integer'],
        ]);

        InventoryUnit::ensureDefaults();
        $unit = InventoryUnit::forKey($data['stock_unit']);
        $product = DB::transaction(function () use ($data, $request, $unit) {
            $item = InventoryItem::createFrom([
                'name' => $data['name'],
                'quantity' => null,
                'unit' => in_array($unit->key, InventoryItem::UNITS, true) ? $unit->key : 'pieces',
                'category' => $data['category'] ?? null,
                'category_contract' => $data['category_contract'] ?? null,
            ], $request->user()->id);
            $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
            $fill = ['stock_unit_id' => $unit->id];
            if (! empty($data['tracking_mode'])) {
                $fill['tracking_mode'] = $data['tracking_mode'];
                if ($data['tracking_mode'] === 'asset') {
                    $fill['stock_unit_id'] = InventoryUnit::forKey('pieces')->id;
                }
            }
            if (! empty($data['default_location_id'])) {
                $location = InventoryLocation::query()->find((int) $data['default_location_id']);
                if ($location && ! $location->archived_at) {
                    $fill['default_location_id'] = $location->id;
                }
            }
            if (! empty($data['brand'])) {
                $fill['brand'] = $data['brand'];
            }
            if (! empty($data['description'])) {
                $fill['description'] = $data['description'];
            }
            if (! empty($data['category'])) {
                $fill['category'] = InventoryCategory::resolve($data['category'], $data['category_contract'] ?? null) ?? $data['category'];
            }
            $product->update($fill);
            InventoryBarcodes::register($product, $data['barcode'], $data['format']);
            if (! empty($data['confirm_package']) && ! empty($data['package_quantity']) && ! empty($data['package_unit'])) {
                $stockUnit = InventoryUnit::forKey($data['package_unit']);
                $qty = ExactQty::parse($data['package_quantity'], (int) ($stockUnit?->scale ?? 0));
                if (ExactQty::compare($qty, '0') === 1) {
                    InventoryProductPackage::query()->create([
                        'product_id' => $product->id,
                        'name' => trim(($data['package_quantity'] ?? '').' '.($data['package_unit'] ?? '')),
                        'purchase_unit_id' => $product->default_purchase_unit_id ?? $product->stock_unit_id,
                        'stock_quantity' => $qty,
                    ]);
                }
            }
            if (! empty($data['accept_off'])) {
                $normalized = Barcode::normalize($data['barcode'], $data['format']);
                $cached = InventoryOffCache::query()->where('gtin14', $normalized['gtin14'])->first();
                $lookup = $cached?->lookup_code ?: $normalized['display'];
                $product->update([
                    'off_accepted_at' => now(),
                    'off_gtin14' => $normalized['gtin14'],
                    'off_source_url' => 'https://world.openfoodfacts.org/product/'.$lookup,
                    'off_attribution' => 'Open Food Facts',
                ]);
            }

            return $product->fresh();
        });

        if (! empty($data['accept_image']) && ! empty($data['accept_off'])) {
            $normalized = Barcode::normalize($data['barcode'], $data['format']);
            InventoryOff::attachAcceptedImage($product, $normalized['gtin14']);
        }

        if (($data['tracking_mode'] ?? '') === 'asset') {
            return redirect()->to('/m/inventory/assets/register?product='.$product->public_id);
        }

        return redirect()->route('inventory.products.show', $product->public_id);
    }

    public function off(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'format' => ['nullable', 'string', Rule::in(Barcode::FORMATS)],
            'refresh' => ['sometimes', 'boolean'],
        ]);

        return response()->json(InventoryOff::suggest($data['code'], $data['format'] ?? null, (bool) ($data['refresh'] ?? false)));
    }

    public function assign(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'barcode' => ['required', 'string', 'max:32'],
            'format' => ['required', 'string', Rule::in(Barcode::FORMATS)],
            'package_id' => ['nullable', 'integer'],
            'package_name' => ['nullable', 'string', 'max:80'],
            'package_stock' => ['nullable', 'string', 'max:32'],
            'confirm' => ['accepted'],
        ]);
        $product = InventoryProduct::query()->where('id', $data['product_id'])->firstOrFail();
        abort_unless((int) $product->family_id === (int) CurrentFamily::id(), 404);
        if ($product->archived_at !== null) {
            throw ValidationException::withMessages(['product_id' => Translations::get('inventory.scan_archived_product')]);
        }

        $packageId = $data['package_id'] ?? null;
        if (! empty($data['package_name'])) {
            $product->loadMissing('stockUnit');
            try {
                $qty = ExactQty::parse($data['package_stock'] ?: '1', (int) ($product->stockUnit?->scale ?? 0));
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['package_stock' => $e->getMessage()]);
            }
            if (ExactQty::compare($qty, '0') !== 1) {
                throw ValidationException::withMessages(['package_stock' => Translations::get('inventory.package_factor_positive')]);
            }
            $package = InventoryProductPackage::query()->create([
                'product_id' => $product->id,
                'name' => $data['package_name'],
                'purchase_unit_id' => $product->default_purchase_unit_id ?? $product->stock_unit_id,
                'stock_quantity' => $qty,
            ]);
            $packageId = $package->id;
        }

        InventoryBarcodes::register($product, $data['barcode'], $data['format'], $packageId ? (int) $packageId : null);

        return redirect()->route('inventory.products.show', $product->public_id);
    }

    public function product(string $publicId): RedirectResponse
    {
        $product = InventoryProduct::query()->where('public_id', $publicId)->firstOrFail();
        abort_unless((int) $product->family_id === (int) CurrentFamily::id(), 404);

        return redirect()->route('inventory.products.show', $product->public_id);
    }

    public function location(Request $request, string $publicId): Response
    {
        $location = InventoryLocation::query()->where('public_id', $publicId)->firstOrFail();
        abort_unless((int) $location->family_id === (int) CurrentFamily::id(), 404);
        $payload = InventoryScan::locationPayload($location, false);

        $stockTaken = InventoryPage::take(
            InventoryBalance::query()->with(['product.stockUnit', 'batch'])->where('location_id', $location->id)->whereHas('product')->orderBy('id'),
            $request,
            InventoryPage::DEFAULT,
            'stock_page',
        );
        $descendantIds = collect(InventoryLocationTree::subtree($location))->pluck('id')->reject(fn ($id) => (int) $id === (int) $location->id)->values();
        $descendantTaken = InventoryPage::take(
            InventoryBalance::query()->with(['product.stockUnit', 'batch'])->whereIn('location_id', $descendantIds->isEmpty() ? [-1] : $descendantIds)->whereHas('product')->orderBy('id'),
            $request,
            InventoryPage::DEFAULT,
            'descendant_page',
        );
        $assetTaken = ['items' => collect(), 'page' => ['page' => 1, 'perPage' => InventoryPage::DEFAULT, 'total' => 0, 'hasMore' => false, 'nextPage' => null]];
        if (InventoryAssets::schemaReady()) {
            $assetTaken = InventoryPage::take(
                InventoryAsset::query()->with(['product', 'location'])->where('location_id', $location->id)->whereNull('archived_at')->whereIn('status', InventoryTracking::POSSESSED)->orderBy('id'),
                $request,
                InventoryPage::DEFAULT,
                'asset_page',
            );
        }
        $mapStock = fn (InventoryBalance $balance) => [
            'product' => $balance->product?->name,
            'publicId' => $balance->product?->public_id,
            'quantity' => ExactQty::fromDb($balance->quantity) ?? '0',
            'unit' => $balance->product?->stockUnit?->key,
            'expiresOn' => optional($balance->batch?->expires_on)->toDateString(),
            'lotCode' => $balance->batch?->lot_code,
            'batchKind' => $balance->batch?->kind,
            'locationId' => $balance->location_id,
        ];

        return Inertia::render('inventory/location', [
            'location' => $payload['location'],
            'stock' => $stockTaken['items']->map($mapStock)->values()->all(),
            'descendantStock' => $descendantTaken['items']->map($mapStock)->values()->all(),
            'assets' => collect($assetTaken['items'])->map(fn (InventoryAsset $asset) => InventoryAssets::payload($asset))->values()->all(),
            'stockPage' => $stockTaken['page'],
            'assetPage' => $assetTaken['page'],
            'descendantPage' => $descendantTaken['page'],
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }

    public function warehouse(string $publicId): RedirectResponse
    {
        $warehouse = InventoryWarehouse::query()->where('public_id', $publicId)->firstOrFail();
        abort_unless((int) $warehouse->family_id === (int) CurrentFamily::id(), 404);

        return redirect()->route('inventory.warehouses.show', $warehouse->public_id);
    }
}
