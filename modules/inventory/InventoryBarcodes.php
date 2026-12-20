<?php

namespace Modules\Inventory;

use App\Support\Translations;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

final class InventoryBarcodes
{
    public static function register(InventoryProduct $product, string $raw, ?string $format, ?int $packageId = null): InventoryProductBarcode
    {
        try {
            $normalized = Barcode::normalize($raw, $format);
        } catch (\InvalidArgumentException $e) {
            $key = str_contains($e->getMessage(), 'explicit') ? 'inventory.barcode_format_required' : 'inventory.barcode_invalid';
            throw ValidationException::withMessages(['barcode' => Translations::get($key)]);
        }

        if ($packageId !== null) {
            $package = InventoryProductPackage::query()->where('id', $packageId)->where('product_id', $product->id)->first();
            if (! $package) {
                throw ValidationException::withMessages(['package_id' => Translations::get('inventory.package_mismatch')]);
            }
        }

        $owned = InventoryProductBarcode::query()->where('gtin14', $normalized['gtin14'])->first();
        if ($owned) {
            throw ValidationException::withMessages(['barcode' => Translations::get('inventory.barcode_duplicate')]);
        }

        try {
            return InventoryProductBarcode::create([
                'product_id' => $product->id,
                'package_id' => $packageId,
                'code_raw' => $normalized['code_raw'],
                'format' => $normalized['format'],
                'gtin14' => $normalized['gtin14'],
            ]);
        } catch (QueryException $e) {
            throw ValidationException::withMessages(['barcode' => Translations::get('inventory.barcode_duplicate')]);
        }
    }

    public static function resolve(string $raw, ?string $format): ?InventoryProductBarcode
    {
        $normalized = Barcode::normalize($raw, $format);

        return InventoryProductBarcode::query()->where('gtin14', $normalized['gtin14'])->first();
    }
}
