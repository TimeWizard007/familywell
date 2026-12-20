<?php

namespace Modules\Inventory;

use App\Support\Tenancy\FamilyClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Writes compatibility columns from the authoritative ledger. Never the other way around after cutover.
 * Legacy decimal(12,2) is filled only when the exact total fits without rounding. Otherwise quantity
 * stays null and quantity_exact holds the authoritative string. Readers must use quantity_exact / InventoryStock.
 */
final class InventoryProjection
{
    public static bool $writing = false;

    public static function ready(): bool
    {
        return Schema::hasTable('inventory_balances');
    }

    public static function write(InventoryProduct $product): void
    {
        if (! $product->legacy_item_id || ! self::ready()) {
            return;
        }

        $onHand = InventoryStock::onHand($product);
        $usable = InventoryStock::usable($product);
        $expires = InventoryStock::earliestExpiry($product);
        $locationKey = InventoryStock::projectionLocationKey($product);

        $legacy = null;
        if ($onHand !== null && ExactQty::fitsLegacyProjection($onHand)) {
            $legacy = $onHand;
        }

        self::$writing = true;
        InventoryCatalog::$syncing = true;
        try {
            DB::table('inventory_items')->where('id', $product->legacy_item_id)->update([
                'quantity' => $legacy,
                'quantity_exact' => $onHand,
                'expires_at' => $expires,
                'location' => $locationKey ?? DB::table('inventory_items')->where('id', $product->legacy_item_id)->value('location'),
                'updated_at' => now(),
            ]);
            DB::table('inventory_products')->where('id', $product->id)->update([
                'stock_state' => $onHand === null ? 'uncounted' : 'counted',
                'updated_at' => now(),
            ]);
        } finally {
            InventoryCatalog::$syncing = false;
            self::$writing = false;
        }

        unset($usable);
    }

    public static function today(int $familyId): string
    {
        return FamilyClock::today($familyId);
    }
}
