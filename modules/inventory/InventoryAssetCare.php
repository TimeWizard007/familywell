<?php

namespace Modules\Inventory;

use App\Events\InventoryChanged;
use App\Support\Realtime;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Purchase, warranty, documents, photos, maintenance and the metadata timeline.
 * These operations never write stock. Lifecycle quantity still belongs to InventoryAssets.
 */
final class InventoryAssetCare
{
    public static function schemaReady(): bool
    {
        return Schema::hasTable('inventory_asset_documents') && Schema::hasColumn('inventory_assets', 'purchased_on');
    }

    public static function payload(InventoryAsset $asset, ?int $userId = null, bool $details = true): array
    {
        $base = InventoryAssets::payload($asset);
        if (! self::schemaReady()) {
            return $base;
        }
        $familyId = (int) $asset->family_id;
        $starts = optional($asset->warranty_starts_on)?->toDateString();
        $expires = optional($asset->warranty_expires_on)?->toDateString();
        $row = $base + [
            'purchasedOn' => optional($asset->purchased_on)?->toDateString(),
            'purchaseAmount' => $asset->purchase_amount,
            'purchaseAmountMajor' => InventoryMoney::major($asset->purchase_amount),
            'purchaseCurrency' => $asset->purchase_currency,
            'seller' => $asset->seller,
            'invoiceNumber' => $asset->invoice_number,
            'purchaseNotes' => $asset->purchase_notes,
            'purchaseReference' => $asset->purchase_reference,
            'warrantyProvider' => $asset->warranty_provider,
            'warrantyStartsOn' => $starts,
            'warrantyExpiresOn' => $expires,
            'warrantyReference' => $asset->warranty_reference,
            'warrantyNotes' => $asset->warranty_notes,
            'warrantyStatus' => InventoryWarranty::status($starts, $expires, $familyId),
            'warrantyProgress' => InventoryWarranty::progress($starts, $expires, $familyId),
            'closedOn' => optional($asset->closed_on)?->toDateString(),
            'closeReason' => $asset->close_reason,
            'closeNotes' => $asset->close_notes,
            'saleAmount' => $asset->sale_amount,
            'saleAmountMajor' => InventoryMoney::major($asset->sale_amount),
            'saleCurrency' => $asset->sale_currency,
            'saleRecipient' => $asset->possessed() ? null : $asset->sale_recipient,
            'plans' => self::plans($asset),
            'currencies' => InventoryMoney::currencies(),
            'defaultCurrency' => InventoryAssetFinance::defaultCurrency($familyId),
        ];
        if (! $details) {
            return $row;
        }

        return $row + [
            'documents' => self::documents($asset),
            'photos' => self::photos($asset),
            'maintenance' => self::maintenance($asset),
            'spends' => InventoryAssetFinance::links($asset, $userId),
            'conversion' => InventoryAssetFinance::conversion($asset, $userId),
            'timeline' => self::timeline($asset),
        ];
    }

    /** @param  array<string, mixed>  $input */
    public static function savePurchase(InventoryAsset $asset, array $input, ?int $userId): array
    {
        return self::locked($asset, function (InventoryAsset $locked) use ($input, $userId) {
            $amount = array_key_exists('purchase_amount', $input) ? InventoryMoney::parse($input['purchase_amount'], 'purchase_amount') : $locked->purchase_amount;
            $currency = array_key_exists('purchase_currency', $input) ? InventoryMoney::currency($input['purchase_currency'] ?? null, 'purchase_currency') : $locked->purchase_currency;
            [$amount, $currency] = InventoryMoney::requirePair($amount, $currency, 'purchase_amount', 'purchase_currency');
            $locked->update([
                'purchased_on' => self::optionalDate($input['purchased_on'] ?? $locked->purchased_on, 'purchased_on', false),
                'purchase_amount' => $amount,
                'purchase_currency' => $currency,
                'seller' => self::optionalText($input['seller'] ?? $locked->seller, 120),
                'invoice_number' => self::optionalText($input['invoice_number'] ?? $locked->invoice_number, 80),
                'purchase_notes' => self::optionalText($input['purchase_notes'] ?? $locked->purchase_notes, 2000),
                'purchase_reference' => self::optionalText($input['purchase_reference'] ?? $locked->purchase_reference, 80),
            ]);
            self::event($locked, 'purchase_updated', optional($locked->purchased_on)?->toDateString(), $userId);

            return self::payload($locked->fresh(['product', 'location']), $userId);
        });
    }

