<?php

namespace Modules\Shopping;

use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// Family-wide department catalog. An item still stores an aisle slug in shopping_items.department.
// The catalog is the shared name, icon, and default order. Each shop keeps its own walk order.
class DepartmentCatalog
{
    public const FALLBACK = 'other';

    /**
     * Icon slugs the editor can store. Keep this list the same as AISLE_ICON_KEYS in
     * resources/js/lib/shopping.ts. There is no shared source file.
     *
     * @var list<string>
     */
    public const ICONS = [
        'basket', 'carrot', 'milk', 'croissant', 'package', 'spray-can', 'snowflake', 'beef', 'cup-soda',
        'apple', 'fish', 'egg', 'wheat', 'coffee', 'wine', 'cookie', 'candy', 'ham', 'wrench', 'drill',
        'hammer', 'shovel', 'sprout', 'droplets', 'zap', 'paint-roller', 'bolt', 'ruler', 'plug', 'pill',
        'tablets', 'baby', 'bath', 'sparkles', 'heart-pulse', 'shirt', 'shopping-bag', 'gift', 'flower',
        'leaf', 'dog', 'home', 'star', 'box', 'tag',
        'cpu', 'sofa', 'briefcase', 'car', 'dumbbell', 'puzzle', 'cog',
        'utensils', 'shower-head', 'washing-machine', 'house',
    ];

    public static function icon(string $icon): string
    {
        return in_array($icon, self::ICONS, true) ? $icon : 'basket';
    }

    /**
     * Slugs that already mean this grocery category, even when the family renamed them.
     * A new slug such as fish is not owned: a custom row that reused the word is a different department.
     *
     * @var list<string>
     */
    public const OWNED_SLUGS = [
        'produce', 'dairy', 'bakery', 'pantry', 'household', 'frozen', 'meat', 'beverages', 'other',
        'baby', 'personal-care',
        'hand-tools', 'power-tools', 'gardening', 'plumbing', 'electrical', 'paint', 'hardware',
        'medicine', 'vitamins', 'electronics', 'appliances', 'furniture', 'office', 'automotive',
        'clothing', 'sports', 'toys', 'spare-parts',
    ];

    /**
     * Canonical family builtins. Does not rewrite an existing row. If Other was last, newly added
     * builtins are placed before it so Other remains the default fallback. Customized order is kept.
     */
    public static function ensureBuiltins(int $familyId): void
    {
        if (! Schema::hasTable('shopping_departments') || $familyId < 1) {
            return;
        }
        if (! SharedProductCategories::schemaReady()) {
            // Code may be live before the P1 schema exists. Keep the invite.11 grocery seed only.
            $other = self::findSlug($familyId, self::FALLBACK);
            $max = ShoppingDepartment::withoutGlobalScope('family')->where('family_id', $familyId)->max('position');
            $otherWasLast = $other === null || $max === null || (int) $other->position === (int) $max;
            foreach (StoreTemplates::default() as [$slug, $name, $icon]) {
                self::placeBuiltin($familyId, $slug, $name, $icon);
            }
            if ($otherWasLast) {
                self::pinOtherLast($familyId);
            }

            return;
        }
        SharedProductCategories::ensure($familyId);
        if (SharedProductCategories::migrationCompleted($familyId) || ! self::inventoryFamilyLooksPopulated($familyId)) {
            self::placeMissingBuiltins($familyId);
        }
    }

    private static function inventoryFamilyLooksPopulated(int $familyId): bool
    {
        return Schema::hasTable('inventory_categories')
            && DB::table('inventory_categories')->where('family_id', $familyId)->whereIn('key', ['food', 'drinks', 'cleaning', 'bathroom', 'laundry'])->exists();
    }

