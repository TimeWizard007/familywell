<?php

namespace Modules\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Spending\IconLibrary;
use Modules\Spending\SpendCategory;

class InventoryWarehouseController extends Controller
{
    public function index(Request $request): Response
    {
        InventoryLocation::ensureDefaults();
        $archived = $request->boolean('archived');
        $warehouses = InventoryWarehouse::forFamily(null, $archived)->map(function (InventoryWarehouse $warehouse) {
            $payload = $warehouse->toPayload();
            $locationIds = InventoryLocation::query()->where('warehouse_id', $warehouse->id)->pluck('id');
            $productCount = 0;
            $attention = 0;
            if ($locationIds->isNotEmpty()) {
                $productCount = (int) DB::table('inventory_balances')
                    ->whereIn('location_id', $locationIds)
                    ->where('quantity', '>', 0)
                    ->distinct()
                    ->count('product_id');
            }
            foreach (InventoryItem::query()->get() as $item) {
                $loc = InventoryLocation::query()->where('key', $item->location)->first();
                if ($loc && (int) $loc->warehouse_id === (int) $warehouse->id && $item->needsAttention()) {
                    $attention++;
                }
            }

            return $payload + [
                'locationCount' => $locationIds->count(),
                'productCount' => $productCount,
                'attention' => $attention,
            ];
        })->values();

        return Inertia::render('inventory/warehouses', [
            'warehouses' => $warehouses,
            'archived' => $archived,
            'canManage' => $this->canManage($request),
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }

    public function show(Request $request, string $publicId): Response
    {
        $warehouse = $this->warehouse($publicId);
        $q = trim((string) $request->query('q', ''));
        $locations = InventoryLocation::query()->where('warehouse_id', $warehouse->id)->orderBy('position')->orderBy('id')->get()
            ->map(fn (InventoryLocation $location) => [
                ...$location->toPayload(),
                'id' => $location->id,
                'breadcrumb' => InventoryWarehouseCatalog::breadcrumb($location),
            ])->values();
        $locationIds = $locations->pluck('id');
        $stockQuery = InventoryBalance::query()->with(['product.stockUnit', 'batch', 'location'])
            ->whereIn('location_id', $locationIds->isEmpty() ? [-1] : $locationIds)
            ->whereHas('product', function ($query) use ($q) {
                if ($q !== '') {
                    $query->where('name', 'like', '%'.$q.'%');
                }
            })
            ->orderBy('id');
        $stockTaken = InventoryPage::take($stockQuery, $request, InventoryPage::DEFAULT, 'stock_page');
        $stock = $stockTaken['items']->map(fn (InventoryBalance $balance) => [
            'product' => $balance->product?->name,
            'publicId' => $balance->product?->public_id,
            'quantity' => ExactQty::fromDb($balance->quantity) ?? '0',
            'unit' => $balance->product?->stockUnit?->key,
            'locationId' => $balance->location_id,
            'location' => $balance->location?->name,
            'expiresOn' => optional($balance->batch?->expires_on)->toDateString(),
            'lotCode' => $balance->batch?->lot_code,
            'unknown' => false,
        ])->values()->all();
        $moveTaken = InventoryPage::take(
            InventoryMovementLine::query()->with(['movement.product.stockUnit', 'location'])->where('warehouse_id', $warehouse->id)->orderByDesc('id'),
            $request,
            InventoryPage::DEFAULT,
            'move_page',
        );
        $movements = $moveTaken['items']->map(fn (InventoryMovementLine $line) => [
            'id' => $line->id,
            'product' => $line->movement?->product?->name,
            'productId' => $line->movement?->product?->public_id,
            'location' => $line->location?->name,
            'type' => $line->movement?->type,
            'delta' => (string) $line->delta,
            'unit' => $line->movement?->product?->stockUnit?->key,
        ])->values();

        $assetTaken = ['items' => collect(), 'page' => ['page' => 1, 'perPage' => InventoryPage::DEFAULT, 'total' => 0, 'hasMore' => false, 'nextPage' => null]];
        if (InventoryAssets::schemaReady() && $locationIds->isNotEmpty()) {
            $assetTaken = InventoryPage::take(
                InventoryAsset::query()->with(['product', 'location'])
                    ->whereIn('location_id', $locationIds)
                    ->whereNull('archived_at')
                    ->whereIn('status', InventoryTracking::POSSESSED)
                    ->orderBy('id'),
                $request,
                InventoryPage::DEFAULT,
                'asset_page',
            );
        }
        $assets = collect($assetTaken['items'])->map(fn (InventoryAsset $asset) => InventoryAssets::payload($asset))->values()->all();
        $stockPage = $stockTaken;
        $assetPage = $assetTaken;
        $movePage = $moveTaken;

        return Inertia::render('inventory/warehouse', [
            'warehouse' => $warehouse->toPayload(),
            'locations' => $locations,
            'stock' => $stock,
            'assets' => $assets,
            'query' => $q,
            'movements' => $movements,
            'stockPage' => $stockPage['page'],
            'assetPage' => $assetPage['page'],
            'movePage' => $movePage['page'],
            'canManage' => $this->canManage($request),
            'warehouses' => InventoryWarehouse::payloadFor(),
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $this->validated($request);
        InventoryWarehouseCatalog::ensure();
        $warehouse = new InventoryWarehouse([
            'family_id' => (int) CurrentFamily::id(),
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'icon' => $data['icon'] ?? InventoryWarehouse::CUSTOM_ICON,
            'color' => $data['color'] ?? InventoryWarehouse::DEFAULT_COLOR,
            'position' => ((int) InventoryWarehouse::query()->max('position')) + 1,
            'is_default' => false,
        ]);
        $this->saveUnique($warehouse);
        InventoryWarehouseCatalog::broadcastChanged();

        return redirect()->route('inventory.warehouses.show', $warehouse->public_id);
    }

    public function update(Request $request, int $warehouse): RedirectResponse
    {
        $this->authorizeManage($request);
        $model = InventoryWarehouse::query()->findOrFail($warehouse);
        $data = $this->validated($request, false);
        $updates = [];
        foreach (['name', 'description', 'icon', 'color'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }
        if ($updates) {
            $model->fill($updates);
            $this->saveUnique($model);
            InventoryWarehouseCatalog::broadcastChanged();
        }

        return back();
    }

    public function reorder(Request $request): RedirectResponse
    {
        $this->authorizeManage($request);
        $data = $request->validate(['ids' => ['required', 'array'], 'ids.*' => ['integer']]);
        DB::transaction(function () use ($data) {
            InventoryWarehouseCatalog::lockFamilyWarehouses((int) CurrentFamily::id());
            foreach (array_values($data['ids']) as $i => $id) {
                InventoryWarehouse::query()->where('id', $id)->update(['position' => $i]);
            }
        });
        InventoryWarehouseCatalog::broadcastChanged();

        return back();
    }

    public function makeDefault(Request $request, int $warehouse): RedirectResponse
    {
        $this->authorizeManage($request);
        InventoryWarehouseCatalog::setDefault(InventoryWarehouse::query()->findOrFail($warehouse));
        InventoryWarehouseCatalog::broadcastChanged();

        return back();
    }

    public function archive(Request $request, int $warehouse): RedirectResponse
    {
        $this->authorizeManage($request);
        $model = InventoryWarehouse::query()->findOrFail($warehouse);
        DB::transaction(function () use ($model) {
            InventoryWarehouseCatalog::lockFamilyWarehouses((int) CurrentFamily::id());
            $fresh = $model->fresh();
            InventoryWarehouseCatalog::assertCanArchive($fresh);
            $fresh->update(['archived_at' => now(), 'is_default' => false]);
        });
        InventoryWarehouseCatalog::broadcastChanged();

        return redirect()->route('inventory.warehouses');
    }

    public function restore(Request $request, int $warehouse): RedirectResponse
    {
        $this->authorizeManage($request);
        $model = InventoryWarehouse::query()->findOrFail($warehouse);
        DB::transaction(function () use ($model) {
            InventoryWarehouseCatalog::lockFamilyWarehouses((int) CurrentFamily::id());
            $model->update(['archived_at' => null]);
        });
        InventoryWarehouseCatalog::broadcastChanged();

        return back();
    }

    private function warehouse(string $publicId): InventoryWarehouse
    {
        $warehouse = InventoryWarehouse::query()->where('public_id', $publicId)->first();
        abort_unless($warehouse && (int) $warehouse->family_id === (int) CurrentFamily::id(), 404);

        return $warehouse;
    }

    /** @return array{name?:string,description?:?string,icon?:?string,color?:?string} */
    private function validated(Request $request, bool $creating = true): array
    {
        $data = $request->validate([
            'name' => [$creating ? 'required' : 'sometimes', 'required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'icon' => ['nullable', 'string', Rule::in(IconLibrary::names())],
            'color' => ['nullable', 'string', Rule::in(SpendCategory::COLORS)],
        ]);
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }

        return $data;
    }

    private function saveUnique(InventoryWarehouse $warehouse): void
    {
        $warehouse->name_key = InventoryWarehouse::nameKey((string) $warehouse->name);
        $clash = InventoryWarehouse::query()
            ->where('family_id', $warehouse->family_id ?: CurrentFamily::id())
            ->where('name_key', $warehouse->name_key)
            ->when($warehouse->id, fn ($q) => $q->where('id', '!=', $warehouse->id))
            ->exists();
        if ($clash) {
            throw ValidationException::withMessages(['name' => Translations::get('inventory.warehouse_name_taken')]);
        }
        try {
            $warehouse->save();
        } catch (\Throwable $e) {
            if (str_contains($e->getMessage(), 'name_key') || str_contains($e->getMessage(), 'UNIQUE')) {
                throw ValidationException::withMessages(['name' => Translations::get('inventory.warehouse_name_taken')]);
            }
            throw $e;
        }
    }

    private function canManage(Request $request): bool
    {
        return $request->user()->can('manageMembers', Family::findOrFail(CurrentFamily::id()));
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($this->canManage($request), 403);
    }
}