    public static function clearPurchase(InventoryAsset $asset, ?int $userId): array
    {
        return self::locked($asset, function (InventoryAsset $locked) use ($userId) {
            $locked->update([
                'purchased_on' => null,
                'purchase_amount' => null,
                'purchase_currency' => null,
                'seller' => null,
                'invoice_number' => null,
                'purchase_notes' => null,
                'purchase_reference' => null,
            ]);
            self::event($locked, 'purchase_cleared', null, $userId);

            return self::payload($locked->fresh(['product', 'location']), $userId);
        });
    }

    /** @param  array<string, mixed>  $input */
    public static function saveWarranty(InventoryAsset $asset, array $input, ?int $userId): array
    {
        return self::locked($asset, function (InventoryAsset $locked) use ($input, $userId) {
            $starts = self::optionalDate($input['warranty_starts_on'] ?? null, 'warranty_starts_on', true);
            $expires = self::optionalDate($input['warranty_expires_on'] ?? null, 'warranty_expires_on', true);
            $months = isset($input['warranty_months']) && $input['warranty_months'] !== '' && $input['warranty_months'] !== null
                ? (int) $input['warranty_months'] : null;
            if ($months !== null) {
                if ($months < 1 || $months > 240) {
                    throw ValidationException::withMessages(['warranty_months' => Translations::get('inventory.warranty_duration_invalid')]);
                }
                if (! $starts) {
                    throw ValidationException::withMessages(['warranty_starts_on' => Translations::get('inventory.warranty_start_required')]);
                }
                $expires ??= InventoryWarranty::expiryFromDuration($starts, $months);
            }
            if ($starts && $expires && $expires < $starts) {
                throw ValidationException::withMessages(['warranty_expires_on' => Translations::get('inventory.warranty_dates_invalid')]);
            }
            $locked->update([
                'warranty_provider' => self::optionalText($input['warranty_provider'] ?? null, 120),
                'warranty_starts_on' => $starts,
                'warranty_expires_on' => $expires,
                'warranty_reference' => self::optionalText($input['warranty_reference'] ?? null, 80),
                'warranty_notes' => self::optionalText($input['warranty_notes'] ?? null, 2000),
            ]);
            self::event($locked, 'warranty_updated', $expires, $userId);
            InventoryAssetReminders::seedAsset($locked->fresh());

            return self::payload($locked->fresh(['product', 'location']), $userId);
        });
    }

    public static function clearWarranty(InventoryAsset $asset, ?int $userId): array
    {
        return self::locked($asset, function (InventoryAsset $locked) use ($userId) {
            $locked->update([
                'warranty_provider' => null,
                'warranty_starts_on' => null,
                'warranty_expires_on' => null,
                'warranty_reference' => null,
                'warranty_notes' => null,
            ]);
            self::event($locked, 'warranty_cleared', null, $userId);

            return self::payload($locked->fresh(['product', 'location']), $userId);
        });
    }

    /** @param  array<string, mixed>  $input */
    public static function recordClose(InventoryAsset $asset, array $input, ?int $userId): void
    {
        $amount = array_key_exists('sale_amount', $input) ? InventoryMoney::parse($input['sale_amount'], 'sale_amount') : null;
        $currency = array_key_exists('sale_currency', $input) ? InventoryMoney::currency($input['sale_currency'] ?? null, 'sale_currency') : null;
        [$amount, $currency] = InventoryMoney::requirePair($amount, $currency, 'sale_amount', 'sale_currency');
        $asset->update([
            'closed_on' => self::optionalDate($input['closed_on'] ?? FamilyClock::today($asset->family_id), 'closed_on', false) ?? FamilyClock::today($asset->family_id),
            'close_reason' => self::optionalText($input['reason'] ?? $input['close_reason'] ?? null, 255),
            'close_notes' => self::optionalText($input['close_notes'] ?? $input['note'] ?? null, 2000),
            'sale_amount' => $amount,
            'sale_currency' => $currency,
            'sale_recipient' => self::optionalText($input['sale_recipient'] ?? null, 120),
        ]);
        self::event($asset, 'ownership_ended', optional($asset->closed_on)?->toDateString(), $userId, [
            'status' => $asset->status,
        ]);
    }

    public static function clearClose(InventoryAsset $asset, ?int $userId): void
    {
        $asset->update([
            'closed_on' => null,
            'close_reason' => null,
            'close_notes' => null,
            'sale_amount' => null,
            'sale_currency' => null,
            'sale_recipient' => null,
        ]);
        self::event($asset, 'ownership_restored', FamilyClock::today($asset->family_id), $userId);
    }

