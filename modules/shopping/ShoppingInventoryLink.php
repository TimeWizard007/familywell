<?php

namespace Modules\Shopping;

use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\InventoryProduct;

// Optional shopping → catalog pointer. Free-text items stay valid. Cross-family and teen
// linkage is rejected. The P3 receipt workflow is not started here.
final class ShoppingInventoryLink
{
    public static function catalogFor(?User $user): array
    {
        if (! self::available()) {
            return [];
        }

        return InventoryProduct::query()
            ->whereNull('archived_at')
            ->orderBy('name')
            ->get(['id', 'public_id', 'name', 'brand'])
            ->map(fn (InventoryProduct $p) => [
                'id' => $p->id,
                'publicId' => $p->public_id,
                'name' => $p->name,
                'brand' => $p->brand,
            ])
            ->values()
            ->all();
    }

    public static function resolve(mixed $id, ?User $user): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (! self::available()) {
            throw ValidationException::withMessages(['inventory_product_id' => Translations::get('shopping.inventory_link_forbidden')]);
        }
        $product = InventoryProduct::query()->where('id', (int) $id)->whereNull('archived_at')->first();
        if (! $product || (int) $product->family_id !== (int) CurrentFamily::id()) {
            throw ValidationException::withMessages(['inventory_product_id' => Translations::get('shopping.inventory_link_invalid')]);
        }

        return $product->id;
    }

    public static function available(): bool
    {
        $familyId = (int) CurrentFamily::id();
        if (! $familyId || ! Schema::hasTable('inventory_products')) {
            return false;
        }

        return app(ModuleRegistry::class)->isEnabled('inventory', $familyId);
    }
}
