<?php

namespace Modules\Inventory;

use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class InventoryTracking
{
    public const MODES = ['consumable', 'durable', 'asset'];

    public const POSSESSED = ['active', 'storage', 'repair', 'retired'];

    public const CLOSED = ['sold', 'disposed', 'lost'];

    public const CONDITIONS = ['new', 'good', 'fair', 'poor', 'broken'];

    public static function mode(?InventoryProduct $product): string
    {
        $mode = (string) ($product?->tracking_mode ?: 'consumable');

        return in_array($mode, self::MODES, true) ? $mode : 'consumable';
    }

    public static function isAsset(?InventoryProduct $product): bool
    {
        return self::mode($product) === 'asset';
    }

    public static function isDurable(?InventoryProduct $product): bool
    {
        return self::mode($product) === 'durable';
    }

    public static function isConsumable(?InventoryProduct $product): bool
    {
        return self::mode($product) === 'consumable';
    }

    public static function assertValidMode(mixed $mode): string
    {
        $value = is_string($mode) ? $mode : '';
        if (! in_array($value, self::MODES, true)) {
            throw ValidationException::withMessages(['tracking_mode' => Translations::get('inventory.tracking_mode_invalid')]);
        }

        return $value;
    }

    public static function assertCanConvert(InventoryProduct $product, string $next): void
    {
        $current = self::mode($product);
        $next = self::assertValidMode($next);
        if ($current === $next) {
            return;
        }
        $involvesAsset = $current === 'asset' || $next === 'asset';
        if (! $involvesAsset) {
            return;
        }
        $hasStock = Schema::hasTable('inventory_balances')
            && DB::table('inventory_balances')->where('product_id', $product->id)->where('quantity', '>', 0)->exists();
        $hasMovements = Schema::hasTable('inventory_movements')
            && DB::table('inventory_movements')->where('product_id', $product->id)->exists();
        $hasAssets = Schema::hasTable('inventory_assets')
            && DB::table('inventory_assets')->where('product_id', $product->id)->exists();
        if ($hasStock || $hasMovements || $hasAssets || $product->stock_state === 'counted') {
            throw ValidationException::withMessages(['tracking_mode' => Translations::get('inventory.tracking_mode_locked')]);
        }
        if ($next === 'asset') {
            $unit = $product->stockUnit?->key ?? InventoryUnit::query()->where('id', $product->stock_unit_id)->value('key');
            if ($unit !== 'pieces') {
                throw ValidationException::withMessages(['stock_unit' => Translations::get('inventory.asset_unit_pieces')]);
            }
        }
    }

    public static function possessed(string $status): bool
    {
        return in_array($status, self::POSSESSED, true);
    }
}