    /** Insert missing canonical builtins. Does not rewrite inventory keys or drop projection rows. */
    public static function placeMissingBuiltins(int $familyId): void
    {
        if (! Schema::hasTable('shopping_departments') || $familyId < 1) {
            return;
        }
        $other = self::findSlug($familyId, self::FALLBACK);
        $max = ShoppingDepartment::withoutGlobalScope('family')->where('family_id', $familyId)->max('position');
        $otherWasLast = $other === null || $max === null || (int) $other->position === (int) $max;

        foreach (SharedProductCategories::builtins() as [$slug, $name, $icon]) {
            self::placeBuiltin($familyId, $slug, $name, $icon);
        }

        if ($otherWasLast) {
            self::pinOtherLast($familyId);
        }
    }

    /**
     * Make sure this grocery category exists. An equivalent row is reused and left unchanged, including
     * when it is archived. A slug that already means something else gets a deterministic suffix.
     */
    public static function placeBuiltin(int $familyId, string $slug, string $name, string $icon): ShoppingDepartment
    {
        $existing = self::covering($familyId, $slug, $name);
        if ($existing) {
            return $existing;
        }
        $target = self::findSlug($familyId, $slug) ? self::freeSlug($familyId, $slug) : $slug;

        return self::insert($familyId, $target, $name, $icon, self::nextPosition($familyId));
    }

    /** The row that already is this grocery category, or null when the family does not have it yet. */
    public static function covering(int $familyId, string $slug, string $name): ?ShoppingDepartment
    {
        $bySlug = self::findSlug($familyId, $slug);
        if ($bySlug && self::slugIsThisCategory($slug, $bySlug, $name)) {
            return $bySlug;
        }
        foreach (self::equivalentNames($slug, $name) as $label) {
            $byName = self::findKey($familyId, Quantity::nameKey(Quantity::displayName($label)));
            if ($byName) {
                return $byName;
            }
        }

        return null;
    }

    /**
     * Create a department, or reuse the active one with the same normalized name when $reuse is set.
     * An archived name stays reserved. Settings passes $reuse false. The shop editor passes true.
     */
    public static function provision(int $familyId, string $raw, string $icon, bool $reuse): ShoppingDepartment
    {
        self::ensureBuiltins($familyId);
        $name = self::checkedName($raw);
        $existing = self::findKey($familyId, Quantity::nameKey($name));
        if ($existing) {
            return self::existingOrFail($existing, $reuse);
        }

        $row = self::insert($familyId, self::freeSlug($familyId, $name), $name, self::icon($icon), self::nextPosition($familyId));
        if (! $row->wasRecentlyCreated) {
            return self::existingOrFail($row, $reuse);
        }
        SharedProductCategories::syncProjection($familyId);

        return $row;
    }

    public static function rename(ShoppingDepartment $dept, string $raw): void
    {
        if ($dept->slug === self::FALLBACK) {
            throw ValidationException::withMessages(['name' => Translations::get('shopping.department_protected')]);
        }
        try {
            DB::transaction(function () use ($dept, $raw) {
                $locked = ShoppingDepartment::withoutGlobalScope('family')->whereKey($dept->id)->lockForUpdate()->first();
                if (! $locked || $locked->slug === self::FALLBACK) {
                    throw ValidationException::withMessages(['name' => Translations::get('shopping.department_protected')]);
                }
                $name = self::checkedName($raw);
                $key = Quantity::nameKey($name);
                $previous = $locked->name;
                if ($key !== $locked->name_key) {
                    $other = self::findKey((int) $locked->family_id, $key);
                    if ($other && $other->id !== $locked->id) {
                        throw ValidationException::withMessages(['name' => Translations::get(
                            $other->archived_at ? 'shopping.department_archived_name' : 'shopping.department_exists'
                        )]);
                    }
                    $locked->name_key = $key;
                }
                $locked->name = $name;
                $locked->save();
                self::propagateName($locked, $previous);
                $dept->setRawAttributes($locked->getAttributes());
                $dept->syncOriginal();
                SharedProductCategories::syncProjection((int) $locked->family_id);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => Translations::get('shopping.department_exists')]);
        }
    }