    /** @param  array<string, mixed>  $input */
    public static function addDocument(InventoryAsset $asset, array $input, UploadedFile $file, ?int $userId): array
    {
        $inspected = InventoryAssetFiles::inspect($file, false);
        $storage = null;
        try {
            return self::locked($asset, function (InventoryAsset $locked) use ($input, $file, $userId, $inspected, &$storage) {
                if (InventoryAssetDocument::query()->where('asset_id', $locked->id)->count() >= InventoryAssetFiles::DOCUMENT_LIMIT) {
                    throw ValidationException::withMessages(['file' => Translations::get('inventory.document_limit')]);
                }
                $category = (string) ($input['category'] ?? 'other');
                if (! in_array($category, InventoryAssetDocument::CATEGORIES, true)) {
                    throw ValidationException::withMessages(['category' => Translations::get('inventory.document_category_invalid')]);
                }
                $maintenanceId = isset($input['maintenance_id']) ? (int) $input['maintenance_id'] : null;
                if ($maintenanceId) {
                    $ok = InventoryAssetMaintenance::query()->where('id', $maintenanceId)->where('asset_id', $locked->id)->exists();
                    abort_unless($ok, 404);
                }
                $storage = InventoryAssetFiles::store((int) $locked->family_id, (int) $locked->id, 'documents', $inspected['ext'], $inspected['contents']);
                $document = InventoryAssetDocument::query()->create([
                    'family_id' => $locked->family_id,
                    'asset_id' => $locked->id,
                    'maintenance_id' => $maintenanceId,
                    'category' => $category,
                    'title' => self::optionalText($input['title'] ?? $file->getClientOriginalName(), 120) ?: 'Document',
                    'original_name' => self::safeOriginal($file->getClientOriginalName()),
                    'storage_name' => $storage,
                    'mime' => $inspected['mime'],
                    'byte_size' => $inspected['bytes'],
                    'sha256' => $inspected['sha256'],
                    'document_on' => self::optionalDate($input['document_on'] ?? null, 'document_on', true),
                    'notes' => self::optionalText($input['notes'] ?? null, 2000),
                    'uploaded_by' => $userId,
                ]);
                self::event($locked, 'document_added', optional($document->document_on)?->toDateString(), $userId, [
                    'document' => $document->public_id,
                    'category' => $document->category,
                ]);

                return self::documentPayload($document);
            });
        } catch (\Throwable $e) {
            if ($storage) {
                InventoryAssetFiles::delete((int) $asset->family_id, (int) $asset->id, 'documents', $storage);
            }
            throw $e;
        }
    }

    public static function updateDocument(InventoryAssetDocument $document, array $input): array
    {
        $category = (string) ($input['category'] ?? $document->category);
        if (! in_array($category, InventoryAssetDocument::CATEGORIES, true)) {
            throw ValidationException::withMessages(['category' => Translations::get('inventory.document_category_invalid')]);
        }
        $document->update([
            'category' => $category,
            'title' => self::optionalText($input['title'] ?? $document->title, 120) ?: $document->title,
            'document_on' => array_key_exists('document_on', $input) ? self::optionalDate($input['document_on'], 'document_on', true) : $document->document_on,
            'notes' => array_key_exists('notes', $input) ? self::optionalText($input['notes'], 2000) : $document->notes,
        ]);
        self::broadcast((int) $document->family_id);

        return self::documentPayload($document->fresh());
    }

    public static function deleteDocument(InventoryAssetDocument $document, ?int $userId): void
    {
        $asset = InventoryAsset::query()->findOrFail($document->asset_id);
        $pending = null;
        self::locked($asset, function (InventoryAsset $locked) use ($document, $userId, &$pending) {
            $row = InventoryAssetDocument::query()->where('id', $document->id)->lockForUpdate()->firstOrFail();
            $storage = $row->storage_name;
            $row->delete();
            $still = InventoryAssetDocument::query()->where('storage_name', $storage)->exists()
                || InventoryAssetPhoto::query()->where('storage_name', $storage)->exists();
            if (! $still) {
                $pending = ['family' => (int) $locked->family_id, 'asset' => (int) $locked->id, 'kind' => 'documents', 'storage' => $storage];
            }
            self::event($locked, 'document_deleted', null, $userId);
        });
        if ($pending) {
            InventoryAssetFiles::deleteOrQueue($pending['family'], $pending['asset'], $pending['kind'], $pending['storage']);
        }
    }

