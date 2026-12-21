<?php

namespace Modules\Inventory;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Copies catalog metadata from legacy inventory rows, including trash. Does not write quantity
 * onto a second stock table and does not create balances. Existing quantity values stay on
 * inventory_items, including unknown, zero, and fractional count quantities.
 */
final class CatalogBackfill
{
    public static function run(): void
    {
        if (! Schema::hasTable('inventory_products')) {
            return;
        }

        self::backfillLocations();

        $familyIds = DB::table('inventory_items')->distinct()->pluck('family_id')
            ->merge(DB::table('families')->pluck('id'))
            ->unique()
            ->all();

        foreach ($familyIds as $familyId) {
            InventoryUnit::ensureDefaults((int) $familyId);
        }

        $items = DB::table('inventory_items')->orderBy('id')->get();
        foreach ($items as $item) {
            self::productFromLegacyRow($item);
        }
    }

    public static function backfillLocations(): void
    {
        if (! Schema::hasColumn('inventory_locations', 'public_id')) {
            return;
        }
        $rows = DB::table('inventory_locations')->orderBy('id')->get();
        foreach ($rows as $row) {
            $updates = [];
            if (empty($row->public_id)) {
                $updates['public_id'] = InventoryPublicId::make();
            }
            if (empty($row->depth)) {
                $updates['depth'] = 1;
            }
            if ($updates) {
                DB::table('inventory_locations')->where('id', $row->id)->update($updates);
            }
        }
    }

    public static function productFromLegacyRow(object $item): void
    {
        $familyId = (int) $item->family_id;
        InventoryUnit::ensureDefaults($familyId);
        InventoryLocation::ensureDefaults($familyId);
        self::backfillLocations();

        $existing = DB::table('inventory_products')->where('legacy_item_id', $item->id)->first();
        $unitKey = in_array($item->unit, InventoryItem::UNITS, true) ? $item->unit : 'pieces';
        $unit = DB::table('inventory_units')->where('family_id', $familyId)->where('key', $unitKey)->first();
        $locationId = null;
        if (! empty($item->location)) {
            $locationId = DB::table('inventory_locations')->where('family_id', $familyId)->where('key', $item->location)->value('id');
        }

        $quantity = $item->quantity;
        $fractionalCount = $quantity !== null
            && in_array($unitKey, InventoryUnit::COUNT_KEYS, true)
            && ExactQty::fractionalCount((string) $quantity);

        $payload = [
            'family_id' => $familyId,
            'legacy_item_id' => $item->id,
            'name' => $item->name,
            'name_key' => InventoryProduct::nameKey((string) $item->name),
            'notes' => $item->notes,
            'category' => $item->category,
            'stock_unit_id' => $unit->id,
            'default_purchase_unit_id' => $unit->id,
            'purchase_to_stock' => '1',
            'default_location_id' => $locationId,
            'min_quantity' => self::decimalOrZero($item->min_quantity),
            'target_quantity' => $item->target_quantity === null ? null : self::decimalOrZero($item->target_quantity),
            'auto_replenish' => (bool) $item->auto_replenish,
            'shop' => $item->shop ?? null,
            'legacy_fractional_count' => $fractionalCount,
            'deleted_at' => $item->deleted_at,
            'updated_at' => now(),
        ];

        if ($existing) {
            // After P2 cutover, stock_state is owned by the ledger, not the legacy quantity column.
            if (! Schema::hasTable('inventory_balances')) {
                $payload['stock_state'] = $quantity === null ? 'uncounted' : 'counted';
            }
            DB::table('inventory_products')->where('id', $existing->id)->update($payload);
            $productId = $existing->id;
        } else {
            $payload['stock_state'] = $quantity === null ? 'uncounted' : 'counted';
            $payload['public_id'] = InventoryPublicId::make();
            $payload['created_at'] = $item->created_at ?? now();
            if (Schema::hasColumn('inventory_products', 'tracking_mode')) {
                $payload['tracking_mode'] = 'consumable';
            }
            $productId = DB::table('inventory_products')->insertGetId($payload);
        }

        if (Schema::hasColumn('inventory_items', 'product_id')) {
            DB::table('inventory_items')->where('id', $item->id)->update(['product_id' => $productId]);
        }
    }

    private static function decimalOrZero(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0';
        }

        return ExactQty::normalize((string) $value);
    }
}