    public static function changeIcon(ShoppingDepartment $dept, string $icon): void
    {
        if (! in_array($icon, self::ICONS, true)) {
            throw ValidationException::withMessages(['icon' => Translations::get('shopping.department_icon_invalid')]);
        }
        if ($dept->slug === self::FALLBACK && $icon !== 'basket') {
            throw ValidationException::withMessages(['icon' => Translations::get('shopping.department_protected')]);
        }
        DB::transaction(function () use ($dept, $icon) {
            $locked = ShoppingDepartment::withoutGlobalScope('family')->whereKey($dept->id)->lockForUpdate()->first();
            if (! $locked) {
                return;
            }
            if ($locked->slug === self::FALLBACK && $icon !== 'basket') {
                throw ValidationException::withMessages(['icon' => Translations::get('shopping.department_protected')]);
            }
            $previous = $locked->icon;
            $locked->icon = $icon;
            $locked->save();
            if ($previous !== $icon) {
                ShoppingAisle::withoutGlobalScope('family')
                    ->where('family_id', $locked->family_id)
                    ->where('catalog_slug', $locked->slug)
                    ->where('icon', $previous)
                    ->update(['icon' => $icon]);
            }
            $dept->setRawAttributes($locked->getAttributes());
            $dept->syncOriginal();
            SharedProductCategories::syncProjection((int) $locked->family_id);
        });
    }

    public static function archive(ShoppingDepartment $dept): void
    {
        if ($dept->slug === self::FALLBACK) {
            throw ValidationException::withMessages(['name' => Translations::get('shopping.department_protected')]);
        }
        $dept->archived_at = $dept->archived_at ?? now();
        $dept->save();
        SharedProductCategories::syncProjection((int) $dept->family_id);
    }

    public static function isProtected(ShoppingDepartment $dept): bool
    {
        return $dept->slug === self::FALLBACK
            || in_array($dept->slug, self::OWNED_SLUGS, true)
            || SharedProductCategories::isBuiltin($dept->slug);
    }

    /**
     * @return array{canDelete: bool, builtin: bool, blockers: list<array{key: string, count: int, message: string}>}
     */
    public static function deletionState(ShoppingDepartment $dept): array
    {
        $builtin = self::isProtected($dept);
        $blockers = $builtin
            ? [['key' => 'builtin', 'count' => 1, 'message' => Translations::get('shopping.department_delete_builtin')]]
            : self::referenceBlockers((int) $dept->family_id, (string) $dept->slug);

        return [
            'canDelete' => ! $builtin && $blockers === [],
            'builtin' => $builtin,
            'blockers' => $blockers,
        ];
    }

    public static function deleteUnusedCustom(ShoppingDepartment $dept): void
    {
        DB::transaction(function () use ($dept) {
            $locked = ShoppingDepartment::withoutGlobalScope('family')->whereKey($dept->id)->lockForUpdate()->first();
            if (! $locked || (int) $locked->family_id !== (int) $dept->family_id) {
                throw ValidationException::withMessages(['department' => Translations::get('shopping.department_delete_missing')]);
            }
            $state = self::deletionState($locked);
            if ($state['builtin']) {
                throw ValidationException::withMessages(['department' => Translations::get('shopping.department_delete_builtin')]);
            }
            if (! $state['canDelete']) {
                throw ValidationException::withMessages([
                    'department' => self::blockedDeleteMessage($state['blockers']),
                ]);
            }
            $familyId = (int) $locked->family_id;
            self::rememberDeletion($familyId, (string) $locked->slug);
            $locked->delete();
            SharedProductCategories::syncProjection($familyId);
            $dept->setRawAttributes($locked->getAttributes());
        });
    }