    public static function addPhoto(InventoryAsset $asset, array $input, UploadedFile $file, ?int $userId): array
    {
        $inspected = InventoryAssetFiles::inspect($file, true);
        $storage = null;
        try {
            return self::locked($asset, function (InventoryAsset $locked) use ($input, $file, $userId, $inspected, &$storage) {
                if (InventoryAssetPhoto::query()->where('asset_id', $locked->id)->count() >= InventoryAssetFiles::PHOTO_LIMIT) {
                    throw ValidationException::withMessages(['file' => Translations::get('inventory.photo_limit')]);
                }
                $storage = InventoryAssetFiles::store((int) $locked->family_id, (int) $locked->id, 'photos', $inspected['ext'], $inspected['contents']);
                $photo = InventoryAssetPhoto::query()->create([
                    'family_id' => $locked->family_id,
                    'asset_id' => $locked->id,
                    'title' => self::optionalText($input['title'] ?? null, 120),
                    'original_name' => self::safeOriginal($file->getClientOriginalName()),
                    'storage_name' => $storage,
                    'mime' => $inspected['mime'],
                    'byte_size' => $inspected['bytes'],
                    'width' => $inspected['width'],
                    'height' => $inspected['height'],
                    'sha256' => $inspected['sha256'],
                    'uploaded_by' => $userId,
                ]);
                self::event($locked, 'photo_added', null, $userId);

                return self::photoPayload($photo);
            });
        } catch (\Throwable $e) {
            if ($storage) {
                InventoryAssetFiles::delete((int) $asset->family_id, (int) $asset->id, 'photos', $storage);
            }
            throw $e;
        }
    }

    public static function deletePhoto(InventoryAssetPhoto $photo): void
    {
        $asset = InventoryAsset::query()->findOrFail($photo->asset_id);
        $pending = null;
        self::locked($asset, function (InventoryAsset $locked) use ($photo, &$pending) {
            $row = InventoryAssetPhoto::query()->where('id', $photo->id)->lockForUpdate()->firstOrFail();
            $storage = $row->storage_name;
            $row->delete();
            if (! InventoryAssetPhoto::query()->where('storage_name', $storage)->exists()) {
                $pending = ['family' => (int) $locked->family_id, 'asset' => (int) $locked->id, 'kind' => 'photos', 'storage' => $storage];
            }
        });
        if ($pending) {
            InventoryAssetFiles::deleteOrQueue($pending['family'], $pending['asset'], $pending['kind'], $pending['storage']);
        }
    }

    /** @param  array<string, mixed>  $input */
    public static function addMaintenance(InventoryAsset $asset, array $input, ?int $userId): array
    {
        return self::locked($asset, function (InventoryAsset $locked) use ($input, $userId) {
            $row = self::writeMaintenance($locked, $input, $userId, null);
            if (! empty($input['next_service_on'])) {
                self::writePlan($locked, [
                    'due_on' => $input['next_service_on'],
                    'type' => $input['type'] ?? 'other',
                    'title' => $input['title'] ?? 'Next service',
                    'notes' => $input['notes'] ?? null,
                ], $userId);
            }
            self::event($locked, 'maintenance_added', optional($row->serviced_on)?->toDateString(), $userId);
            InventoryAssetReminders::seedAsset($locked->fresh());

            return self::maintenancePayload($row);
        });
    }

    public static function updateMaintenance(InventoryAssetMaintenance $row, array $input, ?int $userId): array
    {
        $asset = InventoryAsset::query()->findOrFail($row->asset_id);

        return self::locked($asset, function (InventoryAsset $locked) use ($row, $input) {
            $fresh = InventoryAssetMaintenance::query()->where('id', $row->id)->lockForUpdate()->firstOrFail();
            $fresh->update(self::maintenanceAttributes($input, $fresh));

            return self::maintenancePayload($fresh->fresh());
        });
    }

    public static function deleteMaintenance(InventoryAssetMaintenance $row, ?int $userId): void
    {
        $asset = InventoryAsset::query()->findOrFail($row->asset_id);
        self::locked($asset, function (InventoryAsset $locked) use ($row, $userId) {
            $fresh = InventoryAssetMaintenance::query()->where('id', $row->id)->lockForUpdate()->firstOrFail();
            InventoryAssetDocument::query()->where('maintenance_id', $fresh->id)->update(['maintenance_id' => null]);
            $fresh->delete();
            self::event($locked, 'maintenance_deleted', null, $userId);
        });
    }

    /** @param  array<string, mixed>  $input */
    public static function addPlan(InventoryAsset $asset, array $input, ?int $userId): array
    {
        return self::locked($asset, function (InventoryAsset $locked) use ($input, $userId) {
            $plan = self::writePlan($locked, $input, $userId);
            InventoryAssetReminders::seedAsset($locked->fresh());

            return self::planPayload($plan);
        });
    }

