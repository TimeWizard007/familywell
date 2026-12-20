<?php

namespace Modules\Inventory;

use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Keeps catalog metadata consistent with the live legacy inventory routes.
 * After P2 cutover, InventoryStock owns quantity. Product rows hold names, units,
 * packages, barcodes, and thresholds. Cutover reads the current legacy item state.
 */
final class InventoryCatalog
{
    public static bool $syncing = false;

    public static function syncFromItem(InventoryItem $item): void
    {
        if (self::$syncing) {
            return;
        }
        self::$syncing = true;
        try {
            $row = DB::table('inventory_items')->where('id', $item->id)->first();
            if ($row) {
                CatalogBackfill::productFromLegacyRow($row);
            }
        } finally {
            self::$syncing = false;
        }
    }

    public static function syncTrash(InventoryItem $item, bool $trashed): void
    {
        if (self::$syncing) {
            return;
        }
        $product = InventoryProduct::withTrashed()->where('legacy_item_id', $item->id)->first();
        if (! $product) {
            self::syncFromItem($item);

            return;
        }
        if ($trashed) {
            $product->delete();
        } elseif ($product->trashed()) {
            $product->restore();
        }
    }

    public static function applyProductToLegacy(InventoryProduct $product): void
    {
        if (self::$syncing || ! $product->legacy_item_id) {
            return;
        }
        $item = InventoryItem::withTrashed()->find($product->legacy_item_id);
        if (! $item) {
            return;
        }
        self::$syncing = true;
        try {
            $locationKey = $product->default_location_id
                ? InventoryLocation::query()->where('id', $product->default_location_id)->value('key')
                : null;
            $unitKey = InventoryUnit::query()->where('id', $product->stock_unit_id)->value('key') ?? $item->unit;
            if ($product->units_locked_at && $unitKey !== $item->unit) {
                throw ValidationException::withMessages(['stock_unit' => Translations::get('inventory.units_locked')]);
            }
            $item->forceFill([
                'name' => $product->name,
                'category' => $product->category,
                'location' => $locationKey,
                'notes' => $product->notes,
                'shop' => $product->shop,
                'auto_replenish' => $product->auto_replenish,
                'min_quantity' => $product->min_quantity,
                'target_quantity' => $product->target_quantity,
                'unit' => in_array($unitKey, InventoryItem::UNITS, true) ? $unitKey : $item->unit,
            ])->save();
        } finally {
            self::$syncing = false;
        }
    }

    public static function quantityDisplay(?InventoryItem $item): ?string
    {
        if (! $item) {
            return null;
        }

        return $item->authoritativeQuantity();
    }
}
