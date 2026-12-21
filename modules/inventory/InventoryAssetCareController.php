<?php

namespace Modules\Inventory;

use App\Http\Controllers\Controller;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InventoryAssetCareController extends Controller
{
    public function warranties(Request $request): Response
    {
        $taken = InventoryPage::take(InventoryAssetCare::warrantyQuery(
            $request->query('status') ?: 'all',
            trim((string) $request->query('q', '')) ?: null,
            $request->integer('warehouse') ?: null,
            $request->query('category'),
        ), $request);
        $paged = [
            'items' => $taken['items']->map(fn (InventoryAsset $asset) => InventoryAssetCare::payload($asset, $request->user()?->id, false))->values()->all(),
            'page' => $taken['page'],
        ];

        return Inertia::render('inventory/warranties', [
            'assets' => $paged['items'],
            'page' => $paged['page'],
            'query' => trim((string) $request->query('q', '')),
            'filters' => [
                'status' => $request->query('status') ?: 'all',
                'warehouse' => $request->integer('warehouse') ?: null,
                'category' => $request->query('category'),
            ],
            'warehouses' => InventoryWarehouse::payloadFor(),
            'categories' => InventoryCategory::payloadFor(),
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }

    public function maintenance(Request $request): Response
    {
        $q = trim((string) $request->query('q', '')) ?: null;
        $plans = InventoryPage::take(InventoryAssetCare::planQuery($request->query('bucket'), $q), $request);
        $recent = InventoryPage::take(InventoryAssetCare::recentMaintenanceQuery(), $request, InventoryPage::DEFAULT, 'recent_page');
        $repair = InventoryPage::take(InventoryAssetCare::repairQuery(), $request, InventoryPage::DEFAULT, 'repair_page');
        $overview = [
            'plans' => $plans['items']->map(fn ($plan) => InventoryAssetCare::planRow($plan))->values()->all(),
            'recent' => $recent['items']->map(fn ($row) => InventoryAssetCare::maintenancePayload($row) + [
                'asset' => $row->asset ? InventoryAssets::payload($row->asset) : null,
            ])->values()->all(),
            'repair' => $repair['items']->map(fn ($asset) => InventoryAssets::payload($asset))->values()->all(),
        ];

        return Inertia::render('inventory/maintenance', [
            'overview' => $overview,
            'page' => $plans['page'],
            'recentPage' => $recent['page'],
            'repairPage' => $repair['page'],
            'query' => trim((string) $request->query('q', '')),
            'bucket' => $request->query('bucket'),
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }

    public function summaries(): Response
    {
        return Inertia::render('inventory/asset-summaries', [
            'summaries' => InventoryAssetCare::summaries(),
            'warehouses' => InventoryWarehouse::payloadFor(),
            'familyId' => (int) CurrentFamily::id(),
        ]);
    }

    public function savePurchase(Request $request, string $asset): RedirectResponse
    {
        $model = $this->asset($asset);
        InventoryAssetCare::savePurchase($model, $request->validate([
            'purchased_on' => ['nullable', 'date'],
            'purchase_amount' => ['nullable', 'string', 'max:20'],
            'purchase_currency' => ['nullable', 'string', 'max:8'],
            'seller' => ['nullable', 'string', 'max:120'],
            'invoice_number' => ['nullable', 'string', 'max:80'],
            'purchase_notes' => ['nullable', 'string', 'max:2000'],
            'purchase_reference' => ['nullable', 'string', 'max:80'],
        ]), $request->user()->id);

        return back();
    }

    public function clearPurchase(Request $request, string $asset): RedirectResponse
    {
        InventoryAssetCare::clearPurchase($this->asset($asset), $request->user()->id);

        return back();
    }

    public function saveWarranty(Request $request, string $asset): RedirectResponse
    {
        InventoryAssetCare::saveWarranty($this->asset($asset), $request->validate([
            'warranty_provider' => ['nullable', 'string', 'max:120'],
            'warranty_starts_on' => ['nullable', 'date'],
            'warranty_expires_on' => ['nullable', 'date'],
            'warranty_months' => ['nullable', 'integer', 'min:1', 'max:240'],
            'warranty_reference' => ['nullable', 'string', 'max:80'],
            'warranty_notes' => ['nullable', 'string', 'max:2000'],
        ]), $request->user()->id);

        return back();
    }

    public function clearWarranty(Request $request, string $asset): RedirectResponse
    {
        InventoryAssetCare::clearWarranty($this->asset($asset), $request->user()->id);

        return back();
    }

    public function storeDocument(Request $request, string $asset): RedirectResponse
    {
        $model = $this->asset($asset);
        $data = $request->validate([
            'category' => ['required', Rule::in(InventoryAssetDocument::CATEGORIES)],
            'title' => ['nullable', 'string', 'max:120'],
            'document_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'maintenance_id' => ['nullable', 'integer'],
            'file' => ['required', 'file', 'max:'.InventoryAssetFiles::DOCUMENT_MAX_KB],
        ]);
        InventoryAssetCare::addDocument($model, $data, $request->file('file'), $request->user()->id);

        return back();
    }

    public function updateDocument(Request $request, string $asset, string $document): RedirectResponse
    {
        $row = $this->document($this->asset($asset), $document);
        InventoryAssetCare::updateDocument($row, $request->validate([
            'category' => ['nullable', Rule::in(InventoryAssetDocument::CATEGORIES)],
            'title' => ['nullable', 'string', 'max:120'],
            'document_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]));

        return back();
    }

    public function destroyDocument(Request $request, string $asset, string $document): RedirectResponse
    {
        InventoryAssetCare::deleteDocument($this->document($this->asset($asset), $document), $request->user()->id);

        return back();
    }

    public function documentFile(string $asset, string $document): StreamedResponse
    {
        $model = $this->asset($asset);
        $row = $this->document($model, $document);

        return InventoryAssetFiles::response(
            (int) $model->family_id,
            (int) $model->id,
            'documents',
            $row->storage_name,
            $row->mime,
            $row->original_name ?: $row->title,
            false,
        );
    }

    public function storePhoto(Request $request, string $asset): RedirectResponse
    {
        $model = $this->asset($asset);
        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:120'],
            'file' => ['required', 'file', 'max:'.InventoryAssetFiles::PHOTO_MAX_KB],
        ]);
        InventoryAssetCare::addPhoto($model, $data, $request->file('file'), $request->user()->id);

        return back();
    }

    public function destroyPhoto(string $asset, string $photo): RedirectResponse
    {
        $model = $this->asset($asset);
        $row = InventoryAssetPhoto::query()->where('asset_id', $model->id)->where('public_id', $photo)->firstOrFail();
        abort_unless((int) $row->family_id === (int) CurrentFamily::id(), 404);
        InventoryAssetCare::deletePhoto($row);

        return back();
    }

    public function photoFile(string $asset, string $photo): StreamedResponse
    {
        $model = $this->asset($asset);
        $row = InventoryAssetPhoto::query()->where('asset_id', $model->id)->where('public_id', $photo)->firstOrFail();
        abort_unless((int) $row->family_id === (int) CurrentFamily::id(), 404);

        return InventoryAssetFiles::response(
            (int) $model->family_id,
            (int) $model->id,
            'photos',
            $row->storage_name,
            $row->mime,
            $row->original_name ?: 'photo',
            true,
        );
    }

    public function storeMaintenance(Request $request, string $asset): RedirectResponse
    {
        InventoryAssetCare::addMaintenance($this->asset($asset), $request->validate([
            'serviced_on' => ['required', 'date'],
            'type' => ['required', Rule::in(InventoryAssetMaintenance::TYPES)],
            'title' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:4000'],
            'provider' => ['nullable', 'string', 'max:120'],
            'cost_amount' => ['nullable', 'string', 'max:20'],
            'cost_currency' => ['nullable', 'string', 'max:8'],
            'next_service_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]), $request->user()->id);

        return back();
    }

    public function updateMaintenance(Request $request, string $asset, string $maintenance): RedirectResponse
    {
        $row = $this->maintenanceRow($this->asset($asset), $maintenance);
        InventoryAssetCare::updateMaintenance($row, $request->validate([
            'serviced_on' => ['nullable', 'date'],
            'type' => ['nullable', Rule::in(InventoryAssetMaintenance::TYPES)],
            'title' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:4000'],
            'provider' => ['nullable', 'string', 'max:120'],
            'cost_amount' => ['nullable', 'string', 'max:20'],
            'cost_currency' => ['nullable', 'string', 'max:8'],
            'next_service_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]), $request->user()->id);

        return back();
    }

    public function destroyMaintenance(Request $request, string $asset, string $maintenance): RedirectResponse
    {
        InventoryAssetCare::deleteMaintenance($this->maintenanceRow($this->asset($asset), $maintenance), $request->user()->id);

        return back();
    }

    public function storePlan(Request $request, string $asset): RedirectResponse
    {
        InventoryAssetCare::addPlan($this->asset($asset), $request->validate([
            'due_on' => ['required', 'date'],
            'type' => ['required', Rule::in(InventoryAssetMaintenance::TYPES)],
            'title' => ['required', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]), $request->user()->id);

        return back();
    }

    public function completePlan(Request $request, string $asset, string $plan): RedirectResponse
    {
        $model = $this->asset($asset);
        $row = InventoryAssetPlan::query()->where('asset_id', $model->id)->where('public_id', $plan)->firstOrFail();
        abort_unless((int) $row->family_id === (int) CurrentFamily::id(), 404);
        InventoryAssetCare::completePlan($row, $request->validate([
            'serviced_on' => ['required', 'date'],
            'type' => ['nullable', Rule::in(InventoryAssetMaintenance::TYPES)],
            'title' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:4000'],
            'provider' => ['nullable', 'string', 'max:120'],
            'cost_amount' => ['nullable', 'string', 'max:20'],
            'cost_currency' => ['nullable', 'string', 'max:8'],
            'next_service_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]), $request->user()->id);

        return back();
    }

    public function linkSpend(Request $request, string $asset): RedirectResponse
    {
        InventoryAssetFinance::link($this->asset($asset), $request->validate([
            'spend_id' => ['required', 'integer'],
            'allocated_amount' => ['nullable', 'string', 'max:20'],
        ]), $request->user());

        return back();
    }

    public function unlinkSpend(Request $request, string $asset, int $spend): RedirectResponse
    {
        InventoryAssetFinance::unlink($this->asset($asset), $spend, $request->user());

        return back();
    }

    public function convertSpend(Request $request, string $asset): RedirectResponse
    {
        InventoryAssetFinance::convert($this->asset($asset), $request->validate([
            'amount' => ['nullable', 'string', 'max:20'],
            'currency' => ['nullable', 'string', 'max:8'],
            'spent_at' => ['nullable', 'date'],
            'category' => ['nullable', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:255'],
            'store' => ['nullable', 'string', 'max:120'],
            'list_id' => ['nullable', 'integer'],
            'idempotency_key' => ['required', 'string', 'max:80'],
            'confirm' => ['accepted'],
        ]), $request->user());

        return back();
    }

    private function asset(string $publicId): InventoryAsset
    {
        $asset = InventoryAsset::query()->where('public_id', $publicId)->firstOrFail();
        abort_unless((int) $asset->family_id === (int) CurrentFamily::id(), 404);

        return $asset;
    }

    private function document(InventoryAsset $asset, string $publicId): InventoryAssetDocument
    {
        $row = InventoryAssetDocument::query()->where('asset_id', $asset->id)->where('public_id', $publicId)->firstOrFail();
        abort_unless((int) $row->family_id === (int) CurrentFamily::id(), 404);

        return $row;
    }

    private function maintenanceRow(InventoryAsset $asset, string $publicId): InventoryAssetMaintenance
    {
        $row = InventoryAssetMaintenance::query()->where('asset_id', $asset->id)->where('public_id', $publicId)->firstOrFail();
        abort_unless((int) $row->family_id === (int) CurrentFamily::id(), 404);

        return $row;
    }
}