    /** @param  array<string, mixed>  $input */
    public static function completePlan(InventoryAssetPlan $plan, array $input, ?int $userId): array
    {
        $asset = InventoryAsset::query()->findOrFail($plan->asset_id);

        return self::locked($asset, function (InventoryAsset $locked) use ($plan, $input, $userId) {
            $fresh = InventoryAssetPlan::query()->where('id', $plan->id)->lockForUpdate()->firstOrFail();
            if ($fresh->completed_at) {
                $existing = InventoryAssetMaintenance::query()->find($fresh->completed_maintenance_id);

                return [
                    'plan' => self::planPayload($fresh),
                    'maintenance' => $existing ? self::maintenancePayload($existing) : null,
                    'replayed' => true,
                ];
            }
            $row = self::writeMaintenance($locked, $input + [
                'type' => $input['type'] ?? $fresh->type,
                'title' => $input['title'] ?? $fresh->title,
            ], $userId, $fresh->id);
            $fresh->update(['completed_at' => now(), 'completed_maintenance_id' => $row->id]);
            if (! empty($input['next_service_on'])) {
                self::writePlan($locked, [
                    'due_on' => $input['next_service_on'],
                    'type' => $row->type,
                    'title' => $row->title,
                ], $userId);
            }
            self::event($locked, 'maintenance_completed', optional($row->serviced_on)?->toDateString(), $userId);
            InventoryAssetReminders::seedAsset($locked->fresh());

            return ['plan' => self::planPayload($fresh->fresh()), 'maintenance' => self::maintenancePayload($row), 'replayed' => false];
        });
    }

    public static function timeline(InventoryAsset $asset): array
    {
        $movements = InventoryMovementAsset::query()->with('movement')->where('asset_id', $asset->id)->orderBy('id')->get()
            ->map(fn (InventoryMovementAsset $row) => [
                'kind' => 'movement',
                'action' => $row->action,
                'eventOn' => optional($row->created_at)?->toDateString(),
                'recordedAt' => optional($row->created_at)?->toIso8601String(),
                'fromStatus' => $row->from_status,
                'toStatus' => $row->to_status,
                'movementId' => $row->movement_id,
            ]);
        $events = self::schemaReady()
            ? InventoryAssetEvent::query()->where('asset_id', $asset->id)->orderBy('id')->get()
                ->map(fn (InventoryAssetEvent $row) => [
                    'kind' => 'event',
                    'action' => $row->kind,
                    'eventOn' => optional($row->event_on)?->toDateString(),
                    'recordedAt' => optional($row->created_at)?->toIso8601String(),
                    'payload' => $row->payload,
                ])
            : collect();
        $maintenance = self::schemaReady()
            ? InventoryAssetMaintenance::query()->where('asset_id', $asset->id)->orderBy('serviced_on')->orderBy('id')->get()
                ->map(fn (InventoryAssetMaintenance $row) => [
                    'kind' => 'maintenance',
                    'action' => 'maintenance',
                    'eventOn' => optional($row->serviced_on)?->toDateString(),
                    'recordedAt' => optional($row->created_at)?->toIso8601String(),
                    'title' => $row->title,
                ])
            : collect();

        return $movements->concat($events)->concat($maintenance)
            ->sortBy(fn ($row) => ($row['eventOn'] ?? '').'|'.($row['recordedAt'] ?? ''))
            ->values()
            ->all();
    }

    public static function warrantyQuery(?string $status, ?string $q, ?int $warehouse, ?string $category)
    {
        $status = $status ?: 'all';
        $query = InventoryAsset::query()->with(['product', 'location'])->whereNull('archived_at');
        if ($status === 'none') {
            $query->whereNull('warranty_expires_on')->whereNull('warranty_provider')->whereNull('warranty_starts_on');
        } else {
            InventoryWarranty::constrain($query, $status);
        }
        if ($warehouse) {
            $ids = InventoryLocation::query()->where('warehouse_id', $warehouse)->pluck('id');
            $query->whereIn('location_id', $ids);
        }
        if ($category) {
            $query->whereHas('product', fn ($p) => $p->where('category', $category));
        }
        if ($q) {
            $query->where(function ($inner) use ($q) {
                $inner->where('name', 'like', '%'.$q.'%')
                    ->orWhere('warranty_provider', 'like', '%'.$q.'%')
                    ->orWhere('serial_number', 'like', '%'.$q.'%')
                    ->orWhereHas('product', fn ($p) => $p->where('name', 'like', '%'.$q.'%')->orWhere('brand', 'like', '%'.$q.'%'));
            });
        }

        return $query->orderBy('warranty_expires_on')->orderBy('id');
    }

    public static function warranties(?string $status, ?string $q, ?int $warehouse, ?string $category): array
    {
        return self::warrantyQuery($status, $q, $warehouse, $category)->get()
            ->map(fn (InventoryAsset $asset) => self::payload($asset, null, false))
            ->values()
            ->all();
    }