    /**
     * Hold the live category row while a reference is written. A deleted custom slug is refused;
     * a never-catalogued aisle slug is left alone.
     */
    public static function guardReference(?string $slug, callable $write): mixed
    {
        $slug = trim((string) $slug);
        $familyId = (int) (CurrentFamily::id() ?? 0);
        if ($slug === '' || $familyId < 1 || ! Schema::hasTable('shopping_departments')) {
            return $write();
        }

        return DB::transaction(function () use ($familyId, $slug, $write) {
            $live = ShoppingDepartment::withoutGlobalScope('family')
                ->where('family_id', $familyId)
                ->where('slug', $slug)
                ->lockForUpdate()
                ->first();
            if (! $live && self::wasDeleted($familyId, $slug)) {
                throw ValidationException::withMessages([
                    'department' => Translations::get('shopping.department_delete_missing'),
                ]);
            }

            return $write();
        });
    }

    public static function wasDeleted(int $familyId, string $slug): bool
    {
        if ($familyId < 1 || $slug === '' || ! Schema::hasTable('shopping_department_deletions')) {
            return false;
        }

        return DB::table('shopping_department_deletions')
            ->where('family_id', $familyId)
            ->where('slug', $slug)
            ->exists();
    }

    private static function rememberDeletion(int $familyId, string $slug): void
    {
        if ($slug === '' || ! Schema::hasTable('shopping_department_deletions')) {
            return;
        }
        DB::table('shopping_department_deletions')->updateOrInsert(
            ['family_id' => $familyId, 'slug' => $slug],
            ['updated_at' => now(), 'created_at' => now()],
        );
    }

    private static function forgetDeletion(int $familyId, string $slug): void
    {
        if ($slug === '' || ! Schema::hasTable('shopping_department_deletions')) {
            return;
        }
        DB::table('shopping_department_deletions')
            ->where('family_id', $familyId)
            ->where('slug', $slug)
            ->delete();
    }

    /**
     * @param  list<array{key: string, count: int, message: string}>  $blockers
     */
    public static function blockedDeleteMessage(array $blockers): string
    {
        $parts = array_values(array_filter(array_map(fn (array $row) => $row['message'], $blockers)));

        return trim(Translations::get('shopping.department_delete_blocked').' '.implode(' ', $parts).' '.Translations::get('shopping.department_delete_hint'));
    }

    /**
     * Live and historical references. Deletion never rewrites these rows.
     *
     * @return list<array{key: string, count: int, message: string}>
     */
    private static function referenceBlockers(int $familyId, string $slug): array
    {
        $blockers = [];
        $add = function (string $key, int $count, string $choiceKey) use (&$blockers): void {
            if ($count > 0) {
                $blockers[] = ['key' => $key, 'count' => $count, 'message' => Translations::choice($choiceKey, $count)];
            }
        };

        if (Schema::hasTable('shopping_items')) {
            $add('shopping_items', (int) DB::table('shopping_items')->where('family_id', $familyId)->where('department', $slug)->count(), 'shopping.department_block_shopping');
        }
        if (Schema::hasTable('inventory_items')) {
            $add('inventory_items', (int) DB::table('inventory_items')->where('family_id', $familyId)->where('category', $slug)->count(), 'shopping.department_block_inventory_items');
        }
        if (Schema::hasTable('inventory_products')) {
            $add('inventory_products', (int) DB::table('inventory_products')->where('family_id', $familyId)->where('category', $slug)->count(), 'shopping.department_block_products');
        }
        if (Schema::hasTable('inventory_product_memories')) {
            $add('product_memories', (int) DB::table('inventory_product_memories')->where('family_id', $familyId)->where('category', $slug)->count(), 'shopping.department_block_memories');
        }
        $shopCount = 0;
        if (Schema::hasTable('shopping_aisles')) {
            $shopCount += (int) DB::table('shopping_aisles')->where('family_id', $familyId)
                ->where(fn ($q) => $q->where('catalog_slug', $slug)->orWhere('slug', $slug))
                ->count();
        }
        if (Schema::hasTable('shopping_shop_departments')) {
            $shopCount += (int) DB::table('shopping_shop_departments')->where('family_id', $familyId)->where('department_slug', $slug)->count();
        }
        $add('shops', $shopCount, 'shopping.department_block_shops');
        if (Schema::hasTable('inventory_category_aliases')) {
            $add('aliases', (int) DB::table('inventory_category_aliases')->where('family_id', $familyId)
                ->where(fn ($q) => $q->where('canonical_slug', $slug)->orWhere('source_key', $slug))
                ->count(), 'shopping.department_block_aliases');
        }

        return $blockers;
    }

