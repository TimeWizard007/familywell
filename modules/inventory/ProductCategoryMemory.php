<?php

namespace Modules\Inventory;

use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Shopping\ShoppingDepartment;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;
use Modules\Shopping\StoreTemplates;

/**
 * Family-scoped product-name and category memory.
 *
 * Catalog products remain the Inventory source of truth. This store exists because Shopping can
 * confirm a name and category without creating a catalog product, and because a one-off category
 * override must not silently rewrite the remembered assignment or the live catalog category.
 *
 * Dictionary management lists, updates and forgets rows through this service.
 * Updates change future suggestions only; catalog products and history stay as they are.
 */
class ProductCategoryMemory
{
    public const SUGGEST_LIMIT = 8;

    public static function nameKey(string $name): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);

        return mb_strtolower($collapsed);
    }

    public static function schemaReady(): bool
    {
        return Schema::hasTable('inventory_product_memories');
    }

    public static function inventoryVisible(?User $user): bool
    {
        $familyId = (int) CurrentFamily::id();
        if (! $familyId || ! $user || ! Schema::hasTable('inventory_products')) {
            return false;
        }

        return app(ModuleRegistry::class)->isEnabled('inventory', $familyId);
    }

    /**
     * @return list<array{name:string,category:?string,categoryLabel:?string,inventoryProductId:?int,remembered:bool}>
     */
    public static function suggest(string $query, ?User $user, bool $includeCatalog): array
    {
        $familyId = (int) CurrentFamily::id();
        $needle = self::nameKey($query);
        if (! $familyId || $needle === '') {
            return [];
        }

        $includeCatalog = $includeCatalog && self::inventoryVisible($user);
        $rows = [];
        $shoppingNames = self::visibleShoppingNames($user);
        $shoppingKeys = [];
        foreach ($shoppingNames as $shoppingName) {
            $shoppingKeys[self::nameKey($shoppingName)] = true;
        }

        if (self::schemaReady()) {
            foreach (InventoryProductMemory::query()->orderBy('display_name')->limit(40)->get() as $memory) {
                if (! str_contains($memory->name_key, $needle)) {
                    continue;
                }
                if (! $includeCatalog && ! isset($shoppingKeys[$memory->name_key])) {
                    continue;
                }
                $rows[$memory->name_key] = self::payload(
                    $memory->display_name,
                    $memory->category,
                    $includeCatalog ? $memory->inventory_product_id : null,
                    true,
                );
            }
        }

        if ($includeCatalog) {
            $products = InventoryProduct::query()
                ->whereNull('archived_at')
                ->orderBy('name')
                ->limit(80)
                ->get(['id', 'name', 'name_key', 'category']);
            foreach ($products as $product) {
                $key = self::nameKey((string) $product->name);
                if (! str_contains($key, $needle) && ! str_contains((string) $product->name_key, InventoryProduct::nameKey($query))) {
                    continue;
                }
                $existing = $rows[$key] ?? null;
                $category = $existing['category'] ?? self::usableCategory($product->category);
                $rows[$key] = self::payload(
                    $existing['name'] ?? $product->name,
                    $category,
                    $product->id,
                    (bool) ($existing['remembered'] ?? false) || $category !== null,
                );
            }
        }

        foreach ($shoppingNames as $name) {
            $key = self::nameKey($name);
            if (! str_contains($key, $needle) || isset($rows[$key])) {
                continue;
            }
            $remembered = self::rememberedCategory($name);
            $rows[$key] = self::payload($name, $remembered, null, $remembered !== null);
        }

        $out = array_values($rows);
        usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return array_slice($out, 0, self::SUGGEST_LIMIT);
    }

    /**
     * @return array{name:string,category:?string,categoryLabel:?string,inventoryProductId:?int,remembered:bool}|null
     */
    public static function lookup(string $name, ?User $user, bool $includeCatalog): ?array
    {
        $familyId = (int) CurrentFamily::id();
        $key = self::nameKey($name);
        if (! $familyId || $key === '') {
            return null;
        }

        $includeCatalog = $includeCatalog && self::inventoryVisible($user);
        $memory = self::schemaReady()
            ? InventoryProductMemory::query()->where('name_key', $key)->first()
            : null;
        $product = $includeCatalog ? self::activeCatalogProduct($name) : null;
        if (! $memory && ! $product) {
            $visible = collect(self::visibleShoppingNames($user))->first(fn ($row) => self::nameKey($row) === $key);
            if (! $visible) {
                return $includeCatalog ? null : (
                    self::rememberedCategory($name)
                        ? self::payload($name, self::rememberedCategory($name), null, true)
                        : null
                );
            }

            return self::payload($visible, self::rememberedCategory($visible), null, self::rememberedCategory($visible) !== null);
        }

        $category = self::usableCategory($memory?->category) ?? self::usableCategory($product?->category);

        return self::payload(
            $memory?->display_name ?? $product?->name ?? $name,
            $category,
            $includeCatalog ? $product?->id : null,
            $category !== null,
        );
    }

    public static function rememberedCategory(string $name): ?string
    {
        $key = self::nameKey($name);
        if ($key === '') {
            return null;
        }
        if (self::schemaReady()) {
            $memory = InventoryProductMemory::query()->where('name_key', $key)->first();
            $fromMemory = self::usableCategory($memory?->category);
            if ($fromMemory) {
                return $fromMemory;
            }
        }
        $product = self::activeCatalogProduct($name);

        return self::usableCategory($product?->category);
    }

    public static function confirm(string $name, ?string $category, ?int $productId, bool $updateRemembered, ?User $user): void
    {
        if (! self::schemaReady()) {
            return;
        }
        $familyId = (int) CurrentFamily::id();
        $key = self::nameKey($name);
        $display = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        if (! $familyId || $key === '' || $display === '') {
            return;
        }

        DB::transaction(function () use ($category, $name, $productId, $updateRemembered, $user, $key, $display) {
            $usable = self::usableCategory($category);
            $product = self::inventoryVisible($user) ? self::activeCatalogProduct($name) : null;
            $productId = $product?->id ?? (self::inventoryVisible($user) ? $productId : null);
            $memory = InventoryProductMemory::query()->where('name_key', $key)->lockForUpdate()->first();

            if (! $memory) {
                $initial = $usable ?? self::usableCategory($product?->category);
                try {
                    InventoryProductMemory::query()->create([
                        'name_key' => $key,
                        'display_name' => $product?->name ?? $display,
                        'category' => $initial,
                        'inventory_product_id' => $productId,
                    ]);

                    return;
                } catch (UniqueConstraintViolationException $e) {
                    $memory = InventoryProductMemory::query()->where('name_key', $key)->lockForUpdate()->first();
                    if (! $memory) {
                        throw $e;
                    }
                } catch (ValidationException) {
                    InventoryProductMemory::query()->create([
                        'name_key' => $key,
                        'display_name' => $product?->name ?? $display,
                        'category' => null,
                        'inventory_product_id' => $productId,
                    ]);

                    return;
                }
            }

            $memory->display_name = $display;
            if ($productId && ! $memory->inventory_product_id) {
                $memory->inventory_product_id = $productId;
            }
            if ($updateRemembered && $usable) {
                $memory->category = $usable;
            }
            try {
                $memory->save();
            } catch (ValidationException) {
                $memory->category = $memory->getOriginal('category');
                $memory->save();
            }
        });
    }

    /**
     * Dictionary edit: future suggestions only. Catalog products and history stay as they are.
     */
    public static function updateRemembered(string $name, ?string $category): bool
    {
        if (! self::schemaReady()) {
            return false;
        }
        $key = self::nameKey($name);
        $usable = self::usableCategory($category);
        if ($key === '' || ! $usable) {
            return false;
        }

        return (bool) DB::transaction(function () use ($key, $usable) {
            $memory = InventoryProductMemory::query()->where('name_key', $key)->lockForUpdate()->first();
            if (! $memory) {
                return false;
            }
            $memory->category = $usable;
            try {
                $memory->save();
            } catch (ValidationException) {
                return false;
            }

            return true;
        });
    }

    public static function activeCatalogProduct(string $name): ?InventoryProduct
    {
        if (! Schema::hasTable('inventory_products')) {
            return null;
        }
        $key = self::nameKey($name);
        $legacy = InventoryProduct::nameKey($name);

        return InventoryProduct::query()
            ->whereNull('archived_at')
            ->where(function ($query) use ($key, $legacy) {
                $query->where('name_key', $legacy)->orWhere('name_key', $key);
            })
            ->orderBy('id')
            ->first()
            ?? InventoryProduct::query()
                ->whereNull('archived_at')
                ->orderBy('id')
                ->get()
                ->first(fn (InventoryProduct $product) => self::nameKey((string) $product->name) === $key);
    }

    public static function catalogNameTaken(string $name, ?int $ignoreProductId = null): bool
    {
        if (! Schema::hasTable('inventory_products')) {
            return false;
        }
        $key = self::nameKey($name);

        return InventoryProduct::query()
            ->when($ignoreProductId, fn ($query) => $query->where('id', '!=', $ignoreProductId))
            ->get(['id', 'name', 'name_key'])
            ->contains(fn (InventoryProduct $product) => self::nameKey((string) $product->name) === $key
                || (string) $product->name_key === InventoryProduct::nameKey($name));
    }

    public static function usableCategory(?string $category): ?string
    {
        $category = trim((string) $category);
        if ($category === '' || ! Schema::hasTable('shopping_departments')) {
            return null;
        }
        $familyId = (int) CurrentFamily::id();
        $department = ShoppingDepartment::withoutGlobalScope('family')
            ->where('family_id', $familyId)
            ->where('slug', $category)
            ->first();
        if (! $department || $department->archived_at) {
            return null;
        }
        if (Schema::hasTable('inventory_categories') && Schema::hasColumn('inventory_categories', 'archived_at')) {
            $archived = DB::table('inventory_categories')
                ->where('family_id', $familyId)
                ->where('key', $category)
                ->value('archived_at');
            if ($archived) {
                return null;
            }
        }

        return $department->slug;
    }

    /** @return list<array{name_key:string,display_name:string,category:?string,inventory_product_id:?int}> */
    public static function listForFamily(): array
    {
        if (! self::schemaReady()) {
            return [];
        }

        return InventoryProductMemory::query()
            ->orderBy('display_name')
            ->get()
            ->map(fn (InventoryProductMemory $row) => [
                'name_key' => $row->name_key,
                'display_name' => $row->display_name,
                'category' => self::usableCategory($row->category),
                'inventory_product_id' => $row->inventory_product_id,
            ])
            ->values()
            ->all();
    }

    /**
     * Dictionary rows the viewer may see. Private shopping names and Inventory-only names stay hidden
     * from people who cannot already see that source.
     *
     * @return list<array{name_key:string,display_name:string,category:?string,categoryLabel:?string,inventory_product_id:?int}>
     */
    public static function listVisible(?User $user): array
    {
        $includeCatalog = self::inventoryVisible($user);
        $shoppingKeys = [];
        foreach (self::visibleShoppingNames($user) as $shoppingName) {
            $shoppingKeys[self::nameKey($shoppingName)] = true;
        }
        $catalogKeys = [];
        if ($includeCatalog && Schema::hasTable('inventory_products')) {
            foreach (InventoryProduct::query()->whereNull('archived_at')->get(['name']) as $product) {
                $catalogKeys[self::nameKey((string) $product->name)] = true;
            }
        }

        $out = [];
        foreach (self::listForFamily() as $row) {
            $key = $row['name_key'];
            $fromShopping = isset($shoppingKeys[$key]);
            $fromCatalog = $includeCatalog && isset($catalogKeys[$key]);
            if (! $fromShopping && ! $fromCatalog) {
                continue;
            }
            $payload = self::payload($row['display_name'], $row['category'], $includeCatalog ? $row['inventory_product_id'] : null, $row['category'] !== null);
            $out[] = [
                'name_key' => $key,
                'display_name' => $row['display_name'],
                'category' => $payload['category'],
                'categoryLabel' => $payload['categoryLabel'],
                'inventory_product_id' => $includeCatalog ? $row['inventory_product_id'] : null,
            ];
        }

        return $out;
    }

    public static function visibleMemory(string $name, ?User $user): ?array
    {
        $key = self::nameKey($name);
        foreach (self::listVisible($user) as $row) {
            if ($row['name_key'] === $key) {
                return $row;
            }
        }

        return null;
    }

    public static function forget(string $name): void
    {
        if (! self::schemaReady()) {
            return;
        }
        InventoryProductMemory::query()->where('name_key', self::nameKey($name))->delete();
    }

    /**
     * @return array{name:string,category:?string,categoryLabel:?string,inventoryProductId:?int,remembered:bool}
     */
    private static function payload(string $name, ?string $category, ?int $productId, bool $remembered): array
    {
        $usable = self::usableCategory($category);
        $label = null;
        if ($usable) {
            $department = ShoppingDepartment::query()->where('slug', $usable)->first();
            $label = $department ? StoreTemplates::displayName($department->slug, $department->name) : $usable;
        }

        return [
            'name' => $name,
            'category' => $usable,
            'categoryLabel' => $label,
            'inventoryProductId' => $productId,
            'remembered' => $remembered && $usable !== null,
        ];
    }

    /** @return list<string> */
    private static function visibleShoppingNames(?User $user): array
    {
        if (! $user || ! Schema::hasTable('shopping_items')) {
            return [];
        }
        $lists = ShoppingList::with(['shareSetting', 'shares'])
            ->whereNull('archived_at')
            ->get()
            ->filter(fn (ShoppingList $list) => $list->visibility() === 'family' || $list->shares->contains('user_id', $user->id))
            ->pluck('id');
        if ($lists->isEmpty()) {
            return [];
        }

        return ShoppingItem::query()
            ->whereIn('shopping_list_id', $lists)
            ->orderBy('name')
            ->pluck('name')
            ->unique()
            ->values()
            ->all();
    }
}