    public static function planQuery(?string $bucket, ?string $q)
    {
        $today = FamilyClock::today();
        $query = InventoryAssetPlan::query()->with('asset.product', 'asset.location')
            ->whereNull('completed_at')
            ->whereHas('asset', fn ($a) => $a->whereNull('archived_at')->whereIn('status', InventoryTracking::POSSESSED));
        if ($bucket === 'overdue') {
            $query->whereDate('due_on', '<', $today);
        } elseif ($bucket === 'today') {
            $query->whereDate('due_on', $today);
        } elseif ($bucket === 'upcoming') {
            $query->whereDate('due_on', '>', $today);
        }
        if ($q) {
            $query->where(function ($inner) use ($q) {
                $inner->where('title', 'like', '%'.$q.'%')
                    ->orWhereHas('asset', fn ($a) => $a->where('name', 'like', '%'.$q.'%')
                        ->orWhereHas('product', fn ($p) => $p->where('name', 'like', '%'.$q.'%')));
            });
        }

        return $query->orderBy('due_on')->orderBy('id');
    }

    public static function planRow(InventoryAssetPlan $plan): array
    {
        $today = FamilyClock::today();
        $due = optional($plan->due_on)?->toDateString();
        $state = $due < $today ? 'overdue' : ($due === $today ? 'today' : 'upcoming');

        return self::planPayload($plan) + [
            'state' => $state,
            'asset' => $plan->asset ? InventoryAssets::payload($plan->asset) : null,
        ];
    }

    public static function recentMaintenanceQuery()
    {
        $today = FamilyClock::today();

        return InventoryAssetMaintenance::query()->with('asset.product')
            ->whereHas('asset', fn ($a) => $a->whereNull('archived_at')->whereIn('status', InventoryTracking::POSSESSED))
            ->where('serviced_on', '>=', CarbonImmutable::parse($today)->subDays(30)->toDateString())
            ->orderByDesc('serviced_on')
            ->orderByDesc('id');
    }

    public static function repairQuery()
    {
        return InventoryAsset::query()->with(['product', 'location'])->where('status', 'repair')->whereNull('archived_at')->orderBy('id');
    }

    public static function upcomingMaintenance(?string $bucket, ?string $q): array
    {
        return [
            'plans' => self::planQuery($bucket, $q)->get()->map(fn (InventoryAssetPlan $plan) => self::planRow($plan))->all(),
            'recent' => self::recentMaintenanceQuery()->get()
                ->map(fn (InventoryAssetMaintenance $row) => self::maintenancePayload($row) + [
                    'asset' => $row->asset ? InventoryAssets::payload($row->asset) : null,
                ])->all(),
            'repair' => self::repairQuery()->get()->map(fn (InventoryAsset $asset) => InventoryAssets::payload($asset))->all(),
        ];
    }

    public static function summaries(): array
    {
        $possessed = InventoryAsset::query()->whereNull('inventory_assets.archived_at')->whereIn('inventory_assets.status', InventoryTracking::POSSESSED);
        $closed = InventoryAsset::query()->whereIn('status', InventoryTracking::CLOSED)->count();
        $byCategory = [];
        foreach ((clone $possessed)->join('inventory_products', 'inventory_products.id', '=', 'inventory_assets.product_id')
            ->selectRaw("COALESCE(inventory_products.category, 'other') as category, COUNT(*) as total")
            ->groupBy('inventory_products.category')
            ->get() as $row) {
            $byCategory[(string) ($row->category ?: 'other')] = (int) $row->total;
        }
        $byWarehouse = [];
        foreach ((clone $possessed)->leftJoin('inventory_locations', 'inventory_locations.id', '=', 'inventory_assets.location_id')
            ->selectRaw('COALESCE(inventory_locations.warehouse_id, 0) as warehouse_id, COUNT(*) as total')
            ->groupBy('inventory_locations.warehouse_id')
            ->get() as $row) {
            $key = (int) $row->warehouse_id > 0 ? (string) $row->warehouse_id : 'none';
            $byWarehouse[$key] = (int) $row->total;
        }
        $acquisition = [];
        foreach ((clone $possessed)->whereNotNull('inventory_assets.purchase_amount')->whereNotNull('inventory_assets.purchase_currency')
            ->selectRaw('inventory_assets.purchase_currency, SUM(inventory_assets.purchase_amount) as total')
            ->groupBy('inventory_assets.purchase_currency')
            ->get() as $row) {
            $acquisition[(string) $row->purchase_currency] = (int) $row->total;
        }
        $maintenance = [];
        foreach (InventoryAssetMaintenance::query()->whereNotNull('cost_amount')->whereNotNull('cost_currency')
            ->selectRaw('cost_currency, SUM(cost_amount) as total')
            ->groupBy('cost_currency')
            ->get() as $row) {
            $maintenance[(string) $row->cost_currency] = (int) $row->total;
        }

        return [
            'possessed' => (clone $possessed)->count(),
            'closed' => $closed,
            'repair' => (clone $possessed)->where('inventory_assets.status', 'repair')->count(),
            'byCategory' => $byCategory,
            'byWarehouse' => $byWarehouse,
            'acquisition' => $acquisition,
            'unknownPrice' => (clone $possessed)->whereNull('inventory_assets.purchase_amount')->count(),
            'maintenance' => $maintenance,
        ];
    }

