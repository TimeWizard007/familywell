<?php

namespace Modules\Shopping;

use App\Support\Translations;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\InventoryCategory;

/**
 * Canonical family-wide product taxonomy.
 *
 * shopping_departments is the only editable catalog. inventory_categories is a compatibility
 * projection. Shop aisle order stays in shopping_aisles / shopping_shop_departments.
 *
 * Shopping items store a department snapshot. Changing a linked product category later does not
 * rewrite historical shopping_items.department values. New links, replenishment, receipt and
 * barcode create copy the product's current canonical category when it is known.
 *
 * Inventory writes distinguish contracts:
 * - canonical: household means Household Cleaning, supplies means Household Supplies.
 * - legacy: household means the invite.11 Inventory Household category, now supplies.
 * - omitted on a migrated family: household is rejected as ambiguous.
 * drinks and cleaning stay legacy aliases in every contract. Shopping household stays cleaning.
 */
class SharedProductCategories
{
    public const FRESH_COUNT = 37;

    public const MIGRATION_VERSION = 1;

    /** @var null|callable(int):void */
    public static $testInterrupt = null;

    private static bool $migrating = false;

    /**
     * Fresh-install builtins, other last.
     *
     * @var list<array{0:string,1:string,2:string}>
     */
    public const BUILTINS = [
        ['produce', 'Fruit & Vegetables', 'carrot'],
        ['dairy', 'Dairy & Eggs', 'milk'],
        ['bakery', 'Bakery', 'croissant'],
        ['meat', 'Meat & Cold Cuts', 'beef'],
        ['fish', 'Fish & Seafood', 'fish'],
        ['pantry', 'Dry Goods', 'package'],
        ['canned', 'Canned & Preserved Foods', 'box'],
        ['ready', 'Ready Meals', 'cookie'],
        ['spices', 'Spices & Sauces', 'leaf'],
        ['sweets', 'Sweets & Snacks', 'candy'],
        ['beverages', 'Beverages', 'cup-soda'],
        ['coffee', 'Coffee & Tea', 'coffee'],
        ['frozen', 'Frozen Foods', 'snowflake'],
        ['baby', 'Baby & Children', 'baby'],
        ['personal-care', 'Personal Care & Cosmetics', 'sparkles'],
        ['household', 'Household Cleaning', 'spray-can'],
        ['supplies', 'Household Supplies', 'home'],
        ['pet', 'Pet Supplies', 'dog'],
        ['hand-tools', 'Hand tools', 'wrench'],
        ['power-tools', 'Power tools', 'drill'],
        ['gardening', 'Gardening', 'sprout'],
        ['plumbing', 'Plumbing', 'droplets'],
        ['electrical', 'Electrical', 'zap'],
        ['paint', 'Paint', 'paint-roller'],
        ['hardware', 'Hardware', 'bolt'],
        ['medicine', 'Medicine', 'pill'],
        ['vitamins', 'Vitamins', 'tablets'],
        ['electronics', 'Electronics', 'cpu'],
        ['appliances', 'Household appliances', 'plug'],
        ['furniture', 'Furniture', 'sofa'],
        ['office', 'Office supplies', 'briefcase'],
        ['automotive', 'Automotive', 'car'],
        ['clothing', 'Clothing & footwear', 'shirt'],
        ['sports', 'Sports equipment', 'dumbbell'],
        ['toys', 'Toys', 'puzzle'],
        ['spare-parts', 'Spare parts', 'cog'],
        ['other', 'Other', 'basket'],
    ];

    /** Inventory default keys that map onto an existing canonical slug. Namespace is inventory. */
    public const INVENTORY_ALIASES = [
        'drinks' => 'beverages',
        'cleaning' => 'household',
        'household' => 'supplies',
        'other' => 'other',
    ];

    /** Ambiguous invite.11 inventory defaults. Preserved on populated installs, never fresh defaults. */
    public const LEGACY_AMBIGUOUS = [
        'food' => ['Food', 'utensils'],
        'bathroom' => ['Bathroom', 'shower-head'],
        'laundry' => ['Laundry', 'washing-machine'],
    ];