    /** @param  list<string>  $slugs */
    public static function reorder(int $familyId, array $slugs): void
    {
        foreach (array_values($slugs) as $i => $slug) {
            ShoppingDepartment::withoutGlobalScope('family')
                ->where('family_id', $familyId)
                ->where('slug', $slug)
                ->update(['position' => $i]);
        }
        SharedProductCategories::syncProjection($familyId);
    }

    /**
     * Link one existing aisle to the catalog without changing the aisle slug or the item department.
     * Exact template rows and identical slug+name+icon rows share one department. A different name or
     * icon for the same slug becomes its own department (`aisle-{id}`) and the aisle slug stays.
     * The slug `other` always links to the single fallback department. Its shop label is left as stored.
     */
    public static function adopt(ShoppingAisle $aisle): void
    {
        $familyId = (int) $aisle->family_id;
        if ($aisle->catalog_slug) {
            self::rememberShop($familyId, (string) $aisle->store, (string) $aisle->catalog_slug, (int) $aisle->position);

            return;
        }

        self::ensureBuiltins($familyId);
        $slug = (string) $aisle->slug;
        if ($slug === self::FALLBACK) {
            self::link($aisle, self::FALLBACK);

            return;
        }

        $name = Quantity::displayName((string) $aisle->name);
        $name = $name === '' ? $slug : self::fit($name);
        $icon = self::icon((string) $aisle->icon);
        $key = Quantity::nameKey($name);
        $bySlug = self::findSlug($familyId, $slug);

        if ($bySlug && self::isExactTemplate($slug, $name, $icon) && ! StoreTemplates::nonGroceryName($slug, $name)) {
            self::link($aisle, $bySlug->slug);
            if ($aisle->name !== $bySlug->name || $aisle->icon !== $bySlug->icon) {
                $aisle->name = $bySlug->name;
                $aisle->icon = $bySlug->icon;
                $aisle->save();
            }

            return;
        }

        if ($bySlug && $bySlug->name_key === $key && $bySlug->icon === $icon) {
            self::link($aisle, $bySlug->slug);

            return;
        }

        if (! $bySlug && ! self::findKey($familyId, $key)) {
            self::link($aisle, self::insert($familyId, $slug, $name, $icon, self::nextPosition($familyId))->slug);

            return;
        }

        $separate = self::disambiguate($familyId, $name, (string) $aisle->store, (int) $aisle->id);
        $created = self::insert($familyId, 'aisle-'.$aisle->id, $separate, $icon, self::nextPosition($familyId));
        self::link($aisle, $created->slug);
    }

    public static function rememberShop(int $familyId, string $store, string $departmentSlug, int $position): void
    {
        $row = ShoppingShopDepartment::withoutGlobalScope('family')
            ->where('family_id', $familyId)
            ->where('store', $store)
            ->where('department_slug', $departmentSlug)
            ->first();
        if ($row) {
            if ((int) $row->position !== $position) {
                $row->position = $position;
                $row->save();
            }

            return;
        }
        try {
            $row = new ShoppingShopDepartment([
                'store' => $store,
                'department_slug' => $departmentSlug,
                'position' => $position,
            ]);
            $row->family_id = $familyId;
            $row->save();
        } catch (UniqueConstraintViolationException) {
            // The other request stored this shop link.
        }
    }

