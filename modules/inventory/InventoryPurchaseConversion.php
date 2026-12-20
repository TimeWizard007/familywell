<?php

namespace Modules\Inventory;

use Illuminate\Support\Facades\DB;
use Modules\Shopping\Quantity;
use Modules\Shopping\ShoppingItem;

/**
 * Freezes purchase quantity and conversion at buy time. Missing or ambiguous values stay unresolved.
 */
final class InventoryPurchaseConversion
{
    /**
     * @return array{
     *   purchased_quantity: ?string,
     *   purchased_unit: ?string,
     *   package_id: ?int,
     *   conversion_quantity: ?string,
     *   purchased_stock_quantity: ?string
     * }
     */
    public static function snapshot(ShoppingItem $item, ?InventoryProduct $product): array
    {
        $empty = [
            'purchased_quantity' => null,
            'purchased_unit' => null,
            'package_id' => null,
            'conversion_quantity' => null,
            'purchased_stock_quantity' => null,
        ];
        if (! $product) {
            return $empty;
        }

        $amount = null;
        $unit = null;
        if ($item->quantity_mode === Quantity::STRUCTURED && $item->quantity_amount !== null && $item->quantity_amount !== '') {
            try {
                $amount = ExactQty::fromInput($item->quantity_amount);
            } catch (\InvalidArgumentException) {
                return $empty;
            }
            $unit = $item->quantity_unit ? (string) $item->quantity_unit : null;
        }

        if ($amount === null) {
            return $empty;
        }

        $resolved = self::resolve($product, $amount, $unit);

        return [
            'purchased_quantity' => $amount,
            'purchased_unit' => $unit,
            ...$resolved,
        ];
    }

    /**
     * @return array{package_id: ?int, conversion_quantity: ?string, purchased_stock_quantity: ?string}
     */
    public static function resolve(InventoryProduct $product, string $amount, ?string $unit): array
    {
        $unresolved = ['package_id' => null, 'conversion_quantity' => null, 'purchased_stock_quantity' => null];
        $product->loadMissing(['stockUnit', 'purchaseUnit', 'defaultPackage.purchaseUnit', 'packages.purchaseUnit']);
        $stockKey = $product->stockUnit?->key;

        if ($unit === null || $unit === '' || ($stockKey && self::sameUnit($unit, $stockKey))) {
            if ($unit === null || $unit === '') {
                return $unresolved;
            }

            return [
                'package_id' => null,
                'conversion_quantity' => '1',
                'purchased_stock_quantity' => $amount,
            ];
        }

        $packages = $product->packages->filter(function (InventoryProductPackage $package) use ($unit) {
            $key = $package->purchaseUnit?->key ?? $package->name;

            return self::sameUnit((string) $key, $unit) || strcasecmp((string) $package->name, $unit) === 0;
        })->values();

        if ($packages->count() === 1) {
            $package = $packages->first();
            $factor = ExactQty::fromDb($package->stock_quantity);
            if ($factor === null) {
                return $unresolved;
            }
            try {
                $stock = ExactQty::mulExact($amount, $factor, (int) ($product->stockUnit?->scale ?? 6));
            } catch (\InvalidArgumentException) {
                return $unresolved;
            }

            return [
                'package_id' => (int) $package->id,
                'conversion_quantity' => $factor,
                'purchased_stock_quantity' => $stock,
            ];
        }
        if ($packages->count() > 1) {
            return $unresolved;
        }

        $purchaseKey = $product->purchaseUnit?->key;
        $factor = ExactQty::fromDb($product->purchase_to_stock);
        if ($purchaseKey && $factor && self::sameUnit($unit, $purchaseKey)) {
            try {
                $stock = ExactQty::mulExact($amount, $factor, (int) ($product->stockUnit?->scale ?? 6));
            } catch (\InvalidArgumentException) {
                return $unresolved;
            }

            return [
                'package_id' => $product->default_package_id ? (int) $product->default_package_id : null,
                'conversion_quantity' => $factor,
                'purchased_stock_quantity' => $stock,
            ];
        }

        $from = InventoryUnit::query()->where('key', self::canonicalUnit($unit))->first()
            ?? InventoryUnit::query()->where('key', $unit)->first();
        $to = $product->stockUnit;
        if ($from && $to && $from->dimension === $to->dimension && $from->dimension !== 'count' && $from->canonical_factor && $to->canonical_factor) {
            try {
                $canonical = ExactQty::mulExact($amount, ExactQty::fromDb($from->canonical_factor) ?? '1', 6);
                $stock = ExactQty::divExact($canonical, ExactQty::fromDb($to->canonical_factor) ?? '1', (int) $to->scale);
            } catch (\InvalidArgumentException) {
                return $unresolved;
            }

            return [
                'package_id' => null,
                'conversion_quantity' => ExactQty::divExact(ExactQty::fromDb($from->canonical_factor) ?? '1', ExactQty::fromDb($to->canonical_factor) ?? '1', 6),
                'purchased_stock_quantity' => $stock,
            ];
        }

        return $unresolved;
    }

    public static function productFor(ShoppingItem $item): ?InventoryProduct
    {
        if ($item->inventory_product_id) {
            return InventoryProduct::query()->where('id', $item->inventory_product_id)->first();
        }
        $legacyId = DB::table('inventory_items')->where('shopping_item_id', $item->id)->value('product_id');

        return $legacyId ? InventoryProduct::query()->where('id', $legacyId)->first() : null;
    }

    public static function shoppingUnit(?string $inventoryKey): ?string
    {
        return match ($inventoryKey) {
            'pieces' => 'pcs',
            'packs' => 'pkg',
            'bottles' => 'bottle',
            'L' => 'l',
            default => $inventoryKey,
        };
    }

    private static function sameUnit(string $left, string $right): bool
    {
        return strcasecmp(self::canonicalUnit($left), self::canonicalUnit($right)) === 0;
    }

    private static function canonicalUnit(string $unit): string
    {
        return match (strtolower($unit)) {
            'pcs', 'piece', 'pieces' => 'pieces',
            'pkg', 'pack', 'packs' => 'packs',
            'bottle', 'bottles' => 'bottles',
            'l' => 'L',
            default => $unit,
        };
    }
}