    /** @var list<string> */
    public const NEW_SLUGS = [
        'hand-tools', 'power-tools', 'gardening', 'plumbing', 'electrical', 'paint', 'hardware',
        'medicine', 'vitamins', 'electronics', 'appliances', 'furniture', 'office', 'automotive',
        'clothing', 'sports', 'toys', 'spare-parts',
    ];

    public static function builtins(): array
    {
        return self::BUILTINS;
    }

    public static function slugs(): array
    {
        return array_column(self::BUILTINS, 0);
    }

    public static function isBuiltin(string $slug): bool
    {
        return in_array($slug, self::slugs(), true);
    }

    public static function englishName(string $slug): ?string
    {
        foreach (self::BUILTINS as [$builtinSlug, $name]) {
            if ($builtinSlug === $slug) {
                return $name;
            }
        }

        return self::LEGACY_AMBIGUOUS[$slug][0] ?? null;
    }

    public static function labelKey(string $slug, string $name): ?string
    {
        $english = self::englishName($slug);
        if ($english === null || $name !== $english) {
            return null;
        }
        if (isset(self::LEGACY_AMBIGUOUS[$slug])) {
            return 'inventory.category_'.$slug;
        }

        return 'shopping.aisle_'.str_replace('-', '_', $slug);
    }

    public static function schemaReady(): bool
    {
        return Schema::hasTable('shopping_departments')
            && Schema::hasTable('inventory_categories')
            && Schema::hasColumn('inventory_categories', 'archived_at')
            && Schema::hasTable('inventory_category_aliases')
            && Schema::hasTable('inventory_category_migrations')
            && Schema::hasTable('inventory_category_migration_journal');
    }

    public static function migrationCompleted(int $familyId): bool
    {
        if (! self::schemaReady() || $familyId < 1) {
            return false;
        }

        return DB::table('inventory_category_migrations')
            ->where('family_id', $familyId)
            ->where('version', self::MIGRATION_VERSION)
            ->where('status', 'completed')
            ->exists();
    }

    /**
     * Read-path initialization. Seeds a fresh family. Never rewrites a populated family that
     * has not finished the explicit migration, and never rewrites before the schema is ready.
     */
    public static function ensure(int $familyId): void
    {
        if ($familyId < 1 || ! Schema::hasTable('shopping_departments')) {
            return;
        }
        if (! self::schemaReady()) {
            return;
        }
        if (self::migrationCompleted($familyId)) {
            DepartmentCatalog::placeMissingBuiltins($familyId);
            self::syncProjection($familyId);

            return;
        }
        if (self::inventoryLooksPopulated($familyId)) {
            return;
        }

        self::migrateFamily($familyId);
    }

