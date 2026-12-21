<?php

namespace Modules\Inventory;

use App\Support\Tenancy\FamilyClock;
use Illuminate\Support\Facades\DB;

/**
 * Batch-aware inventory notification conditions. One condition per product.
 */
final class InventoryConditions
{
    public const STALE_AFTER_DAYS = 45;

    public const EXPIRING_WITHIN_DAYS = 7;

    /** Movement types that reset the stale clock. Metadata edits are not stock activity. */
    public const STALE_RESET_TYPES = ['opening', 'receipt', 'consume', 'waste', 'transfer', 'correct', 'reconcile', 'reverse'];

    /**
     * @return array{condition:?string,usable:?string,expired:string,expiringBatches:int,expiredBatches:int,unit:?string}
     */
    public static function forProduct(InventoryProduct $product): array
    {
        $product->loadMissing('stockUnit');
        $empty = [
            'condition' => null,
            'usable' => null,
            'expired' => '0',
            'expiringBatches' => 0,
            'expiredBatches' => 0,
            'unit' => $product->stockUnit?->key,
        ];
        if ($product->trashed() || $product->archived_at !== null) {
            return $empty;
        }

        $today = FamilyClock::today((int) $product->family_id);
        $horizon = FamilyClock::date((int) $product->family_id)->addDays(self::EXPIRING_WITHIN_DAYS)->toDateString();
        $usable = InventoryStock::usable($product);
        $expiredQty = InventoryStock::expiredQuantity($product);
        $expiredBatches = 0;
        $expiringBatches = 0;
        $rows = DB::table('inventory_balances as b')
            ->join('inventory_batches as t', 't.id', '=', 'b.batch_id')
            ->where('b.product_id', $product->id)
            ->where('b.quantity', '>', 0)
            ->get(['b.quantity', 't.kind', 't.expires_on', 't.id']);
        $seenExpired = [];
        $seenExpiring = [];
        foreach ($rows as $row) {
            if ($row->kind !== 'dated' || ! $row->expires_on) {
                continue;
            }
            $expires = substr((string) $row->expires_on, 0, 10);
            if ($expires < $today) {
                $seenExpired[$row->id] = true;
            } elseif ($expires <= $horizon) {
                $seenExpiring[$row->id] = true;
            }
        }
        $expiredBatches = count($seenExpired);
        $expiringBatches = count($seenExpiring);

        $condition = null;
        if (ExactQty::compare($expiredQty, '0') === 1) {
            $condition = 'expired';
        } elseif ($product->stock_state === 'counted' && $usable !== null && ExactQty::compare($usable, '0') <= 0) {
            $condition = 'empty';
        } elseif ($expiringBatches > 0) {
            $condition = 'expiring';
        } else {
            $min = ExactQty::fromDb($product->min_quantity) ?? '0';
            if ($product->stock_state === 'counted' && $usable !== null && ExactQty::compare($min, '0') === 1 && ExactQty::compare($usable, $min) <= 0) {
                $condition = 'low';
            } elseif (self::isStale($product)) {
                $condition = 'stale';
            }
        }

        return [
            'condition' => $condition,
            'usable' => $usable,
            'expired' => $expiredQty,
            'expiringBatches' => $expiringBatches,
            'expiredBatches' => $expiredBatches,
            'unit' => $product->stockUnit?->key,
        ];
    }

    /**
     * Highest-priority condition whose family toggle is on. A disabled stronger
     * condition does not hide a weaker enabled one.
     */
    public static function notifyCondition(InventoryProduct $product, InventorySetting $settings): ?string
    {
        foreach (self::rankedConditions($product) as $condition) {
            if ($settings->notifies($condition)) {
                return $condition;
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function rankedConditions(InventoryProduct $product): array
    {
        $facts = self::forProduct($product);
        if ($product->trashed() || $product->archived_at !== null) {
            return [];
        }
        $ranked = [];
        if (ExactQty::compare($facts['expired'], '0') === 1) {
            $ranked[] = 'expired';
        }
        $usable = $facts['usable'];
        if ($product->stock_state === 'counted' && $usable !== null && ExactQty::compare($usable, '0') <= 0) {
            $ranked[] = 'empty';
        }
        if ($facts['expiringBatches'] > 0) {
            $ranked[] = 'expiring';
        }
        $min = ExactQty::fromDb($product->min_quantity) ?? '0';
        if ($product->stock_state === 'counted' && $usable !== null && ExactQty::compare($usable, '0') === 1 && ExactQty::compare($min, '0') === 1 && ExactQty::compare($usable, $min) <= 0) {
            $ranked[] = 'low';
        }
        if (self::isStale($product)) {
            $ranked[] = 'stale';
        }

        return $ranked;
    }

    public static function isStale(InventoryProduct $product): bool
    {
        if ($product->stock_state !== 'counted' || ! InventoryTracking::isConsumable($product)) {
            return false;
        }
        $last = DB::table('inventory_movements')
            ->where('product_id', $product->id)
            ->whereIn('type', self::STALE_RESET_TYPES)
            ->max('created_at');
        $anchor = $last ?: optional($product->created_at)?->toDateTimeString();
        if (! $anchor) {
            return false;
        }

        return strtotime((string) $anchor) < now()->subDays(self::STALE_AFTER_DAYS)->getTimestamp();
    }
}
