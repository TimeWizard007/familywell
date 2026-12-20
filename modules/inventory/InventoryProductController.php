<?php

namespace Modules\Inventory;

use App\Http\Controllers\Controller;
use App\Support\Media\StoredImage;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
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
            ->orderBy('name')
            ->get()
            ->map(fn (InventoryProduct $p) => $this->listPayload($p))
            ->values();

        return Inertia::render('inventory/products', [
            'products' => $products,
            'query' => $q,
            'archived' => $archived,
            'categories' => InventoryCategory::payloadFor(),
        ]);
    }

    public function show(string $product): Response
    {
        $model = $this->product($product);
        $model->load(['stockUnit', 'purchaseUnit', 'defaultPackage', 'defaultLocation', 'packages.purchaseUnit', 'barcodes', 'legacyItem']);
        if ($model->legacyItem) {
            InventoryCutover::ensureOpened($model->legacyItem);
        }

        $movements = InventoryMovement::query()->with(['user:id,name', 'lines'])->where('product_id', $model->id)->latest('created_at')->limit(30)->get()
            ->map(fn (InventoryMovement $m) => [
                'id' => $m->id,
                'type' => $m->type,
                'note' => $m->note,
                'user' => $m->user?->name,
                'at' => optional($m->created_at)->toIso8601String(),
                'canReverse' => ! in_array($m->type, ['opening', 'reverse'], true) && ! InventoryMovement::query()->where('reverses_id', $m->id)->exists(),
                'lines' => $m->lines->map(fn (InventoryMovementLine $l) => ['delta' => (string) $l->delta, 'batchId' => $l->batch_id, 'locationId' => $l->location_id])->values(),
            ])->values();

        return Inertia::render('inventory/product', [
            'product' => $this->detailPayload($model->fresh(['stockUnit', 'purchaseUnit', 'defaultPackage', 'defaultLocation', 'packages.purchaseUnit', 'barcodes', 'legacyItem'])),
            'stock' => InventoryStock::snapshot($model->fresh('stockUnit')),
            'movements' => $movements,
            'familyId' => (int) CurrentFamily::id(),
            'units' => InventoryUnit::query()->orderBy('id')->get()->map->toPayload()->values(),
            'categories' => InventoryCategory::payloadFor(),
            'locations' => InventoryLocation::forFamily()->map(fn (InventoryLocation $l) => [...$l->toPayload(), 'id' => $l->id])->values(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);
        InventoryUnit::ensureDefaults();
        $unit = InventoryUnit::forKey($data['stock_unit']);
        $item = InventoryItem::createFrom([
            'name' => $data['name'],
            'quantity' => null,
            'unit' => in_array($unit->key, InventoryItem::UNITS, true) ? $unit->key : 'pieces',
            'category' => $data['category'] ?? null,
            'location' => $this->locationKey($data['default_location_id'] ?? null),
            'shop' => $data['shop'] ?? null,
            'min_quantity' => $data['min_quantity'] ?? 0,
            'target_quantity' => $data['target_quantity'] ?? null,
            'auto_replenish' => $data['auto_replenish'] ?? true,
            'notes' => $data['notes'] ?? null,
        ], $request->user()->id);

        $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
        $this->fillCatalog($product, $data, $unit);
        InventoryCatalog::applyProductToLegacy($product);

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
        $this->fillCatalog($model, $data, $unit);
        InventoryCatalog::applyProductToLegacy($model);

        return back();
    }

    public function archive(string $product): RedirectResponse
    {
        $model = $this->product($product);
        DB::transaction(function () use ($model) {
            InventoryProduct::query()->where('id', $model->id)->lockForUpdate()->first();
            $model->update(['archived_at' => now()]);
        });

        return back();
    }

    public function restoreArchive(string $product): RedirectResponse
    {
        $model = $this->product($product);
        DB::transaction(function () use ($model) {
            InventoryProduct::query()->where('id', $model->id)->lockForUpdate()->first();
            $model->update(['archived_at' => null]);
        });

        return back();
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
            'photo' => ['required', 'image', 'max:12288'],
            'photo_thumb' => ['nullable', 'image', 'max:4096'],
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
            'stock_unit' => [$creating ? 'required' : 'sometimes', 'string', Rule::in(InventoryItem::UNITS)],
            'purchase_unit' => ['nullable', 'string', Rule::in(InventoryItem::UNITS)],
            'purchase_to_stock' => ['nullable', 'string', 'max:32'],
            'default_location_id' => ['nullable', 'integer'],
            'min_quantity' => ['nullable', 'string', 'max:32'],
            'target_quantity' => ['nullable', 'string', 'max:32'],
            'auto_replenish' => ['sometimes', 'boolean'],
            'shop' => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function fillCatalog(InventoryProduct $product, array $data, ?InventoryUnit $unit): void
    {
        $scale = (int) ($unit?->scale ?? $product->stockUnit?->scale ?? 6);
        $updates = [];
        foreach (['name', 'description', 'brand', 'notes', 'shop', 'auto_replenish'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }
        if (array_key_exists('category', $data)) {
            $updates['category'] = InventoryCategory::resolve($data['category']);
        }
        if ($unit) {
            $updates['stock_unit_id'] = $unit->id;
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

    private function locationId(mixed $id): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        $location = InventoryLocation::query()->find((int) $id);
        abort_unless($location, 404);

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
        ];
    }

    private function detailPayload(InventoryProduct $product): array
    {
        $item = $product->legacyItem;

        return [
            ...$this->listPayload($product),
            'description' => $product->description,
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
