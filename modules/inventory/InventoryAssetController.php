<?php

namespace Modules\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class InventoryAssetController extends Controller
{
    public function index(Request $request): Response
    {
        InventoryLocation::ensureDefaults();
        $q = trim((string) $request->query('q', ''));
        $assets = InventoryAsset::query()
            ->with(['product', 'location'])
            ->when($request->query('product'), fn ($query, $id) => $query->whereHas('product', fn ($p) => $p->where('public_id', $id)))
            ->when($request->integer('location'), fn ($query, $id) => $query->where('location_id', $id))
            ->when($request->integer('warehouse'), function ($query, $id) {
                $locationIds = InventoryLocation::query()->where('warehouse_id', $id)->pluck('id');
                $query->whereIn('location_id', $locationIds);
            })
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->query('condition'), fn ($query, $condition) => $query->where('condition', $condition))
            ->when($request->query('category'), fn ($query, $category) => $query->whereHas('product', fn ($p) => $p->where('category', $category)))
            ->when($request->query('warranty'), function ($query, $status) {
                if ($status === 'none') {
                    $query->whereNull('warranty_expires_on');
                } else {
                    InventoryWarranty::constrain($query, $status);
                }
            })
            ->when($request->boolean('archived'), fn ($query) => $query->whereNotNull('archived_at'), fn ($query) => $query->whereNull('archived_at'))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('name', 'like', '%'.$q.'%')
                        ->orWhere('asset_tag', 'like', '%'.$q.'%')
                        ->orWhere('serial_number', 'like', '%'.$q.'%')
                        ->orWhere('seller', 'like', '%'.$q.'%')
                        ->orWhere('warranty_provider', 'like', '%'.$q.'%')
                        ->orWhereHas('product', fn ($p) => $p->where('name', 'like', '%'.$q.'%')->orWhere('brand', 'like', '%'.$q.'%')->orWhere('model', 'like', '%'.$q.'%'))
                        ->orWhereHas('location', fn ($l) => $l->where('name', 'like', '%'.$q.'%'));
                });
            })
            ->when($request->query('maintenance'), function ($query, $status) {
                $today = FamilyClock::today();
                if ($status === 'repair') {
                    $query->where('status', 'repair');

                    return;
                }
                $query->whereHas('plans', function ($plans) use ($status, $today) {
                    $plans->whereNull('completed_at');
                    if ($status === 'overdue') {
                        $plans->whereDate('due_on', '<', $today);
                    } elseif ($status === 'due') {
                        $plans->whereDate('due_on', $today);
                    }
                });
            })
            ->orderBy('id');
        $taken = InventoryPage::take($assets, $request);
        $paged = [
            'items' => $taken['items']->map(fn (InventoryAsset $asset) => InventoryAssetCare::schemaReady() ? InventoryAssetCare::payload($asset, request()->user()?->id, false) : InventoryAssets::payload($asset))->values()->all(),
            'page' => $taken['page'],
        ];

        return Inertia::render('inventory/assets', [
            'assets' => $paged['items'],
            'page' => $paged['page'],
            'query' => $q,
            'filters' => [
                'product' => $request->query('product'),
                'category' => $request->query('category'),
                'warehouse' => $request->integer('warehouse') ?: null,
                'location' => $request->integer('location') ?: null,
                'status' => $request->query('status'),
                'condition' => $request->query('condition'),
                'warranty' => $request->query('warranty'),
                'maintenance' => $request->query('maintenance'),
                'archived' => $request->boolean('archived'),
            ],
            'products' => InventoryProduct::query()->where('tracking_mode', 'asset')->whereNull('archived_at')->orderBy('name')->get(['id', 'public_id', 'name', 'brand', 'model'])
                ->map(fn (InventoryProduct $p) => ['id' => $p->public_id, 'name' => $p->name, 'brand' => $p->brand, 'model' => $p->model])->values(),
            'categories' => InventoryCategory::payloadFor(),
            'warehouses' => InventoryWarehouse::payloadFor(),
            'locations' => InventoryLocation::forFamily()->map(fn (InventoryLocation $l) => [...$l->toPayload(), 'id' => $l->id, 'warehouseId' => $l->warehouse_id])->values(),
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }

    public function create(): Response
    {
        InventoryLocation::ensureDefaults();

        return Inertia::render('inventory/asset-register', [
            'products' => InventoryProduct::query()->where('tracking_mode', 'asset')->whereNull('archived_at')->orderBy('name')->get()
                ->map(fn (InventoryProduct $p) => ['id' => $p->public_id, 'name' => $p->name, 'brand' => $p->brand, 'model' => $p->model, 'defaultLocationId' => $p->default_location_id])->values(),
            'warehouses' => InventoryWarehouse::payloadFor(),
            'locations' => InventoryLocation::forFamily()->map(fn (InventoryLocation $l) => [...$l->toPayload(), 'id' => $l->id, 'warehouseId' => $l->warehouse_id])->values(),
            'categories' => InventoryCategory::payloadFor(),
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['nullable', 'string'],
            'name' => ['nullable', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:120'],
            'model' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:60'],
            'category_contract' => ['nullable', 'string', Rule::in(['canonical', 'legacy'])],
            'location_id' => ['required', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'count' => ['nullable', 'integer', 'min:1', 'max:100'],
            'asset_name' => ['nullable', 'string', 'max:120'],
            'asset_tag' => ['nullable', 'string', 'max:80'],
            'serial_number' => ['nullable', 'string', 'max:120'],
            'condition' => ['nullable', 'string', Rule::in(InventoryTracking::CONDITIONS)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'assets' => ['nullable', 'array', 'max:100'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ]);
        if (! empty($data['warehouse_id'])) {
            $location = InventoryLocation::query()->find((int) $data['location_id']);
            if (! $location || (int) $location->warehouse_id !== (int) $data['warehouse_id']) {
                throw ValidationException::withMessages(['location_id' => Translations::get('inventory.location_parent_invalid')]);
            }
        }
        $product = $this->productForRegistration($data, $request->user()->id);
        $payload = [
            'location_id' => $data['location_id'],
            'count' => $data['count'] ?? 1,
            'name' => $data['asset_name'] ?? null,
            'asset_tag' => $data['asset_tag'] ?? null,
            'serial_number' => $data['serial_number'] ?? null,
            'condition' => $data['condition'] ?? null,
            'notes' => $data['notes'] ?? null,
            'assets' => $data['assets'] ?? null,
            'idempotency_key' => trim((string) ($data['idempotency_key'] ?? '')) ?: 'ui:'.bin2hex(random_bytes(12)),
        ];
        $result = InventoryAssets::register($product, $payload, $request->user()->id);
        $first = $result['assets'][0]['id'] ?? null;

        return $first
            ? redirect()->route('inventory.assets.show', $first)
            : redirect()->route('inventory.assets');
    }

    public function show(string $asset): Response
    {
        $model = $this->asset($asset);
        $historyPage = InventoryPage::take(
            InventoryMovementAsset::query()->with(['movement'])->where('asset_id', $model->id)->orderByDesc('id'),
            request(),
            InventoryPage::DEFAULT,
            'history_page',
        );
        $history = $historyPage['items']->map(fn (InventoryMovementAsset $row) => [
            'id' => $row->id,
            'action' => $row->action,
            'fromStatus' => $row->from_status,
            'toStatus' => $row->to_status,
            'fromLocationId' => $row->from_location_id,
            'toLocationId' => $row->to_location_id,
            'movementId' => $row->movement_id,
            'type' => $row->movement?->type,
            'at' => optional($row->created_at)?->toIso8601String(),
        ])->values();
        $payload = InventoryAssetCare::schemaReady()
            ? InventoryAssetCare::payload($model->load(['product', 'location']), request()->user()?->id, false)
            : InventoryAssets::payload($model->load(['product', 'location']));
        $maintenancePage = ['page' => 1, 'perPage' => InventoryPage::DEFAULT, 'total' => 0, 'hasMore' => false, 'nextPage' => null];
        if (InventoryAssetCare::schemaReady()) {
            $payload['spends'] = InventoryAssetFinance::links($model, request()->user()?->id);
            $payload['conversion'] = InventoryAssetFinance::conversion($model, request()->user()?->id);
            $taken = InventoryPage::take(InventoryAssetCare::maintenanceQuery($model), request(), InventoryPage::DEFAULT, 'maint_page');
            $payload['maintenance'] = $taken['items']->map(fn ($row) => InventoryAssetCare::maintenancePayload($row))->values()->all();
            $maintenancePage = $taken['page'];
            $timeline = InventoryPage::slice(InventoryAssetCare::timeline($model), request(), InventoryPage::DEFAULT, 'history_page');
            $payload['timeline'] = $timeline['items'];
            $historyPage['page'] = $timeline['page'];
            $docTaken = InventoryPage::take(
                InventoryAssetDocument::query()->where('asset_id', $model->id)->orderByDesc('id'),
                request(),
                InventoryPage::DEFAULT,
                'doc_page',
            );
            $photoTaken = InventoryPage::take(
                InventoryAssetPhoto::query()->where('asset_id', $model->id)->orderByDesc('id'),
                request(),
                InventoryPage::DEFAULT,
                'photo_page',
            );
            $payload['documents'] = $docTaken['items']->map(fn ($row) => InventoryAssetCare::documentPayload($row))->values()->all();
            $payload['photos'] = $photoTaken['items']->map(fn ($row) => InventoryAssetCare::photoPayload($row))->values()->all();
            $documentPage = $docTaken['page'];
            $photoPage = $photoTaken['page'];
        }
        $documentPage = $documentPage ?? ['page' => 1, 'perPage' => InventoryPage::DEFAULT, 'total' => 0, 'hasMore' => false, 'nextPage' => null];
        $photoPage = $photoPage ?? ['page' => 1, 'perPage' => InventoryPage::DEFAULT, 'total' => 0, 'hasMore' => false, 'nextPage' => null];

        return Inertia::render('inventory/asset', [
            'asset' => $payload,
            'history' => $history,
            'historyPage' => $historyPage['page'],
            'maintenancePage' => $maintenancePage,
            'documentPage' => $documentPage,
            'photoPage' => $photoPage,
            'spendPicker' => InventoryAssetFinance::spendingAvailable() ? InventoryAssetFinance::picker((int) request()->user()->id) : [],
            'spendLists' => InventoryAssetFinance::spendingAvailable() ? InventoryAssetFinance::lists((int) request()->user()->id) : [],
            'spendingAvailable' => InventoryAssetFinance::spendingAvailable(),
            'locations' => InventoryLocation::forFamily()->map(fn (InventoryLocation $l) => [...$l->toPayload(), 'id' => $l->id, 'warehouseId' => $l->warehouse_id])->values(),
            'warehouses' => InventoryWarehouse::payloadFor(),
            'familyId' => (int) CurrentFamily::id(),
            'canManage' => request()->user()->can('manageMembers', Family::findOrFail(CurrentFamily::id())),
            'registrationCorrection' => InventoryAssets::registrationCorrection($model),
            'status' => request()->session()->get('status'),
        ]);
    }

    public function correctRegistration(Request $request, string $asset): RedirectResponse
    {
        $model = $this->asset($asset);
        InventoryAssets::correctRegistration($model, (int) $request->user()->id);

        return redirect()->route('inventory.assets.show', $model->public_id)
            ->with('status', Translations::get('inventory.correct_registration_done'));
    }

    public function update(Request $request, string $asset): RedirectResponse
    {
        $model = $this->asset($asset);
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'condition' => ['nullable', 'string', Rule::in(InventoryTracking::CONDITIONS)],
        ]);
        InventoryAssets::updateMetadata($model, $data);

        return back();
    }

    public function transfer(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'asset_ids' => ['required', 'array', 'min:1'],
            'asset_ids.*' => ['integer'],
            'to_location_id' => ['required', 'integer'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $first = InventoryAsset::query()->where('id', $data['asset_ids'][0])->firstOrFail();
        abort_unless((int) $first->family_id === (int) CurrentFamily::id(), 404);
        $product = InventoryProduct::query()->findOrFail($first->product_id);
        InventoryAssets::transfer($product, [
            'asset_ids' => $data['asset_ids'],
            'to_location_id' => $data['to_location_id'],
            'idempotency_key' => trim((string) ($data['idempotency_key'] ?? '')) ?: 'ui:'.bin2hex(random_bytes(12)),
            'note' => $data['note'] ?? null,
        ], $request->user()->id);

        return back();
    }

    public function status(Request $request, string $asset): RedirectResponse
    {
        $model = $this->asset($asset);
        $data = $request->validate(['status' => ['required', 'string', Rule::in(InventoryTracking::POSSESSED)]]);
        InventoryAssets::setPossessedStatus($model, $data, $request->user()->id);

        return back();
    }

    public function close(Request $request, string $asset): RedirectResponse
    {
        $model = $this->asset($asset);
        $data = $request->validate([
            'status' => ['required', 'string', Rule::in(InventoryTracking::CLOSED)],
            'reason' => ['required', 'string', 'max:255'],
            'closed_on' => ['nullable', 'date'],
            'close_notes' => ['nullable', 'string', 'max:2000'],
            'sale_amount' => ['nullable', 'string', 'max:20'],
            'sale_currency' => ['nullable', 'string', 'max:8'],
            'sale_recipient' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ]);
        InventoryAssets::close($model, $data + ['idempotency_key' => trim((string) ($data['idempotency_key'] ?? '')) ?: 'ui:'.bin2hex(random_bytes(12))], $request->user()->id);

        return back();
    }

    public function restore(Request $request, string $asset): RedirectResponse
    {
        $model = $this->asset($asset);
        $data = $request->validate([
            'location_id' => ['required', 'integer'],
            'idempotency_key' => ['nullable', 'string', 'max:80'],
        ]);
        InventoryAssets::restore($model, $data + ['idempotency_key' => trim((string) ($data['idempotency_key'] ?? '')) ?: 'ui:'.bin2hex(random_bytes(12))], $request->user()->id);

        return back();
    }

    public function qr(string $publicId): RedirectResponse
    {
        $asset = InventoryAsset::query()->where('public_id', $publicId)->firstOrFail();
        abort_unless((int) $asset->family_id === (int) CurrentFamily::id(), 404);

        return redirect()->route('inventory.assets.show', $asset->public_id);
    }

    private function asset(string $publicId): InventoryAsset
    {
        $asset = InventoryAsset::query()->where('public_id', $publicId)->firstOrFail();
        abort_unless((int) $asset->family_id === (int) CurrentFamily::id(), 404);

        return $asset;
    }

    /** @param  array<string, mixed>  $data */
    private function productForRegistration(array $data, int $userId): InventoryProduct
    {
        if (! empty($data['product_id'])) {
            $product = InventoryProduct::query()->where('public_id', $data['product_id'])->firstOrFail();
            abort_unless((int) $product->family_id === (int) CurrentFamily::id(), 404);

            return $product;
        }
        if (trim((string) ($data['name'] ?? '')) === '') {
            abort(422);
        }
        InventoryUnit::ensureDefaults();
        $item = InventoryItem::createFrom([
            'name' => $data['name'],
            'quantity' => null,
            'unit' => 'pieces',
            'category' => $data['category'] ?? null,
            'category_contract' => $data['category_contract'] ?? 'canonical',
            'auto_replenish' => false,
        ], $userId);
        $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
        $product->update([
            'tracking_mode' => 'asset',
            'brand' => $data['brand'] ?? null,
            'model' => $data['model'] ?? null,
            'stock_unit_id' => InventoryUnit::forKey('pieces')->id,
            'auto_replenish' => false,
        ]);

        return $product->fresh();
    }
}
