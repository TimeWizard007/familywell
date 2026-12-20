<?php

namespace Modules\Inventory;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Shopping\ShoppingItem;

/**
 * Durable purchase occurrences. Identity is (shopping_item_id, occurrence_no), not bought_at.
 * The occurrence is written in the same transaction as the shopping bought transition.
 */
final class InventoryPurchases
{
    public static function syncFromItem(ShoppingItem $item): void
    {
        if (! Schema::hasTable('inventory_shopping_occurrences')) {
            return;
        }
        if (! self::familyHasInventory((int) $item->family_id)) {
            return;
        }

        if ($item->bought) {
            self::recordPurchase($item);
        } else {
            self::cancelOutstanding($item);
        }
    }

    public static function recordPurchase(ShoppingItem $item): ?InventoryShoppingOccurrence
    {
        $product = InventoryPurchaseConversion::productFor($item);
        if (! $product) {
            return null;
        }

        return DB::transaction(function () use ($item, $product) {
            ShoppingItem::query()->where('id', $item->id)->lockForUpdate()->first();
            $latest = InventoryShoppingOccurrence::query()
                ->where('shopping_item_id', $item->id)
                ->orderByDesc('occurrence_no')
                ->lockForUpdate()
                ->first();

            if ($latest && in_array($latest->status, ['pending', 'partial'], true) && $item->bought) {
                return $latest;
            }

            $snapshot = InventoryPurchaseConversion::snapshot($item, $product);
            $auto = (bool) InventorySetting::current((int) $item->family_id)->auto_receive;

            return InventoryShoppingOccurrence::query()->create([
                'family_id' => $item->family_id,
                'shopping_item_id' => $item->id,
                'product_id' => $product->id,
                'occurrence_no' => $latest ? ((int) $latest->occurrence_no + 1) : 1,
                'bought_at' => $item->bought_at ?? now(),
                'purchased_quantity' => $snapshot['purchased_quantity'],
                'purchased_unit' => $snapshot['purchased_unit'],
                'package_id' => $snapshot['package_id'],
                'conversion_quantity' => $snapshot['conversion_quantity'],
                'purchased_stock_quantity' => $snapshot['purchased_stock_quantity'],
                'received_stock_quantity' => '0',
                'status' => 'pending',
                'auto_pending' => $auto,
            ]);
        });
    }

    public static function cancelOutstanding(ShoppingItem $item): void
    {
        DB::transaction(function () use ($item) {
            ShoppingItem::query()->where('id', $item->id)->lockForUpdate()->first();
            $open = InventoryShoppingOccurrence::query()
                ->where('shopping_item_id', $item->id)
                ->whereIn('status', ['pending', 'partial'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            foreach ($open as $occurrence) {
                $received = ExactQty::fromDb($occurrence->received_stock_quantity) ?? '0';
                unset($received);
                $occurrence->forceFill([
                    'status' => 'cancelled',
                    'auto_pending' => false,
                ])->save();
            }
        });
    }

    public static function recover(?int $familyId = null): int
    {
        if (! Schema::hasTable('inventory_shopping_occurrences')) {
            return 0;
        }

        $fixed = 0;
        $bought = ShoppingItem::query()
            ->when($familyId, fn ($q) => $q->where('family_id', $familyId))
            ->where('bought', true)
            ->orderBy('id')
            ->get();
        foreach ($bought as $item) {
            $product = InventoryPurchaseConversion::productFor($item);
            if (! $product) {
                continue;
            }
            $latest = InventoryShoppingOccurrence::query()
                ->where('shopping_item_id', $item->id)
                ->orderByDesc('occurrence_no')
                ->first();
            // Historical bought rows have no occurrence and must not be converted into receipts.
            // A cancelled latest occurrence plus a current purchase means restore-then-repurchase
            // committed, so recreate the missing occurrence after a crash.
            if ($latest && $latest->status === 'cancelled') {
                self::recordPurchase($item);
                $fixed++;
            }
        }

        $restored = ShoppingItem::query()
            ->when($familyId, fn ($q) => $q->where('family_id', $familyId))
            ->where('bought', false)
            ->whereIn('id', InventoryShoppingOccurrence::query()->whereIn('status', ['pending', 'partial'])->pluck('shopping_item_id'))
            ->get();
        foreach ($restored as $item) {
            self::cancelOutstanding($item);
            $fixed++;
        }

        return $fixed;
    }

    public static function familyHasInventory(int $familyId): bool
    {
        return DB::table('family_modules')
            ->where(['family_id' => $familyId, 'module_id' => 'inventory', 'enabled' => true])
            ->exists();
    }

    public static function refreshStatus(InventoryShoppingOccurrence $occurrence): void
    {
        $received = ExactQty::fromDb($occurrence->received_stock_quantity) ?? '0';
        if ($occurrence->status === 'cancelled') {
            $occurrence->forceFill(['auto_pending' => false])->save();

            return;
        }
        $limit = $occurrence->limitQuantity();
        if ($limit === null) {
            $occurrence->forceFill([
                'status' => ExactQty::isZero($received) ? 'pending' : 'partial',
                'auto_pending' => false,
            ])->save();

            return;
        }
        $status = ExactQty::isZero($received)
            ? 'pending'
            : (ExactQty::compare($received, $limit) >= 0 ? 'complete' : 'partial');
        $occurrence->forceFill([
            'status' => $status,
            'auto_pending' => $status === 'pending' ? $occurrence->auto_pending : false,
        ])->save();
    }
}