    private static function locked(InventoryAsset $asset, callable $fn): mixed
    {
        $result = DB::transaction(function () use ($asset, $fn) {
            $locked = InventoryAsset::query()->where('id', $asset->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $locked->family_id === (int) CurrentFamily::id(), 404);

            return $fn($locked);
        });
        self::broadcast((int) $asset->family_id);

        return $result;
    }

    private static function writeMaintenance(InventoryAsset $asset, array $input, ?int $userId, ?int $planId): InventoryAssetMaintenance
    {
        return InventoryAssetMaintenance::query()->create(self::maintenanceAttributes($input) + [
            'family_id' => $asset->family_id,
            'asset_id' => $asset->id,
            'plan_id' => $planId,
            'created_by' => $userId,
        ]);
    }

    /** @return array<string, mixed> */
    private static function maintenanceAttributes(array $input, ?InventoryAssetMaintenance $current = null): array
    {
        $type = (string) ($input['type'] ?? $current?->type ?? 'other');
        if (! in_array($type, InventoryAssetMaintenance::TYPES, true)) {
            throw ValidationException::withMessages(['type' => Translations::get('inventory.maintenance_type_invalid')]);
        }
        $title = self::optionalText($input['title'] ?? $current?->title, 120);
        if (! $title) {
            throw ValidationException::withMessages(['title' => Translations::get('inventory.maintenance_title_required')]);
        }
        $amount = array_key_exists('cost_amount', $input) ? InventoryMoney::parse($input['cost_amount'], 'cost_amount') : $current?->cost_amount;
        $currency = array_key_exists('cost_currency', $input) ? InventoryMoney::currency($input['cost_currency'] ?? null, 'cost_currency') : $current?->cost_currency;
        [$amount, $currency] = InventoryMoney::requirePair($amount, $currency, 'cost_amount', 'cost_currency');
        $serviced = self::optionalDate($input['serviced_on'] ?? optional($current?->serviced_on)?->toDateString(), 'serviced_on', false);
        if (! $serviced) {
            throw ValidationException::withMessages(['serviced_on' => Translations::get('inventory.maintenance_date_required')]);
        }

        return [
            'serviced_on' => $serviced,
            'type' => $type,
            'title' => $title,
            'description' => array_key_exists('description', $input) ? self::optionalText($input['description'], 4000) : $current?->description,
            'provider' => array_key_exists('provider', $input) ? self::optionalText($input['provider'], 120) : $current?->provider,
            'cost_amount' => $amount,
            'cost_currency' => $currency,
            'next_service_on' => array_key_exists('next_service_on', $input) ? self::optionalDate($input['next_service_on'], 'next_service_on', true) : optional($current?->next_service_on)?->toDateString(),
            'notes' => array_key_exists('notes', $input) ? self::optionalText($input['notes'], 2000) : $current?->notes,
        ];
    }

    private static function writePlan(InventoryAsset $asset, array $input, ?int $userId): InventoryAssetPlan
    {
        $type = (string) ($input['type'] ?? 'other');
        if (! in_array($type, InventoryAssetMaintenance::TYPES, true)) {
            throw ValidationException::withMessages(['type' => Translations::get('inventory.maintenance_type_invalid')]);
        }
        $due = self::optionalDate($input['due_on'] ?? null, 'due_on', true);
        if (! $due) {
            throw ValidationException::withMessages(['due_on' => Translations::get('inventory.maintenance_date_required')]);
        }
        $title = self::optionalText($input['title'] ?? null, 120);
        if (! $title) {
            throw ValidationException::withMessages(['title' => Translations::get('inventory.maintenance_title_required')]);
        }

        return InventoryAssetPlan::query()->create([
            'family_id' => $asset->family_id,
            'asset_id' => $asset->id,
            'due_on' => $due,
            'type' => $type,
            'title' => $title,
            'notes' => self::optionalText($input['notes'] ?? null, 2000),
            'created_by' => $userId,
        ]);
    }

    private static function documents(InventoryAsset $asset): array
    {
        return InventoryAssetDocument::query()->where('asset_id', $asset->id)->orderByDesc('id')->get()
            ->map(fn (InventoryAssetDocument $row) => self::documentPayload($row))->all();
    }

    private static function photos(InventoryAsset $asset): array
    {
        return InventoryAssetPhoto::query()->where('asset_id', $asset->id)->orderByDesc('id')->get()
            ->map(fn (InventoryAssetPhoto $row) => self::photoPayload($row))->all();
    }