    /** Rebuild one shop's walk-order links from its aisle rows. Departments themselves stay. */
    public static function syncShop(int $familyId, string $store): void
    {
        $aisles = ShoppingAisle::withoutGlobalScope('family')
            ->where('family_id', $familyId)
            ->where('store', $store)
            ->orderBy('position')
            ->orderBy('id')
            ->get();
        $keep = [];
        foreach ($aisles as $aisle) {
            if (! $aisle->catalog_slug) {
                self::adopt($aisle);
                $aisle->refresh();
            }
            $slug = (string) $aisle->catalog_slug;
            if ($slug === '' || isset($keep[$slug])) {
                continue;
            }
            $keep[$slug] = (int) $aisle->position;
            self::rememberShop($familyId, $store, $slug, (int) $aisle->position);
        }

        $query = ShoppingShopDepartment::withoutGlobalScope('family')
            ->where('family_id', $familyId)
            ->where('store', $store);
        if ($keep !== []) {
            $query->whereNotIn('department_slug', array_keys($keep));
        }
        $query->delete();
    }

    /**
     * Shops with no aisle rows use the family's grocery departments, in family order.
     * Archived ones stay in the list so existing items still group. The picker hides them.
     *
     * @return list<array{slug: string, name: string, icon: string, archived: bool}>
     */
    public static function fallback(int $familyId): array
    {
        self::ensureBuiltins($familyId);
        $out = [];
        $seen = [];
        foreach (StoreTemplates::default() as [$slug, $name, $icon]) {
            $row = self::covering($familyId, $slug, $name);
            if (! $row) {
                $out[] = ['slug' => $slug, 'name' => $name, 'icon' => $icon, 'archived' => false];

                continue;
            }
            if (isset($seen[$row->id])) {
                continue;
            }
            $seen[$row->id] = true;
            $out[] = [
                'slug' => $row->slug,
                'name' => $row->name,
                'icon' => $row->icon,
                'archived' => $row->archived_at !== null,
            ];
        }

        return $out;
    }

