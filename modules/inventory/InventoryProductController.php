<?php

namespace Modules\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Support\Media\StoredImage;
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
use Symfony\Component\HttpFoundation\StreamedResponse;

class InventoryProductController extends Controller
{
    public function index(Request $request): Response
    {
        InventoryUnit::ensureDefaults();
        InventoryLocation::ensureDefaults();
        CatalogBackfill::backfillLocations();

        $q = trim((string) $request->query('q', ''));
        $archived = $request->boolean('archived');
        $warehouseId = $request->integer('warehouse') ?: null;
        $products = InventoryProduct::query()
            ->with(['stockUnit', 'defaultLocation'])
            ->when(! $archived, fn ($query) => $query->whereNull('archived_at'))
            ->when($archived, fn ($query) => $query->whereNotNull('archived_at'))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('name', 'like', '%'.$q.'%')
                        ->orWhere('brand', 'like', '%'.$q.'%')
                        ->orWhere('name_key', 'like', '%'.mb_strtolower($q).'%');
                });
            })
            ->when($warehouseId, function ($query) use ($warehouseId) {
                $locationIds = InventoryLocation::query()->where('warehouse_id', $warehouseId)->pluck('id');
                $productIds = InventoryBalance::query()->whereIn('location_id', $locationIds)->where('quantity', '>', 0)->pluck('product_id');
                $query->whereIn('id', $productIds);
            })
            ->orderBy('name')
            ->orderBy('id');
        $paged = InventoryPage::take($products, $request);
        $rows = $paged['items']->map(fn (InventoryProduct $p) => $this->listPayload($p))->values();

        return Inertia::render('inventory/products', [
            'products' => $rows,
            'page' => $paged['page'],
            'query' => $q,
            'archived' => $archived,
            'categories' => InventoryCategory::payloadFor(),
            'warehouses' => InventoryWarehouse::payloadFor(),
            'warehouseId' => $warehouseId,
            'locations' => InventoryLocation::payloadFor(),
            'units' => InventoryUnit::query()->orderBy('id')->get()->map->toPayload()->values(),
            'canManage' => $request->user()->can('manageMembers', Family::findOrFail(CurrentFamily::id())),
            'status' => $request->session()->get('status'),
        ]);
    }

    public function show(Request $request, string $product): Response
    {
        $model = $this->product($product);
        $model->load(['stockUnit', 'purchaseUnit', 'defaultPackage', 'defaultLocation', 'packages.purchaseUnit', 'barcodes', 'legacyItem']);
        if ($model->legacyItem) {
            InventoryCutover::ensureOpened($model->legacyItem);
        }

        $moveTaken = InventoryPage::take(
            InventoryMovement::query()->with(['user:id,name', 'lines'])->where('product_id', $model->id)->latest('created_at')->orderByDesc('id'),
            $request,
        );
        $movements = $moveTaken['items']->map(fn (InventoryMovement $m) => [
            'id' => $m->id,
            'type' => $m->type,
            'note' => $m->note,
            'user' => $m->user?->name,
            'at' => optional($m->created_at)->toIso8601String(),
            'canReverse' => ! in_array($m->type, ['opening', 'reverse'], true) && ! InventoryMovement::query()->where('reverses_id', $m->id)->exists(),
            'lines' => $m->lines->map(fn (InventoryMovementLine $l) => ['delta' => (string) $l->delta, 'batchId' => $l->batch_id, 'locationId' => $l->location_id])->values(),
        ])->values();
        $assetTaken = ['items' => collect(), 'page' => ['page' => 1, 'perPage' => InventoryPage::DEFAULT, 'total' => 0, 'hasMore' => false, 'nextPage' => null]];
        if (InventoryAssets::schemaReady()) {
            $assetTaken = InventoryPage::take(
                InventoryAsset::query()->with(['product', 'location'])->where('product_id', $model->id)->orderBy('id'),
                $request,
                InventoryPage::DEFAULT,
                'asset_page',
            );
        }

        return Inertia::render('inventory/product', [
            'product' => $this->detailPayload($model->fresh(['stockUnit', 'purchaseUnit', 'defaultPackage', 'defaultLocation', 'packages.purchaseUnit', 'barcodes', 'legacyItem'])),
            'stock' => InventoryStock::snapshot($model->fresh('stockUnit')),
            'assets' => collect($assetTaken['items'])->map(fn (InventoryAsset $asset) => InventoryAssetCare::schemaReady() ? InventoryAssetCare::payload($asset, $request->user()?->id, false) : InventoryAssets::payload($asset))->values(),
            'assetPage' => $assetTaken['page'],
            'assetCounts' => InventoryAssets::schemaReady() ? [
                'possessed' => InventoryAsset::query()->where('product_id', $model->id)->whereNull('archived_at')->whereIn('status', InventoryTracking::POSSESSED)->count(),
                'expiring' => tap(InventoryAsset::query()->where('product_id', $model->id)->whereNull('archived_at')->whereIn('status', InventoryTracking::POSSESSED), fn ($query) => InventoryWarranty::constrain($query, 'expiring'))->count(),
                'upcoming' => InventoryAssetPlan::query()->whereNull('completed_at')->whereHas('asset', fn ($a) => $a->where('product_id', $model->id)->whereNull('archived_at')->whereIn('status', InventoryTracking::POSSESSED))->count(),
            ] : ['possessed' => 0, 'expiring' => 0, 'upcoming' => 0],
            'movements' => $movements,
            'movementPage' => $moveTaken['page'],
            'familyId' => (int) CurrentFamily::id(),
            'units' => InventoryUnit::query()->orderBy('id')->get()->map->toPayload()->values(),
            'categories' => InventoryCategory::payloadFor(),
            'locations' => InventoryLocation::forFamily()->map(fn (InventoryLocation $l) => [...$l->toPayload(), 'id' => $l->id, 'breadcrumb' => InventoryWarehouseCatalog::breadcrumb($l)])->values(),
            'warehouses' => InventoryWarehouse::payloadFor(),
            'canManage' => $request->user()->can('manageMembers', Family::findOrFail(CurrentFamily::id())),
            'status' => $request->session()->get('status'),
        ]);
    }

    public function suggestions(Request $request): JsonResponse
    {
        $query = trim((string) $request->query('q', ''));
        $user = $request->user();

        return response()->json([
            'items' => ProductCategoryMemory::suggest($query, $user, true),
            'match' => $query === '' ? null : ProductCategoryMemory::lookup($query, $user, true),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        if (ProductCategoryMemory::catalogNameTaken((string) $data['name'])) {
            throw ValidationException::withMessages(['name' => Translations::get('inventory.product_name_taken')]);
        }
        $data['tracking_mode'] = $data['tracking_mode'] ?? 'consumable';
        if ($data['tracking_mode'] === 'asset') {
            $data['stock_unit'] = 'pieces';
        }
        InventoryUnit::ensureDefaults();
        InventoryLocation::ensureDefaults();
        $unit = InventoryUnit::forKey($data['stock_unit']);
        $locationId = $this->resolvedCreateLocationId($data);
        $data['default_location_id'] = $locationId;
        $quantity = $this->openingQuantity($data, $unit);
        $item = InventoryItem::createFrom([
            'name' => $data['name'],
            'quantity' => $quantity,
            'unit' => in_array($unit->key, InventoryItem::UNITS, true) ? $unit->key : 'pieces',
            'category' => $data['category'] ?? null,
            'category_contract' => $data['category_contract'] ?? null,
            'location' => $this->locationKey($locationId),
            'shop' => $data['shop'] ?? null,
            'min_quantity' => $data['min_quantity'] ?? 0,
            'target_quantity' => $data['target_quantity'] ?? null,
            'auto_replenish' => $data['auto_replenish'] ?? (($data['tracking_mode'] ?? 'consumable') === 'consumable'),
            'notes' => $data['notes'] ?? null,
        ], $request->user()->id);

        $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
        $this->fillCatalog($product, $data, $unit);
        InventoryCatalog::applyProductToLegacy($product);
        ProductCategoryMemory::confirm(
            (string) $product->name,
            $product->category,
            $product->id,
            $request->boolean('update_remembered_category'),
            $request->user(),
        );

        if ($data['tracking_mode'] === 'asset') {
            return redirect()->route('inventory.assets.create', ['product' => $product->public_id]);
        }

        return redirect()->route('inventory.products.show', $product);
    }

    public function update(Request $request, string $product): RedirectResponse
    {
        $model = $this->product($product);
        $data = $this->validated($request, false);
        $unit = isset($data['stock_unit']) ? InventoryUnit::forKey($data['stock_unit']) : $model->stockUnit;
        if ($model->units_locked_at && $unit && (int) $unit->id !== (int) $model->stock_unit_id) {
            throw ValidationException::withMessages(['stock_unit' => Translations::get('inventory.units_locked')]);
        }
        if (array_key_exists('tracking_mode', $data)) {
            DB::transaction(function () use ($model, $data, $unit) {
                $locked = InventoryProduct::query()->where('id', $model->id)->lockForUpdate()->firstOrFail();
                $this->fillCatalog($locked, $data, $unit);
            });
        } else {
            $this->fillCatalog($model, $data, $unit);
        }
        InventoryCatalog::applyProductToLegacy($model->fresh());

        return back();
    }

    public function archive(string $product): RedirectResponse
    {
        $model = $this->product($product);
        DB::transaction(function () use ($model) {
            InventoryProduct::query()->where('id', $model->id)->lockForUpdate()->first();
            InventoryAssets::assertNoPossessed($model);
            $model->update(['archived_at' => now()]);
        });

        return back()->with('status', Translations::get('inventory.product_archive_done'));
    }

    public function restoreArchive(string $product): RedirectResponse
    {
        $model = $this->product($product);
        DB::transaction(function () use ($model) {
            InventoryProduct::query()->where('id', $model->id)->lockForUpdate()->first();
            $model->update(['archived_at' => null]);
        });

        return back()->with('status', Translations::get('inventory.product_restored'));
    }

    public function storePackage(Request $request, string $product): RedirectResponse
    {
        $model = $this->product($product);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'purchase_unit' => ['required', 'string', 'max:40'],
            'stock_quantity' => ['required', 'string', 'max:32'],
        ]);
        $unit = InventoryUnit::forKey($data['purchase_unit']);
        try {
            $qty = ExactQty::parse($data['stock_quantity'], (int) $model->stockUnit->scale);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['stock_quantity' => $e->getMessage()]);
        }
        if (ExactQty::compare($qty, '0') !== 1) {
            throw ValidationException::withMessages(['stock_quantity' => Translations::get('inventory.package_factor_positive')]);
        }
        $package = InventoryProductPackage::create([
            'product_id' => $model->id,
            'name' => $data['name'],
            'purchase_unit_id' => $unit->id,
            'stock_quantity' => $qty,
        ]);
        if (! $model->default_package_id) {
            $model->update(['default_package_id' => $package->id]);
        }

        return back();
    }

    public function updatePackage(Request $request, string $product, int $package): RedirectResponse
    {
        $model = $this->product($product);
        $row = InventoryProductPackage::query()->where('product_id', $model->id)->where('id', $package)->firstOrFail();
        if ($row->locked_at) {
            throw ValidationException::withMessages(['stock_quantity' => Translations::get('inventory.package_locked')]);
        }
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'stock_quantity' => ['sometimes', 'string', 'max:32'],
            'default' => ['sometimes', 'boolean'],
        ]);
        if (isset($data['stock_quantity'])) {
            try {
                $data['stock_quantity'] = ExactQty::parse($data['stock_quantity'], (int) $model->stockUnit->scale);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['stock_quantity' => $e->getMessage()]);
            }
        }
        $row->update(array_intersect_key($data, array_flip(['name', 'stock_quantity'])));
        if (! empty($data['default'])) {
            $model->update(['default_package_id' => $row->id]);
        }

        return back();
    }

    public function destroyPackage(string $product, int $package): RedirectResponse
    {
        $model = $this->product($product);
        $row = InventoryProductPackage::query()->where('product_id', $model->id)->where('id', $package)->firstOrFail();
        if ($row->locked_at) {
            throw ValidationException::withMessages(['package' => Translations::get('inventory.package_locked')]);
        }
        if ((int) $model->default_package_id === (int) $row->id) {
            $model->update(['default_package_id' => null]);
        }
        $row->barcodes()->update(['package_id' => null]);
        $row->delete();

        return back();
    }

    public function storeBarcode(Request $request, string $product): RedirectResponse
    {
        $model = $this->product($product);
        $data = $request->validate([
            'barcode' => ['required', 'string', 'max:32'],
            'format' => ['nullable', 'string', Rule::in(Barcode::FORMATS)],
            'package_id' => ['nullable', 'integer'],
        ]);
        InventoryBarcodes::register($model, $data['barcode'], $data['format'] ?? null, $data['package_id'] ?? null);

        return back();
    }

    public function destroyBarcode(string $product, int $barcode): RedirectResponse
    {
        $model = $this->product($product);
        InventoryProductBarcode::query()->where('product_id', $model->id)->where('id', $barcode)->firstOrFail()->delete();

        return back();
    }

    public function uploadPhoto(Request $request, string $product): RedirectResponse
    {
        $model = $this->product($product);
        $request->validate([
            'photo' => StoredImage::rasterRules(12288, required: true),
            'photo_thumb' => StoredImage::rasterRules(4096),
        ]);
        StoredImage::delete($model->image_path);
        $model->update(['image_path' => StoredImage::store($request->file('photo'), $request->file('photo_thumb'), 'inventory')]);

        return back();
    }

    public function deletePhoto(string $product): RedirectResponse
    {
        $model = $this->product($product);
        StoredImage::delete($model->image_path);
        $model->update(['image_path' => null]);

        return back();
    }

    public function photo(Request $request, string $product): StreamedResponse
    {
        $model = $this->product($product);
        abort_unless($model->image_path, 404);

        return StoredImage::response($model->image_path, $request->query('v'));
    }

    private function product(string $publicId): InventoryProduct
    {
        $model = InventoryProduct::query()->where('public_id', $publicId)->firstOrFail();
        abort_unless((int) $model->family_id === (int) CurrentFamily::id(), 404);

        return $model;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating = true): array
    {
        return $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'brand' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:60'],
            'category_contract' => ['nullable', 'string', Rule::in(['canonical', 'legacy'])],
            'stock_unit' => [$creating ? 'required' : 'sometimes', 'string', Rule::in(InventoryItem::UNITS)],
            'purchase_unit' => ['nullable', 'string', Rule::in(InventoryItem::UNITS)],
            'purchase_to_stock' => ['nullable', 'string', 'max:32'],
            'default_location_id' => ['nullable', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'quantity' => ['nullable', 'string', 'max:32'],
            'min_quantity' => ['nullable', 'string', 'max:32'],
            'target_quantity' => ['nullable', 'string', 'max:32'],
            'auto_replenish' => ['sometimes', 'boolean'],
            'shop' => ['nullable', 'string', 'max:255'],
            'tracking_mode' => ['sometimes', 'string', Rule::in(InventoryTracking::MODES)],
            'model' => ['nullable', 'string', 'max:120'],
            'update_remembered_category' => ['sometimes', 'boolean'],
        ]);
    }

    private function fillCatalog(InventoryProduct $product, array $data, ?InventoryUnit $unit): void
    {
        $scale = (int) ($unit?->scale ?? $product->stockUnit?->scale ?? 6);
        $updates = [];
        foreach (['name', 'description', 'brand', 'notes', 'shop', 'auto_replenish', 'model'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }
        if (array_key_exists('category', $data)) {
            $updates['category'] = InventoryCategory::resolve($data['category'], $data['category_contract'] ?? null);
        }
        if ($unit) {
            $updates['stock_unit_id'] = $unit->id;
        }
        if (array_key_exists('tracking_mode', $data)) {
            $mode = InventoryTracking::assertValidMode($data['tracking_mode']);
            InventoryTracking::assertCanConvert($product, $mode);
            $updates['tracking_mode'] = $mode;
            if ($mode === 'asset') {
                $updates['stock_unit_id'] = InventoryUnit::forKey('pieces')->id;
            }
            if ($mode !== 'consumable' && ! array_key_exists('auto_replenish', $data) && ! $product->exists) {
                $updates['auto_replenish'] = false;
            }
        }
        if (! empty($data['purchase_unit'])) {
            $updates['default_purchase_unit_id'] = InventoryUnit::forKey($data['purchase_unit'])->id;
        }
        if (array_key_exists('purchase_to_stock', $data) && $data['purchase_to_stock'] !== null && $data['purchase_to_stock'] !== '') {
            try {
                $factor = ExactQty::parse((string) $data['purchase_to_stock'], $scale);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['purchase_to_stock' => $e->getMessage()]);
            }
            if (ExactQty::compare($factor, '0') !== 1) {
                throw ValidationException::withMessages(['purchase_to_stock' => Translations::get('inventory.package_factor_positive')]);
            }
            $updates['purchase_to_stock'] = $factor;
        }
        if (array_key_exists('default_location_id', $data)) {
            $updates['default_location_id'] = $this->locationId($data['default_location_id']);
        }
        foreach (['min_quantity', 'target_quantity'] as $field) {
            if (array_key_exists($field, $data)) {
                if ($data[$field] === null || $data[$field] === '') {
                    $updates[$field] = $field === 'min_quantity' ? '0' : null;
                } else {
                    try {
                        $updates[$field] = ExactQty::parse((string) $data[$field], $scale);
                    } catch (\InvalidArgumentException $e) {
                        throw ValidationException::withMessages([$field => $e->getMessage()]);
                    }
                }
            }
        }
        $product->update($updates);
    }

    private function resolvedCreateLocationId(array $data): ?int
    {
        $locationId = $this->locationId($data['default_location_id'] ?? null);
        $warehouseId = isset($data['warehouse_id']) && $data['warehouse_id'] !== '' && $data['warehouse_id'] !== null
            ? (int) $data['warehouse_id']
            : null;
        if ($warehouseId) {
            $warehouse = InventoryWarehouse::query()->find($warehouseId);
            abort_unless($warehouse, 404);
            if ($warehouse->archived_at) {
                throw ValidationException::withMessages(['warehouse_id' => Translations::get('inventory.warehouse_archived')]);
            }
            if (! $locationId) {
                throw ValidationException::withMessages(['default_location_id' => Translations::get('inventory.location_parent_invalid')]);
            }
        }
        if ($locationId && $warehouseId) {
            $location = InventoryLocation::query()->find($locationId);
            if (! $location || (int) $location->warehouse_id !== $warehouseId) {
                throw ValidationException::withMessages(['default_location_id' => Translations::get('inventory.location_warehouse_mismatch')]);
            }
        }

        return $locationId;
    }

    private function openingQuantity(array $data, InventoryUnit $unit): ?string
    {
        if (($data['tracking_mode'] ?? 'consumable') === 'asset') {
            return null;
        }
        if (! array_key_exists('quantity', $data) || $data['quantity'] === null || $data['quantity'] === '') {
            return null;
        }
        try {
            return ExactQty::parseStock((string) $data['quantity'], (int) $unit->scale);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['quantity' => $e->getMessage()]);
        }
    }

    private function locationId(mixed $id): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        $location = InventoryLocation::query()->find((int) $id);
        abort_unless($location, 404);
        if ($location->archived_at) {
            throw ValidationException::withMessages(['default_location_id' => Translations::get('inventory.location_archived')]);
        }
        if ($location->warehouse_id) {
            $warehouse = InventoryWarehouse::query()->find($location->warehouse_id);
            if (! $warehouse || $warehouse->archived_at) {
                throw ValidationException::withMessages(['default_location_id' => Translations::get('inventory.warehouse_archived')]);
            }
        }

        return $location->id;
    }

    private function locationKey(mixed $id): ?string
    {
        return $id ? InventoryLocation::query()->where('id', (int) $id)->value('key') : null;
    }

    private function listPayload(InventoryProduct $product): array
    {
        $item = $product->legacy_item_id ? InventoryItem::query()->find($product->legacy_item_id) : null;

        return [
            'id' => $product->public_id,
            'name' => $product->name,
            'brand' => $product->brand,
            'category' => $product->category,
            'photoUrl' => $product->photoUrl(true),
            'unit' => $product->stockUnit?->key,
            'quantity' => InventoryCatalog::quantityDisplay($item),
            'archived' => $product->archived_at !== null,
            'trackingMode' => InventoryTracking::mode($product),
        ];
    }

    private function detailPayload(InventoryProduct $product): array
    {
        $item = $product->legacyItem;

        return [
            ...$this->listPayload($product),
            'description' => $product->description,
            'model' => $product->model,
            'notes' => $product->notes,
            'stockUnit' => $product->stockUnit?->toPayload(),
            'purchaseUnit' => $product->purchaseUnit?->toPayload(),
            'purchaseToStock' => $product->purchase_to_stock,
            'defaultPackageId' => $product->default_package_id,
            'defaultLocationId' => $product->default_location_id,
            'minQuantity' => $product->min_quantity,
            'targetQuantity' => $product->target_quantity,
            'autoReplenish' => $product->auto_replenish,
            'shop' => $product->shop,
            'legacyFractionalCount' => $product->legacy_fractional_count,
            'photoUrl' => $product->photoUrl(),
            'photoThumbUrl' => $product->photoUrl(true),
            'offAcceptedAt' => optional($product->off_accepted_at)?->toIso8601String(),
            'offAttribution' => $product->off_attribution,
            'offSourceUrl' => $product->off_source_url,
            'imageLicense' => $product->image_license,
            'imageAttribution' => $product->image_attribution,
            'legacyItemId' => $product->legacy_item_id,
            'quantity' => InventoryCatalog::quantityDisplay($item),
            'packages' => $product->packages->map(fn (InventoryProductPackage $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'purchaseUnit' => $p->purchaseUnit?->key,
                'stockQuantity' => $p->stock_quantity,
                'locked' => $p->locked_at !== null,
            ])->values(),
            'barcodes' => $product->barcodes->map(fn (InventoryProductBarcode $b) => [
                'id' => $b->id,
                'code' => $b->code_raw,
                'format' => $b->format,
                'gtin14' => $b->gtin14,
                'packageId' => $b->package_id,
            ])->values(),
        ];
    }
}