    /** Migrate every family once the category schema exists. Safe to call repeatedly. */
    public static function migrateReadyFamilies(): void
    {
        if (! self::schemaReady()) {
            return;
        }
        $ids = collect();
        foreach (['shopping_departments', 'inventory_categories', 'inventory_items', 'inventory_products', 'shopping_items', 'families'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $table === 'families' ? 'id' : 'family_id')) {
                $ids = $ids->merge(DB::table($table)->distinct()->pluck($table === 'families' ? 'id' : 'family_id'));
            }
        }
        foreach ($ids->unique()->filter() as $familyId) {
            $familyId = (int) $familyId;
            if (self::migrationCompleted($familyId) || ! self::familyHasTaxonomyData($familyId)) {
                continue;
            }
            self::migrateFamily($familyId);
        }
    }

    /**
     * Explicit family migration. Atomic, idempotent, and safe to retry after interruption.
     *
     * @return list<array{source:string,key:string,canonical:?string,note:string}>
     */
    public static function migrateFamily(int $familyId): array
    {
        if ($familyId < 1 || ! self::schemaReady()) {
            return [];
        }
        if (self::migrationCompleted($familyId)) {
            DepartmentCatalog::placeMissingBuiltins($familyId);
            self::syncProjection($familyId);

            return [];
        }

        return DB::transaction(function () use ($familyId) {
            DB::table('families')->where('id', $familyId)->lockForUpdate()->first();
            if (self::migrationCompleted($familyId)) {
                return [];
            }

            self::$migrating = true;
            try {
                self::markMigration($familyId, 'running');
                self::snapshotFamily($familyId);
                DepartmentCatalog::placeMissingBuiltins($familyId);

                $exceptions = [];
                if (Schema::hasTable('inventory_categories')) {
                    $exceptions = self::migrateInventory($familyId);
                }
                if (is_callable(self::$testInterrupt)) {
                    (self::$testInterrupt)($familyId);
                }
                self::syncProjection($familyId);
                DepartmentCatalog::placeMissingBuiltins($familyId);
                self::syncProjection($familyId);
                self::recordJournal($familyId, 'completed', ['exceptions' => $exceptions]);
                self::markMigration($familyId, 'completed', $exceptions);

                return $exceptions;
            } finally {
                self::$migrating = false;
            }
        });
    }

    public static function syncProjection(int $familyId): void
    {
        if (! Schema::hasTable('inventory_categories') || ! Schema::hasTable('shopping_departments')) {
            return;
        }
        if (! Schema::hasColumn('inventory_categories', 'archived_at')) {
            return;
        }
        // Ordinary writes must not project or delete invite.11 inventory rows before migration finishes.
        if (! self::$migrating && ! self::migrationCompleted($familyId) && self::inventoryLooksPopulated($familyId)) {
            return;
        }

        $departments = ShoppingDepartment::withoutGlobalScope('family')
            ->where('family_id', $familyId)
            ->orderBy('position')
            ->orderBy('id')
            ->get();
        $keep = [];
        $now = now();
        foreach ($departments as $dept) {
            $keep[] = $dept->slug;
            $payload = [
                'name' => $dept->name,
                'icon' => $dept->icon,
                'is_default' => self::isBuiltin($dept->slug) || isset(self::LEGACY_AMBIGUOUS[$dept->slug]),
                'position' => (int) $dept->position,
                'archived_at' => $dept->archived_at,
                'updated_at' => $now,
            ];
            $existing = DB::table('inventory_categories')
                ->where('family_id', $familyId)
                ->where('key', $dept->slug)
                ->first();
            if ($existing) {
                DB::table('inventory_categories')->where('id', $existing->id)->update($payload);
            } else {
                try {
                    DB::transaction(function () use ($payload, $familyId, $dept, $now) {
                        DB::table('inventory_categories')->insert($payload + [
                            'family_id' => $familyId,
                            'key' => $dept->slug,
                            'color' => InventoryCategory::colorFor($dept->slug),
                            'created_at' => $now,
                        ]);
                    });
                } catch (UniqueConstraintViolationException) {
                    DB::table('inventory_categories')
                        ->where('family_id', $familyId)
                        ->where('key', $dept->slug)
                        ->update($payload);
                }
            }
        }

        $stale = DB::table('inventory_categories')->where('family_id', $familyId);
        if ($keep !== []) {
            $stale->whereNotIn('key', $keep);
        }
        $stale->delete();
    }

    public static function canonicalKey(int $familyId, ?string $value, string $namespace = 'inventory', ?string $contract = null): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        if ($namespace === 'inventory' && $value === 'household') {
            return self::resolveHousehold($familyId, $contract);
        }

        $aliases = self::aliases($familyId, $namespace);
        if ($namespace === 'inventory' && ($contract === 'legacy' || $contract === null) && isset($aliases[$value]) && $aliases[$value] !== $value) {
            $bySlug = self::catalogSlug($familyId, $value);
            if (! $bySlug) {
                return $aliases[$value];
            }
        }

        $bySlug = self::catalogSlug($familyId, $value);
        if ($bySlug) {
            return $bySlug;
        }

        if (isset($aliases[$value])) {
            return $aliases[$value];
        }

        return null;
    }

    public static function shoppingDepartment(int $familyId, ?string $category): string
    {
        self::ensure($familyId);
        $contract = self::migrationCompleted($familyId) ? 'canonical' : 'legacy';
        $canonical = self::canonicalKey($familyId, $category, 'inventory', $contract)
            ?? self::canonicalKey($familyId, $category, 'shopping', 'canonical');
        if ($canonical) {
            return $canonical;
        }
        $name = Quantity::displayName((string) $category);
        if ($name !== '') {
            $byName = ShoppingDepartment::withoutGlobalScope('family')
                ->where('family_id', $familyId)
                ->where('name_key', Quantity::nameKey($name))
                ->first();
            if ($byName) {
                return $byName->slug;
            }
        }

        return DepartmentCatalog::FALLBACK;
    }

    /** @return array<string, string> */
    public static function aliases(int $familyId, string $namespace): array
    {
        if (! Schema::hasTable('inventory_category_aliases')) {
            return [];
        }
        $rows = DB::table('inventory_category_aliases')
            ->where('family_id', $familyId)
            ->where('namespace', $namespace)
            ->pluck('canonical_slug', 'source_key')
            ->all();

        if ($namespace === 'inventory') {
            return $rows + ['drinks' => 'beverages', 'cleaning' => 'household', 'other' => 'other'];
        }

        return $rows;
    }

    public static function householdIsAmbiguous(int $familyId): bool
    {
        if (! self::migrationCompleted($familyId)) {
            return false;
        }
        $alias = DB::table('inventory_category_aliases')
            ->where('family_id', $familyId)
            ->where('namespace', 'inventory')
            ->where('source_key', 'household')
            ->value('canonical_slug');

        return $alias === 'supplies';
    }

    private static function resolveHousehold(int $familyId, ?string $contract): string
    {
        if ($contract === 'canonical') {
            return 'household';
        }
        if ($contract === 'legacy') {
            return self::householdIsAmbiguous($familyId) || ! self::migrationCompleted($familyId) ? 'supplies' : 'household';
        }
        if (self::householdIsAmbiguous($familyId)) {
            throw ValidationException::withMessages([
                'category' => Translations::get('inventory.category_household_ambiguous'),
            ]);
        }
        if (! self::migrationCompleted($familyId) && self::inventoryLooksPopulated($familyId)) {
            return 'household';
        }

        return 'household';
    }

    private static function catalogSlug(int $familyId, string $value): ?string
    {
        if (! Schema::hasTable('shopping_departments')) {
            return null;
        }
        $bySlug = ShoppingDepartment::withoutGlobalScope('family')
            ->where('family_id', $familyId)
            ->where('slug', $value)
            ->first();

        return $bySlug?->slug;
    }

    /**
     * @return list<array{source:string,key:string,canonical:?string,note:string}>
     */
    private static function migrateInventory(int $familyId): array
    {
        $exceptions = [];
        $populated = self::inventoryLooksPopulated($familyId);

        if ($populated) {
            foreach (['household' => 'supplies', 'cleaning' => 'household', 'drinks' => 'beverages'] as $from => $to) {
                self::rememberAlias($familyId, 'inventory', $from, $to, 'invite.11 inventory default');
                self::rewriteKey($familyId, $from, $to);
            }
            self::rememberAlias($familyId, 'inventory', 'other', 'other', 'invite.11 inventory default');
        } else {
            foreach (['drinks' => 'beverages', 'cleaning' => 'household', 'other' => 'other'] as $from => $to) {
                self::rememberAlias($familyId, 'inventory', $from, $to, 'canonical alias');
            }
        }

        if ($populated) {
            foreach (self::LEGACY_AMBIGUOUS as $slug => [$name, $icon]) {
                if (! self::legacyPresent($familyId, $slug)) {
                    continue;
                }
                if (self::catalogSlug($familyId, $slug)) {
                    continue;
                }
                $created = DepartmentCatalog::insertIndependent(
                    $familyId,
                    $slug,
                    $name,
                    $icon,
                    self::inventoryArchivedAt($familyId, $slug),
                    self::inventoryPosition($familyId, $slug),
                );
                if ($created->slug !== $slug) {
                    self::rememberAlias($familyId, 'inventory', $slug, $created->slug, 'legacy slug collision');
                    self::rewriteKey($familyId, $slug, $created->slug);
                    $exceptions[] = [
                        'source' => 'inventory',
                        'key' => $slug,
                        'canonical' => $created->slug,
                        'note' => 'legacy category could not keep its original slug',
                    ];
                }
            }
        }

        $customs = DB::table('inventory_categories')
            ->where('family_id', $familyId)
            ->orderBy('position')
            ->orderBy('id')
            ->get();
        foreach ($customs as $custom) {
            $key = (string) $custom->key;
            if (isset(self::INVENTORY_ALIASES[$key]) || isset(self::LEGACY_AMBIGUOUS[$key])) {
                continue;
            }
            if (self::catalogSlug($familyId, $key) && self::aliasTarget($familyId, $key) === $key) {
                continue;
            }
            $exceptions = array_merge($exceptions, self::promoteCustom($familyId, $custom));
        }

        self::rewriteStoredAliases($familyId);

        return $exceptions;
    }

    private static function inventoryLooksPopulated(int $familyId): bool
    {
        $markers = ['food', 'drinks', 'cleaning', 'bathroom', 'laundry'];
        if (Schema::hasTable('inventory_categories')
            && DB::table('inventory_categories')->where('family_id', $familyId)->whereIn('key', $markers)->exists()) {
            return true;
        }
        if (Schema::hasTable('inventory_categories')
            && DB::table('inventory_categories')->where('family_id', $familyId)->where('key', 'household')->where(function ($q) {
                $q->where('icon', 'house')->orWhereIn('name', ['Household', 'Dom']);
            })->exists()) {
            return true;
        }
        foreach (['inventory_items', 'inventory_products'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'category')) {
                continue;
            }
            if (DB::table($table)->where('family_id', $familyId)->whereIn('category', [...$markers, 'drinks', 'cleaning'])->exists()) {
                return true;
            }
        }
        if (Schema::hasTable('inventory_items')
            && DB::table('inventory_items')->where('family_id', $familyId)->where('category', 'household')->exists()
            && Schema::hasTable('inventory_categories')
            && DB::table('inventory_categories')->where('family_id', $familyId)->where('key', 'household')->where('name', 'Household')->exists()) {
            return true;
        }

        return false;
    }

    private static function legacyPresent(int $familyId, string $slug): bool
    {
        if (DB::table('inventory_categories')->where('family_id', $familyId)->where('key', $slug)->exists()) {
            return true;
        }
        foreach (['inventory_items', 'inventory_products'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'category')
                && DB::table($table)->where('family_id', $familyId)->where('category', $slug)->exists()) {
                return true;
            }
        }

        return false;
    }

    private static function inventoryArchivedAt(int $familyId, string $key): ?string
    {
        if (! Schema::hasColumn('inventory_categories', 'archived_at')) {
            return null;
        }
        $value = DB::table('inventory_categories')->where('family_id', $familyId)->where('key', $key)->value('archived_at');

        return $value ? (string) $value : null;
    }

    private static function inventoryPosition(int $familyId, string $key): ?int
    {
        $value = DB::table('inventory_categories')->where('family_id', $familyId)->where('key', $key)->value('position');

        return $value === null ? null : (int) $value;
    }

    private static function familyHasTaxonomyData(int $familyId): bool
    {
        if (Schema::hasTable('shopping_departments')
            && DB::table('shopping_departments')->where('family_id', $familyId)->exists()) {
            return true;
        }
        if (Schema::hasTable('inventory_categories')
            && DB::table('inventory_categories')->where('family_id', $familyId)->exists()) {
            return true;
        }
        foreach (['inventory_items', 'inventory_products'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'category')
                && DB::table($table)->where('family_id', $familyId)->whereNotNull('category')->exists()) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $payload */
    private static function recordJournal(int $familyId, string $action, array $payload): void
    {
        if (! Schema::hasTable('inventory_category_migration_journal')) {
            return;
        }
        DB::table('inventory_category_migration_journal')->insert([
            'family_id' => $familyId,
            'action' => $action,
            'payload' => json_encode($payload),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return list<array{source:string,key:string,canonical:?string,note:string}>
     */
    private static function promoteCustom(int $familyId, object $custom): array
    {
        $key = (string) $custom->key;
        $already = self::aliasTarget($familyId, $key);
        if ($already && self::catalogSlug($familyId, $already)) {
            if ($already !== $key) {
                self::rewriteKey($familyId, $key, $already);
            }

            return [];
        }

        $name = Quantity::displayName((string) $custom->name);
        $name = $name === '' ? $key : $name;
        $icon = DepartmentCatalog::icon((string) $custom->icon);
        $slugBase = Str::slug(str_replace('_', '-', $key)) ?: Str::slug($name) ?: 'category';
        $nameTaken = ShoppingDepartment::withoutGlobalScope('family')
            ->where('family_id', $familyId)
            ->where('name_key', Quantity::nameKey($name))
            ->exists();
        $slugTaken = self::catalogSlug($familyId, $slugBase) !== null;

        $created = DepartmentCatalog::insertIndependent(
            $familyId,
            $slugBase,
            $name,
            $icon,
            isset($custom->archived_at) && $custom->archived_at ? (string) $custom->archived_at : null,
            isset($custom->position) ? (int) $custom->position : null,
        );

        $note = 'custom inventory category kept as an independent identity';
        if ($nameTaken || $slugTaken || $created->slug !== $key) {
            $note = 'custom category identity preserved with a collision-safe name or slug';
        }
        if ($created->slug !== $key) {
            self::rememberAlias($familyId, 'inventory', $key, $created->slug, $note);
            self::rewriteKey($familyId, $key, $created->slug);
        } else {
            self::rememberAlias($familyId, 'inventory', $key, $created->slug, $note);
        }

        return ($nameTaken || $slugTaken) ? [[
            'source' => 'inventory',
            'key' => $key,
            'canonical' => $created->slug,
            'note' => $note,
        ]] : [];
    }

    private static function rewriteStoredAliases(int $familyId): void
    {
        $catalog = ShoppingDepartment::withoutGlobalScope('family')->where('family_id', $familyId)->pluck('slug')->all();
        foreach (self::aliases($familyId, 'inventory') as $from => $to) {
            if ($from === 'household') {
                continue;
            }
            if ($from !== $to && ! in_array($from, $catalog, true)) {
                self::rewriteKey($familyId, $from, $to);
            }
        }
    }

    private static function rewriteKey(int $familyId, string $from, string $to): void
    {
        foreach (['inventory_items', 'inventory_products'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'category')) {
                DB::table($table)->where('family_id', $familyId)->where('category', $from)->update(['category' => $to]);
            }
        }
    }

    private static function rememberAlias(int $familyId, string $namespace, string $source, string $canonical, string $note): void
    {
        $payload = [
            'canonical_slug' => $canonical,
            'note' => $note,
            'updated_at' => now(),
        ];
        $existing = DB::table('inventory_category_aliases')
            ->where('family_id', $familyId)
            ->where('namespace', $namespace)
            ->where('source_key', $source)
            ->first();
        if ($existing) {
            DB::table('inventory_category_aliases')->where('id', $existing->id)->update($payload);

            return;
        }
        $inserted = DB::table('inventory_category_aliases')->insertOrIgnore($payload + [
            'family_id' => $familyId,
            'namespace' => $namespace,
            'source_key' => $source,
            'created_at' => now(),
        ]);
        if ($inserted === 0) {
            DB::table('inventory_category_aliases')
                ->where('family_id', $familyId)
                ->where('namespace', $namespace)
                ->where('source_key', $source)
                ->update($payload);
        }
    }

    private static function aliasTarget(int $familyId, string $key): ?string
    {
        if (! Schema::hasTable('inventory_category_aliases')) {
            return null;
        }

        return DB::table('inventory_category_aliases')
            ->where('family_id', $familyId)
            ->where('namespace', 'inventory')
            ->where('source_key', $key)
            ->value('canonical_slug');
    }

    /** @param list<array{source:string,key:string,canonical:?string,note:string}> $exceptions */
    private static function markMigration(int $familyId, string $status, array $exceptions = []): void
    {
        $payload = [
            'version' => self::MIGRATION_VERSION,
            'status' => $status,
            'exceptions' => json_encode($exceptions),
            'updated_at' => now(),
            'completed_at' => $status === 'completed' ? now() : null,
        ];
        $existing = DB::table('inventory_category_migrations')->where('family_id', $familyId)->first();
        if ($existing) {
            DB::table('inventory_category_migrations')->where('id', $existing->id)->update($payload);

            return;
        }
        DB::table('inventory_category_migrations')->insert($payload + [
            'family_id' => $familyId,
            'created_at' => now(),
        ]);
    }

    private static function snapshotFamily(int $familyId): void
    {
        if (DB::table('inventory_category_migration_journal')->where('family_id', $familyId)->where('action', 'snapshot')->exists()) {
            return;
        }
        $snapshot = [
            'shopping_departments' => Schema::hasTable('shopping_departments')
                ? DB::table('shopping_departments')->where('family_id', $familyId)->get()->map(fn ($row) => (array) $row)->all()
                : [],
            'inventory_categories' => Schema::hasTable('inventory_categories')
                ? DB::table('inventory_categories')->where('family_id', $familyId)->get()->map(fn ($row) => (array) $row)->all()
                : [],
            'inventory_items' => Schema::hasTable('inventory_items')
                ? DB::table('inventory_items')->where('family_id', $familyId)->get(['id', 'category'])->map(fn ($row) => (array) $row)->all()
                : [],
            'inventory_products' => Schema::hasTable('inventory_products') && Schema::hasColumn('inventory_products', 'category')
                ? DB::table('inventory_products')->where('family_id', $familyId)->get(['id', 'category'])->map(fn ($row) => (array) $row)->all()
                : [],
        ];
        DB::table('inventory_category_migration_journal')->insert([
            'family_id' => $familyId,
            'action' => 'snapshot',
            'payload' => json_encode($snapshot),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function rollbackFamily(int $familyId): void
    {
        if (! Schema::hasTable('inventory_category_migration_journal')) {
            return;
        }
        $row = DB::table('inventory_category_migration_journal')
            ->where('family_id', $familyId)
            ->where('action', 'snapshot')
            ->first();
        if (! $row) {
            return;
        }
        $snapshot = json_decode((string) $row->payload, true) ?: [];
        DB::transaction(function () use ($familyId, $snapshot) {
            if (Schema::hasTable('shopping_departments')) {
                DB::table('shopping_departments')->where('family_id', $familyId)->delete();
                foreach ($snapshot['shopping_departments'] ?? [] as $dept) {
                    DB::table('shopping_departments')->insert($dept);
                }
            }
            if (Schema::hasTable('inventory_categories')) {
                DB::table('inventory_categories')->where('family_id', $familyId)->delete();
                foreach ($snapshot['inventory_categories'] ?? [] as $category) {
                    DB::table('inventory_categories')->insert($category);
                }
            }
            foreach ($snapshot['inventory_items'] ?? [] as $item) {
                DB::table('inventory_items')->where('id', $item['id'])->update(['category' => $item['category']]);
            }
            foreach ($snapshot['inventory_products'] ?? [] as $product) {
                DB::table('inventory_products')->where('id', $product['id'])->update(['category' => $product['category']]);
            }
            if (Schema::hasTable('inventory_category_aliases')) {
                DB::table('inventory_category_aliases')->where('family_id', $familyId)->delete();
            }
            if (Schema::hasTable('inventory_category_migrations')) {
                DB::table('inventory_category_migrations')->where('family_id', $familyId)->delete();
            }
            DB::table('inventory_category_migration_journal')->where('family_id', $familyId)->delete();
        });
    }
}