    public static function maintenanceQuery(InventoryAsset $asset)
    {
        return InventoryAssetMaintenance::query()->where('asset_id', $asset->id)->orderByDesc('serviced_on')->orderByDesc('id');
    }

    private static function maintenance(InventoryAsset $asset): array
    {
        return self::maintenanceQuery($asset)->get()
            ->map(fn (InventoryAssetMaintenance $row) => self::maintenancePayload($row))->all();
    }

    private static function plans(InventoryAsset $asset): array
    {
        return InventoryAssetPlan::query()->where('asset_id', $asset->id)->orderBy('due_on')->get()
            ->map(fn (InventoryAssetPlan $row) => self::planPayload($row))->all();
    }

    public static function documentPayload(InventoryAssetDocument $document): array
    {
        return [
            'id' => $document->public_id,
            'internalId' => $document->id,
            'category' => $document->category,
            'title' => $document->title,
            'originalName' => $document->original_name,
            'mime' => $document->mime,
            'byteSize' => $document->byte_size,
            'documentOn' => optional($document->document_on)?->toDateString(),
            'notes' => $document->notes,
            'maintenanceId' => $document->maintenance_id,
            'uploadedAt' => optional($document->created_at)?->toIso8601String(),
            'uploadedBy' => $document->uploaded_by,
            'url' => route('inventory.assets.documents.file', [$document->asset?->public_id ?? InventoryAsset::query()->find($document->asset_id)?->public_id, $document->public_id]),
        ];
    }

    public static function photoPayload(InventoryAssetPhoto $photo): array
    {
        $public = InventoryAsset::query()->find($photo->asset_id)?->public_id;

        return [
            'id' => $photo->public_id,
            'title' => $photo->title,
            'mime' => $photo->mime,
            'width' => $photo->width,
            'height' => $photo->height,
            'url' => route('inventory.assets.photos.file', [$public, $photo->public_id]),
        ];
    }

    public static function maintenancePayload(InventoryAssetMaintenance $row): array
    {
        return [
            'id' => $row->public_id,
            'internalId' => $row->id,
            'servicedOn' => optional($row->serviced_on)?->toDateString(),
            'type' => $row->type,
            'title' => $row->title,
            'description' => $row->description,
            'provider' => $row->provider,
            'costAmount' => $row->cost_amount,
            'costAmountMajor' => InventoryMoney::major($row->cost_amount),
            'costCurrency' => $row->cost_currency,
            'nextServiceOn' => optional($row->next_service_on)?->toDateString(),
            'notes' => $row->notes,
            'planId' => $row->plan_id,
            'recordedAt' => optional($row->created_at)?->toIso8601String(),
        ];
    }

    public static function planPayload(InventoryAssetPlan $row): array
    {
        return [
            'id' => $row->public_id,
            'internalId' => $row->id,
            'dueOn' => optional($row->due_on)?->toDateString(),
            'type' => $row->type,
            'title' => $row->title,
            'notes' => $row->notes,
            'completed' => $row->completed_at !== null,
            'completedMaintenanceId' => $row->completed_maintenance_id,
        ];
    }

    private static function event(InventoryAsset $asset, string $kind, ?string $eventOn, ?int $userId, array $payload = []): void
    {
        InventoryAssetEvent::query()->create([
            'family_id' => $asset->family_id,
            'asset_id' => $asset->id,
            'kind' => $kind,
            'event_on' => $eventOn,
            'payload' => $payload ?: null,
            'created_by' => $userId,
            'created_at' => now(),
        ]);
    }

    private static function optionalDate(mixed $value, string $field, bool $allowFuture): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d');
        }
        $raw = substr((string) $value, 0, 10);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            throw ValidationException::withMessages([$field => Translations::get('inventory.date_invalid')]);
        }
        try {
            $date = CarbonImmutable::parse($raw)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages([$field => Translations::get('inventory.date_invalid')]);
        }
        if ($date !== $raw) {
            throw ValidationException::withMessages([$field => Translations::get('inventory.date_invalid')]);
        }
        if (! $allowFuture && $date > FamilyClock::today()) {
            throw ValidationException::withMessages([$field => Translations::get('inventory.date_future')]);
        }

        return $date;
    }

    private static function optionalText(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > $max) {
            throw ValidationException::withMessages(['notes' => Translations::get('inventory.text_too_long')]);
        }

        return $text;
    }

    private static function safeOriginal(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));

        return mb_substr($base, 0, 180);
    }

    private static function broadcast(int $familyId): void
    {
        DB::afterCommit(fn () => Realtime::broadcast(new InventoryChanged($familyId)));
    }
}
