<?php

namespace Modules\Inventory;

use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Shopping\ShoppingItem;

/**
 * Put-away against a purchase occurrence. Every stock change goes through InventoryStock.
 * Bulk put-away is individually atomic per occurrence; partial failures are returned, not hidden.
 */
final class InventoryReceipts
{
    /** @return list<array<string, mixed>> */
    public static function queue(): array
    {
        InventoryPurchases::recover();
        InventoryReceipts::recoverAutomatic();

        return InventoryShoppingOccurrence::query()
            ->with('product')
            ->whereIn('status', ['pending', 'partial'])
            ->orderBy('bought_at')
            ->orderBy('id')
            ->get()
            ->map(fn (InventoryShoppingOccurrence $row) => self::payload($row))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    public static function payload(InventoryShoppingOccurrence $row): array
    {
        $product = $row->product;
        $locationId = $product?->default_location_id;

        return [
            'id' => $row->id,
            'productId' => $product?->public_id,
            'product' => $product?->name,
            'purchasedQuantity' => $row->purchased_quantity,
            'purchasedUnit' => $row->purchased_unit,
            'purchasedStock' => ExactQty::fromDb($row->purchased_stock_quantity),
            'confirmedStock' => $row->limitQuantity(),
            'received' => ExactQty::fromDb($row->received_stock_quantity) ?? '0',
            'remaining' => $row->remainingQuantity(),
            'unresolved' => $row->limitQuantity() === null,
            'boughtAt' => optional($row->bought_at)->toIso8601String(),
            'status' => $row->status,
            'locationId' => $locationId,
            'occurrenceNo' => $row->occurrence_no,
            'trackingMode' => InventoryTracking::mode($product),
            'assetRegistrationRequired' => InventoryTracking::isAsset($product),
            'remainingAssets' => InventoryTracking::isAsset($product) ? self::remainingAssets($row) : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function receive(InventoryShoppingOccurrence $occurrence, array $input, ?int $userId): array
    {
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        if ($key === '') {
            $key = 'putaway:'.$occurrence->id.':'.bin2hex(random_bytes(8));
        }

        return DB::transaction(function () use ($occurrence, $input, $userId, $key) {
            ShoppingItem::query()->where('id', $occurrence->shopping_item_id)->lockForUpdate()->first();
            $locked = InventoryShoppingOccurrence::query()->where('id', $occurrence->id)->lockForUpdate()->firstOrFail();

            $existing = InventoryReceipt::query()
                ->where('occurrence_id', $locked->id)
                ->where('idempotency_key', $key)
                ->first();
            if ($existing) {
                $hash = $existing->payload_hash;
                $incoming = self::payloadHash($input);
                if ($hash && $hash !== $incoming) {
                    throw ValidationException::withMessages(['idempotency_key' => Translations::get('inventory.idempotency_conflict')]);
                }

                $assets = InventoryAssets::schemaReady()
                    ? InventoryMovementAsset::query()->where('movement_id', $existing->movement_id)->orderBy('asset_id')->pluck('asset_id')->all()
                    : [];

                return [
                    'replayed' => true,
                    'receiptId' => $existing->id,
                    'movementId' => $existing->movement_id,
                    'assetIds' => $assets,
                    'occurrence' => self::payload($locked->fresh('product')),
                ];
            }

            if ($locked->status === 'cancelled') {
                throw ValidationException::withMessages(['occurrence' => Translations::get('inventory.occurrence_cancelled')]);
            }
            if ($locked->status === 'complete') {
                throw ValidationException::withMessages(['occurrence' => Translations::get('inventory.occurrence_complete')]);
            }

            if (! empty($input['confirm_stock'])) {
                self::confirmLimit($locked, ExactQty::fromInput($input['confirm_stock']));
                $locked->refresh();
            }

            $limit = $locked->limitQuantity();
            if ($limit === null) {
                throw ValidationException::withMessages(['quantity' => Translations::get('inventory.confirm_purchase_quantity')]);
            }

            $product = InventoryProduct::query()->where('id', $locked->product_id)->firstOrFail();
            if (InventoryTracking::isAsset($product)) {
                return self::receiveAssets($locked, $product, $input, $userId, $key);
            }
            $lines = self::normalizeLines($product, $input);
            $total = '0';
            foreach ($lines as $line) {
                $total = ExactQty::add($total, $line['quantity']);
            }
            $remaining = $locked->remainingQuantity() ?? '0';
            if (ExactQty::compare($total, $remaining) === 1) {
                throw ValidationException::withMessages(['quantity' => Translations::get('inventory.receipt_exceeds_purchase')]);
            }

            $result = InventoryStock::operate($product, 'receipt', [
                'lines' => $lines,
                'quantity' => $total,
                'location_id' => $lines[0]['location_id'],
                'idempotency_key' => 'receipt:'.$locked->id.':'.$key,
                'shopping_item_id' => $locked->shopping_item_id,
                'occurrence_id' => $locked->id,
                'note' => $input['note'] ?? null,
            ], $userId);

            InventoryReceipt::query()->create([
                'family_id' => $locked->family_id,
                'occurrence_id' => $locked->id,
                'movement_id' => $result['movementId'],
                'quantity_stock' => $total,
                'idempotency_key' => $key,
                'payload_hash' => self::payloadHash($input),
            ]);

            $received = ExactQty::add(ExactQty::fromDb($locked->received_stock_quantity) ?? '0', $total);
            $locked->forceFill(['received_stock_quantity' => $received])->save();
            InventoryPurchases::refreshStatus($locked->fresh());

            return [
                'receiptId' => InventoryReceipt::query()->where('movement_id', $result['movementId'])->value('id'),
                'movementId' => $result['movementId'],
                'occurrence' => self::payload($locked->fresh('product')),
            ];
        });
    }

    /**
     * One multi-instance or multi-location asset put-away is atomic: assets, stock, receipt and
     * occurrence progress commit together. A later remaining quantity is a separate receipt.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function receiveAssets(InventoryShoppingOccurrence $locked, InventoryProduct $product, array $input, ?int $userId, string $key): array
    {
        $remaining = $locked->remainingQuantity();
        if ($remaining === null) {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.confirm_purchase_quantity')]);
        }
        if (ExactQty::fractionalCount($remaining) || ExactQty::fractionalCount($locked->limitQuantity() ?? $remaining)) {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.asset_integer_quantity')]);
        }
        $groups = self::assetGroups($product, $input);
        $total = '0';
        foreach ($groups as $group) {
            $total = ExactQty::add($total, (string) count($group['assets']));
        }
        if (ExactQty::compare($total, '0') !== 1) {
            throw ValidationException::withMessages(['assets' => Translations::get('inventory.asset_integer_quantity')]);
        }
        if (ExactQty::compare($total, $remaining) === 1) {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.receipt_exceeds_purchase')]);
        }

        $result = InventoryAssets::register($product, [
            'lines' => $groups,
            'idempotency_key' => 'receipt:'.$locked->id.':'.$key,
            'shopping_item_id' => $locked->shopping_item_id,
            'occurrence_id' => $locked->id,
            'note' => $input['note'] ?? null,
        ], $userId);

        InventoryReceipt::query()->create([
            'family_id' => $locked->family_id,
            'occurrence_id' => $locked->id,
            'movement_id' => $result['movementId'],
            'quantity_stock' => $total,
            'idempotency_key' => $key,
            'payload_hash' => self::payloadHash($input),
        ]);

        $received = ExactQty::add(ExactQty::fromDb($locked->received_stock_quantity) ?? '0', $total);
        $locked->forceFill(['received_stock_quantity' => $received, 'auto_pending' => false])->save();
        InventoryPurchases::refreshStatus($locked->fresh());

        return [
            'receiptId' => InventoryReceipt::query()->where('movement_id', $result['movementId'])->value('id'),
            'movementId' => $result['movementId'],
            'assets' => $result['assets'] ?? [],
            'occurrence' => self::payload($locked->fresh('product')),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array{location_id:int,assets:list<array<string, mixed>>}>
     */
    private static function assetGroups(InventoryProduct $product, array $input): array
    {
        $raw = $input['lines'] ?? null;
        if (is_array($raw) && $raw !== []) {
            $groups = [];
            foreach ($raw as $line) {
                $qty = ExactQty::fromInput($line['quantity'] ?? (string) count($line['assets'] ?? []));
                if ($qty === '' || $qty === null) {
                    $qty = (string) count($line['assets'] ?? []);
                }
                if (ExactQty::fractionalCount((string) $qty)) {
                    throw ValidationException::withMessages(['quantity' => Translations::get('inventory.asset_integer_quantity')]);
                }
                $assets = is_array($line['assets'] ?? null) ? array_values($line['assets']) : [];
                if ($assets === []) {
                    if (! isset($line['count'])) {
                        throw ValidationException::withMessages(['assets' => Translations::get('inventory.asset_receipt_required')]);
                    }
                    $count = (int) $line['count'];
                    if ($count < 1) {
                        continue;
                    }
                    $assets = array_fill(0, $count, []);
                }
                if ((string) count($assets) !== ExactQty::normalize((string) $qty) && ($line['quantity'] ?? '') !== '') {
                    throw ValidationException::withMessages(['assets' => Translations::get('inventory.asset_instances_mismatch')]);
                }
                $groups[] = [
                    'location_id' => (int) ($line['location_id'] ?? $input['location_id'] ?? $product->default_location_id),
                    'assets' => $assets,
                ];
            }

            return $groups;
        }

        $assets = is_array($input['assets'] ?? null) ? array_values($input['assets']) : [];
        if ($assets === [] && empty($input['count'])) {
            throw ValidationException::withMessages(['assets' => Translations::get('inventory.asset_receipt_required')]);
        }
        $count = $assets !== [] ? count($assets) : (int) $input['count'];
        if ($assets === [] && $count > 0) {
            $assets = array_fill(0, $count, [
                'name' => $input['name'] ?? null,
                'asset_tag' => $count === 1 ? ($input['asset_tag'] ?? null) : null,
                'serial_number' => $count === 1 ? ($input['serial_number'] ?? null) : null,
                'condition' => $input['condition'] ?? null,
                'notes' => $input['notes'] ?? null,
            ]);
        }
        if (! empty($input['quantity']) && ExactQty::fractionalCount(ExactQty::fromInput($input['quantity']))) {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.asset_integer_quantity')]);
        }

        return [[
            'location_id' => (int) ($input['location_id'] ?? $product->default_location_id),
            'assets' => $assets,
        ]];
    }

    public static function remainingAssets(InventoryShoppingOccurrence $row): ?int
    {
        $remaining = $row->remainingQuantity();
        if ($remaining === null || ExactQty::fractionalCount($remaining)) {
            return null;
        }

        return (int) ExactQty::normalize($remaining);
    }

    /** @param  array<string, mixed>  $input */
    public static function payloadHash(array $input): string
    {
        $canonical = [
            'confirm_stock' => $input['confirm_stock'] ?? null,
            'quantity' => $input['quantity'] ?? null,
            'location_id' => $input['location_id'] ?? null,
            'count' => $input['count'] ?? null,
            'assets' => $input['assets'] ?? null,
            'lines' => $input['lines'] ?? null,
        ];

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));
    }

    /**
     * Individually atomic receipts. Successful items stay received if a later item fails.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{ok: list<array<string, mixed>>, failed: list<array<string, mixed>>}
     */
    public static function receiveMany(array $items, ?int $userId): array
    {
        $ok = [];
        $failed = [];
        foreach ($items as $row) {
            $occurrence = InventoryShoppingOccurrence::query()->find((int) ($row['occurrence_id'] ?? 0));
            if (! $occurrence) {
                $failed[] = ['occurrence_id' => $row['occurrence_id'] ?? null, 'error' => Translations::get('inventory.occurrence_missing')];

                continue;
            }
            try {
                $ok[] = self::receive($occurrence, $row, $userId);
            } catch (\Throwable $e) {
                $failed[] = ['occurrence_id' => $occurrence->id, 'error' => $e->getMessage()];
            }
        }

        return compact('ok', 'failed');
    }

    public static function tryAutomatic(InventoryShoppingOccurrence $occurrence, ?int $userId): bool
    {
        if (! $occurrence->auto_pending || $occurrence->status !== 'pending') {
            return false;
        }
        $settings = InventorySetting::current((int) $occurrence->family_id);
        if (! $settings->auto_receive) {
            $occurrence->forceFill(['auto_pending' => false])->save();

            return false;
        }
        $product = InventoryProduct::query()->where('id', $occurrence->product_id)->first();
        if (! $product || $product->archived_at || $product->trashed()) {
            return false;
        }
        if (InventoryTracking::isAsset($product)) {
            $occurrence->forceFill(['auto_pending' => false])->save();

            return false;
        }
        $stock = ExactQty::fromDb($occurrence->purchased_stock_quantity);
        if ($stock === null) {
            return false;
        }
        $locationId = self::automaticLocationId($product);
        $location = $locationId ? InventoryLocation::query()->find($locationId) : null;
        if (! $location || $location->archived_at) {
            return false;
        }
        if ($location->warehouse_id) {
            $warehouse = InventoryWarehouse::query()->find($location->warehouse_id);
            if (! $warehouse || $warehouse->archived_at) {
                return false;
            }
        }

        try {
            self::receive($occurrence, [
                'quantity' => $stock,
                'location_id' => $location->id,
                'idempotency_key' => 'auto:'.$occurrence->id,
            ], $userId);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function recoverAutomatic(?int $familyId = null): int
    {
        $done = 0;
        $rows = InventoryShoppingOccurrence::query()
            ->when($familyId, fn ($q) => $q->where('family_id', $familyId))
            ->where('auto_pending', true)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get();
        foreach ($rows as $row) {
            if (self::tryAutomatic($row, null)) {
                $done++;
            }
        }

        return $done;
    }

    public static function afterReverse(int $movementId): void
    {
        $receipt = InventoryReceipt::query()->where('movement_id', $movementId)->first();
        if (! $receipt || $receipt->reversed_at) {
            return;
        }
        $occurrence = InventoryShoppingOccurrence::query()->where('id', $receipt->occurrence_id)->lockForUpdate()->first();
        if (! $occurrence) {
            return;
        }
        $receipt = InventoryReceipt::query()->where('id', $receipt->id)->lockForUpdate()->first();
        if (! $receipt || $receipt->reversed_at) {
            return;
        }
        $receipt->forceFill(['reversed_at' => now()])->save();
        $received = ExactQty::sub(ExactQty::fromDb($occurrence->received_stock_quantity) ?? '0', ExactQty::fromDb($receipt->quantity_stock) ?? '0');
        if (ExactQty::isNegative($received)) {
            $received = '0';
        }
        $item = ShoppingItem::query()->where('id', $occurrence->shopping_item_id)->first();
        $restored = ! $item || ! $item->bought;
        $occurrence->forceFill([
            'received_stock_quantity' => $received,
            'status' => $restored ? 'cancelled' : $occurrence->status,
            'auto_pending' => false,
        ])->save();
        if (! $restored) {
            InventoryPurchases::refreshStatus($occurrence->fresh());
        }
    }

    public static function confirmLimit(InventoryShoppingOccurrence $occurrence, string $quantity): void
    {
        if ($occurrence->confirmed_stock_quantity !== null) {
            if (ExactQty::compare(ExactQty::fromDb($occurrence->confirmed_stock_quantity) ?? '0', $quantity) !== 0) {
                throw ValidationException::withMessages(['confirm_stock' => Translations::get('inventory.receipt_limit_locked')]);
            }

            return;
        }
        if ($occurrence->purchased_stock_quantity !== null) {
            return;
        }
        $occurrence->forceFill(['confirmed_stock_quantity' => $quantity])->save();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array{location_id:int,quantity:string,expires_on:?string,lot_code:?string,batch_id:?int}>
     */
    private static function normalizeLines(InventoryProduct $product, array $input): array
    {
        $raw = $input['lines'] ?? null;
        if (! is_array($raw) || $raw === []) {
            $raw = [[
                'location_id' => $input['location_id'] ?? $product->default_location_id,
                'quantity' => $input['quantity'] ?? '',
                'expires_on' => $input['expires_on'] ?? null,
                'lot_code' => $input['lot_code'] ?? null,
                'batch_id' => $input['batch_id'] ?? null,
            ]];
        }
        $scale = (int) ($product->stockUnit?->scale ?? 6);
        $lines = [];
        foreach ($raw as $row) {
            $qty = ExactQty::parseStock(ExactQty::fromInput($row['quantity'] ?? ''), $scale, false);
            if (ExactQty::isZero($qty)) {
                continue;
            }
            $lines[] = [
                'location_id' => (int) ($row['location_id'] ?? 0),
                'quantity' => $qty,
                'expires_on' => $row['expires_on'] ?? null,
                'lot_code' => $row['lot_code'] ?? null,
                'batch_id' => isset($row['batch_id']) ? (int) $row['batch_id'] : null,
            ];
        }
        if ($lines === []) {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.confirm_purchase_quantity')]);
        }

        return $lines;
    }

    public static function automaticLocationId(InventoryProduct $product): ?int
    {
        if ($product->default_location_id) {
            $location = InventoryLocation::query()->find($product->default_location_id);
            if ($location && ! $location->archived_at && self::warehouseOpen($location)) {
                return (int) $location->id;
            }
        }
        $last = DB::table('inventory_movement_lines')
            ->where('product_id', $product->id)
            ->orderByDesc('id')
            ->value('location_id');
        if ($last) {
            $location = InventoryLocation::query()->find($last);
            if ($location && ! $location->archived_at && self::warehouseOpen($location)) {
                return (int) $location->id;
            }
        }
        $legacyKey = InventoryItem::query()->where('product_id', $product->id)->value('location')
            ?: InventoryItem::query()->where('id', $product->legacy_item_id)->value('location');
        if ($legacyKey) {
            $location = InventoryLocation::query()->where('key', $legacyKey)->whereNull('archived_at')->first();
            if ($location && self::warehouseOpen($location)) {
                return (int) $location->id;
            }
        }

        return null;
    }

    private static function warehouseOpen(InventoryLocation $location): bool
    {
        if (! $location->warehouse_id) {
            return true;
        }
        $warehouse = InventoryWarehouse::query()->find($location->warehouse_id);

        return $warehouse !== null && $warehouse->archived_at === null;
    }
}