    /** Link aisles that already exist. Does not read or write shopping_items.department. */
    public static function importExisting(): void
    {
        if (! Schema::hasTable('shopping_departments')) {
            return;
        }
        $ids = collect();
        foreach (['shopping_aisles', 'shopping_items', 'shopping_lists'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'family_id')) {
                $ids = $ids->merge(DB::table($table)->distinct()->pluck('family_id'));
            }
        }
        foreach ($ids->unique()->filter() as $familyId) {
            $familyId = (int) $familyId;
            self::ensureBuiltins($familyId);
            $aisles = ShoppingAisle::withoutGlobalScope('family')
                ->where('family_id', $familyId)
                ->orderBy('id')
                ->get();
            foreach ($aisles as $aisle) {
                self::adopt($aisle);
            }
        }
    }

    private static function link(ShoppingAisle $aisle, string $catalogSlug): void
    {
        $aisle->catalog_slug = $catalogSlug;
        $aisle->save();
        self::rememberShop((int) $aisle->family_id, (string) $aisle->store, $catalogSlug, (int) $aisle->position);
    }

    private static function propagateName(ShoppingDepartment $dept, string $previous): void
    {
        if ($previous === $dept->name) {
            return;
        }
        ShoppingAisle::withoutGlobalScope('family')
            ->where('family_id', $dept->family_id)
            ->where('catalog_slug', $dept->slug)
            ->where('name', $previous)
            ->update(['name' => $dept->name]);
    }

    private static function existingOrFail(ShoppingDepartment $existing, bool $reuse): ShoppingDepartment
    {
        if ($existing->archived_at !== null) {
            throw ValidationException::withMessages(['name' => Translations::get('shopping.department_archived_name')]);
        }
        if (! $reuse) {
            throw ValidationException::withMessages(['name' => Translations::get('shopping.department_exists')]);
        }

        return $existing;
    }

    public static function insertCustom(int $familyId, string $slug, string $name, string $icon): ShoppingDepartment
    {
        return self::insert($familyId, $slug, $name, $icon, self::nextPosition($familyId));
    }

    /**
     * Migration insert that keeps an independent identity. A matching name or slug is not reused.
     * The stored name and slug are suffixed until both unique constraints accept the row.
     */
    public static function insertIndependent(int $familyId, string $slug, string $name, string $icon, ?string $archivedAt = null, ?int $position = null): ShoppingDepartment
    {
        $baseName = self::fit($name === '' ? $slug : $name);
        $baseSlug = Str::slug(str_replace('_', '-', $slug)) ?: Str::slug($baseName) ?: 'category';
        $candidateName = $baseName;
        $candidateSlug = $baseSlug;
        for ($i = 0; $i < 50; $i++) {
            $nameTaken = self::findKey($familyId, Quantity::nameKey($candidateName)) !== null;
            $slugTaken = self::findSlug($familyId, $candidateSlug) !== null;
            if (! $nameTaken && ! $slugTaken) {
                $row = new ShoppingDepartment([
                    'slug' => $candidateSlug,
                    'name' => $candidateName,
                    'name_key' => Quantity::nameKey($candidateName),
                    'icon' => self::icon($icon),
                    'position' => $position ?? self::nextPosition($familyId),
                    'archived_at' => $archivedAt,
                ]);
                $row->family_id = $familyId;
                try {
                    DB::transaction(fn () => $row->save());
                    self::forgetDeletion($familyId, (string) $row->slug);

                    return $row;
                } catch (UniqueConstraintViolationException) {
                    // Nested transaction rolls back to a savepoint, so a unique race does not abort the family migration.
                }
            }
            $suffix = $i === 0 ? $baseSlug : $baseSlug.'-'.($i + 1);
            $candidateSlug = self::freeSlug($familyId, $suffix);
            $candidateName = self::fit($baseName.' ('.$suffix.')');
        }

        throw ValidationException::withMessages(['name' => Translations::get('shopping.department_exists')]);
    }

    public static function nextFreeSlug(int $familyId, string $base): string
    {
        return self::freeSlug($familyId, $base);
    }

    private static function pinOtherLast(int $familyId): void
    {
        $other = self::findSlug($familyId, self::FALLBACK);
        if (! $other) {
            return;
        }
        $max = (int) ShoppingDepartment::withoutGlobalScope('family')->where('family_id', $familyId)->max('position');
        if ((int) $other->position < $max) {
            $other->position = $max + 1;
            $other->save();
        }
    }

    private static function insert(int $familyId, string $slug, string $name, string $icon, int $position): ShoppingDepartment
    {
        $name = self::fit($name);
        $key = Quantity::nameKey($name);
        $found = self::findKey($familyId, $key);
        if ($found) {
            return $found;
        }
        if (self::findSlug($familyId, $slug)) {
            $slug = self::freeSlug($familyId, $slug);
        }
        try {
            $row = new ShoppingDepartment([
                'slug' => $slug,
                'name' => $name,
                'name_key' => $key,
                'icon' => self::icon($icon),
                'position' => $position,
            ]);
            $row->family_id = $familyId;
            self::saveRow($row);
            self::forgetDeletion($familyId, (string) $row->slug);

            return $row;
        } catch (UniqueConstraintViolationException) {
            $winner = self::findKey($familyId, $key);
            if ($winner) {
                return $winner;
            }
            $row = new ShoppingDepartment([
                'slug' => self::freeSlug($familyId, $slug),
                'name' => $name,
                'name_key' => $key,
                'icon' => self::icon($icon),
                'position' => $position,
            ]);
            $row->family_id = $familyId;
            self::saveRow($row);
            self::forgetDeletion($familyId, (string) $row->slug);

            return $row;
        }
    }

    /**
     * Nested transactions become savepoints. A unique race inside a family migration must not
     * abort the outer PostgreSQL transaction. Outside a transaction the insert stays a single statement
     * so a concurrent winner committed by another connection remains visible.
     */
    private static function saveRow(ShoppingDepartment $row): void
    {
        if (DB::connection()->getDriverName() === 'pgsql' && DB::transactionLevel() > 0) {
            DB::transaction(fn () => $row->save());

            return;
        }
        $row->save();
    }

    private static function disambiguate(int $familyId, string $name, string $store, int $id): string
    {
        $name = self::fit($name);
        if (! self::findKey($familyId, Quantity::nameKey($name))) {
            return $name;
        }
        foreach ([' ('.$store.')', ' ('.$store.' '.$id.')', ' ('.$id.')'] as $suffix) {
            $candidate = self::fit(mb_substr($name, 0, max(1, 60 - mb_strlen($suffix))).$suffix);
            if (! self::findKey($familyId, Quantity::nameKey($candidate))) {
                return $candidate;
            }
        }

        return self::fit('aisle-'.$id);
    }

    private static function checkedName(string $raw): string
    {
        $name = self::fit(Quantity::displayName($raw));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => Translations::get('shopping.department_name_invalid')]);
        }

        return $name;
    }

    private static function fit(string $name): string
    {
        $name = Quantity::displayName($name);
        if (mb_strlen($name) <= 60) {
            return $name;
        }

        return rtrim(mb_substr($name, 0, 60));
    }

    private static function freeSlug(int $familyId, string $base): string
    {
        $base = Str::slug($base) ?: 'department';
        $base = mb_substr($base, 0, 50);
        $slug = $base;
        $n = 2;
        while (self::findSlug($familyId, $slug)) {
            $suffix = '-'.$n;
            $slug = mb_substr($base, 0, 60 - strlen($suffix)).$suffix;
            $n++;
        }

        return $slug;
    }

    private static function nextPosition(int $familyId): int
    {
        $max = ShoppingDepartment::withoutGlobalScope('family')->where('family_id', $familyId)->max('position');

        return $max === null ? 0 : ((int) $max + 1);
    }

    /** @return list<string> */
    private static function equivalentNames(string $slug, string $canonical): array
    {
        $names = [$canonical, ...StoreTemplates::builtinNames($slug)];
        $shared = SharedProductCategories::englishName($slug);
        if ($shared) {
            $names[] = $shared;
        }

        return array_values(array_unique($names));
    }

    private static function slugIsThisCategory(string $slug, ShoppingDepartment $row, string $canonical): bool
    {
        if (in_array($slug, self::OWNED_SLUGS, true)) {
            return true;
        }
        $key = $row->name_key;

        return in_array($key, array_map(
            fn (string $label) => Quantity::nameKey(Quantity::displayName($label)),
            self::equivalentNames($slug, $canonical),
        ), true);
    }

    private static function findSlug(int $familyId, string $slug): ?ShoppingDepartment
    {
        return ShoppingDepartment::withoutGlobalScope('family')
            ->where('family_id', $familyId)
            ->where('slug', $slug)
            ->first();
    }

    private static function findKey(int $familyId, string $key): ?ShoppingDepartment
    {
        return ShoppingDepartment::withoutGlobalScope('family')
            ->where('family_id', $familyId)
            ->where('name_key', $key)
            ->first();
    }

    private static function isExactTemplate(string $slug, string $name, string $icon): bool
    {
        foreach (StoreTemplates::TEMPLATES as $template => $rows) {
            foreach ($rows as [$templateSlug, $templateName, $templateIcon]) {
                if ($templateSlug !== $slug || $templateIcon !== $icon) {
                    continue;
                }
                $accepted = [$templateName];
                if ($template === 'grocery') {
                    $accepted = array_merge($accepted, StoreTemplates::LEGACY_NAMES[$slug] ?? []);
                }
                if (in_array($name, $accepted, true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
