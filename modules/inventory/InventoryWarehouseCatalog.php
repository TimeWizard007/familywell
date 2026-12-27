<?php

namespace Modules\Inventory;

use App\Events\InventoryChanged;
use App\Support\Realtime;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Default warehouse, fresh Home tree, and conservative invite.11 location attach.
 * Stock quantities are never written here.
 */
final class InventoryWarehouseCatalog
{
    public const VERSION = 1;

    public static ?\Closure $testInterrupt = null;

    /** @return list<array{key:string,name:string,icon:string,parent:?string}> */
    public const FRESH_TREE = [
        ['key' => 'kitchen', 'name' => 'Kitchen', 'icon' => 'cooking-pot', 'parent' => null],
        ['key' => 'fridge', 'name' => 'Refrigerator', 'icon' => 'refrigerator', 'parent' => 'kitchen'],
        ['key' => 'freezer', 'name' => 'Freezer', 'icon' => 'snowflake', 'parent' => 'kitchen'],
        ['key' => 'kitchen_cupboards', 'name' => 'Kitchen cupboards', 'icon' => 'archive', 'parent' => 'kitchen'],
        ['key' => 'pantry', 'name' => 'Pantry', 'icon' => 'archive', 'parent' => 'kitchen'],
        ['key' => 'bathroom', 'name' => 'Bathroom', 'icon' => 'bath', 'parent' => null],
        ['key' => 'cabinet', 'name' => 'Cabinet', 'icon' => 'archive', 'parent' => 'bathroom'],
        ['key' => 'utility', 'name' => 'Utility room', 'icon' => 'washing-machine', 'parent' => null],
        ['key' => 'laundry', 'name' => 'Laundry', 'icon' => 'washing-machine', 'parent' => 'utility'],
        ['key' => 'office', 'name' => 'Office', 'icon' => 'briefcase', 'parent' => null],
        ['key' => 'garage', 'name' => 'Garage', 'icon' => 'warehouse', 'parent' => null],
        ['key' => 'other', 'name' => 'Other', 'icon' => 'map-pin', 'parent' => null],
    ];

    public static function schemaReady(): bool
    {
        return InventoryWarehouse::schemaReady()
            && Schema::hasTable('inventory_warehouse_migrations')
            && Schema::hasTable('inventory_warehouse_migration_journal');
    }

    public static function ensure(?int $familyId = null): void
    {
        $familyId ??= (int) CurrentFamily::id();
        if (! $familyId || ! self::schemaReady()) {
            return;
        }
        if (self::migrationCompleted($familyId)) {
            self::ensureDefaultWarehouse($familyId);

            return;
        }
        if (InventoryLocation::withoutGlobalScopes()->where('family_id', $familyId)->exists()) {
            return;
        }
        self::migrateFamily($familyId);
    }

    public static function migrateReadyFamilies(): void
    {
        if (! self::schemaReady()) {
            return;
        }
        $ids = collect();
        foreach (['inventory_locations', 'inventory_warehouses', 'families'] as $table) {
            if (Schema::hasTable($table)) {
                $ids = $ids->merge(DB::table($table)->distinct()->pluck($table === 'families' ? 'id' : 'family_id'));
            }
        }
        foreach ($ids->unique()->filter() as $familyId) {
            $familyId = (int) $familyId;
            if (self::migrationCompleted($familyId)) {
                self::ensureDefaultWarehouse($familyId);
                self::snapshotMovementWarehouses($familyId);

                continue;
            }
            if (! InventoryLocation::withoutGlobalScopes()->where('family_id', $familyId)->exists()
                && ! InventoryWarehouse::withoutGlobalScopes()->where('family_id', $familyId)->exists()) {
                continue;
            }
            self::migrateFamily($familyId);
        }
    }

    public static function migrateFamily(int $familyId): array
    {
        if ($familyId < 1 || ! self::schemaReady()) {
            return [];
        }
        if (self::migrationCompleted($familyId)) {
            self::ensureDefaultWarehouse($familyId);
            self::snapshotMovementWarehouses($familyId);

            return [];
        }

        return DB::transaction(function () use ($familyId) {
            DB::table('families')->where('id', $familyId)->lockForUpdate()->first();
            if (self::migrationCompleted($familyId)) {
                return [];
            }
            self::mark($familyId, 'running');
            self::snapshot($familyId);
            $exceptions = [];
            $hasLocations = InventoryLocation::withoutGlobalScopes()->where('family_id', $familyId)->exists();
            $warehouse = self::ensureDefaultWarehouse($familyId);
            if ($hasLocations) {
                $exceptions = array_merge($exceptions, self::attachExisting($familyId, $warehouse));
                $exceptions = array_merge($exceptions, self::conservativeNest($familyId));
                self::snapshotMovementWarehouses($familyId);
            } else {
                self::seedFreshTree($familyId, $warehouse);
            }
            if (is_callable(self::$testInterrupt)) {
                (self::$testInterrupt)($familyId);
            }
            self::journal($familyId, 'completed', ['exceptions' => $exceptions]);
            self::mark($familyId, 'completed', $exceptions);

            return $exceptions;
        });
    }

    public static function rollbackFamily(int $familyId): void
    {
        if (! self::schemaReady() || $familyId < 1) {
            return;
        }
        $rows = DB::table('inventory_warehouse_migration_journal')
            ->where('family_id', $familyId)
            ->orderBy('id')
            ->get();
        $snapshot = null;
        foreach ($rows as $row) {
            if ($row->action === 'snapshot') {
                $snapshot = json_decode((string) $row->payload, true);
            }
        }
        if (! is_array($snapshot)) {
            return;
        }
        DB::transaction(function () use ($familyId, $snapshot) {
            if (Schema::hasColumn('inventory_locations', 'warehouse_id')) {
                DB::table('inventory_locations')->where('family_id', $familyId)->update(['warehouse_id' => null, 'parent_id' => DB::raw('parent_id')]);
            }
            foreach ($snapshot['locations'] ?? [] as $loc) {
                DB::table('inventory_locations')->where('id', $loc['id'])->where('family_id', $familyId)->update([
                    'parent_id' => $loc['parent_id'],
                    'depth' => $loc['depth'],
                    'warehouse_id' => $loc['warehouse_id'] ?? null,
                ]);
            }
            if (Schema::hasColumn('inventory_movement_lines', 'warehouse_id')) {
                InventoryLedger::wipe(function () use ($familyId) {
                    DB::table('inventory_movement_lines')->where('family_id', $familyId)->update(['warehouse_id' => null]);
                });
            }
            $seeded = collect($snapshot['seeded_location_ids'] ?? []);
            if ($seeded->isNotEmpty()) {
                DB::table('inventory_locations')->where('family_id', $familyId)->whereIn('id', $seeded)->delete();
            }
            InventoryWarehouse::withoutGlobalScopes()->where('family_id', $familyId)->delete();
            DB::table('inventory_warehouse_migrations')->where('family_id', $familyId)->delete();
            DB::table('inventory_warehouse_migration_journal')->where('family_id', $familyId)->delete();
        });
    }

    public static function ensureDefaultWarehouse(int $familyId): InventoryWarehouse
    {
        $existing = InventoryWarehouse::withoutGlobalScopes()
            ->where('family_id', $familyId)
            ->where('is_default', true)
            ->whereNull('archived_at')
            ->first();
        if ($existing) {
            return $existing;
        }
        $now = now();
        $name = 'Home';
        try {
            $id = DB::table('inventory_warehouses')->insertGetId([
                'family_id' => $familyId,
                'public_id' => InventoryPublicId::make(),
                'key' => 'home',
                'name' => $name,
                'name_key' => InventoryWarehouse::nameKey($name),
                'description' => null,
                'icon' => 'house',
                'color' => InventoryWarehouse::DEFAULT_COLOR,
                'position' => 0,
                'is_default' => true,
                'archived_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $e) {
            $existing = InventoryWarehouse::withoutGlobalScopes()
                ->where('family_id', $familyId)
                ->where(function ($q) {
                    $q->where('is_default', true)->orWhere('key', 'home');
                })
                ->whereNull('archived_at')
                ->first();
            if ($existing) {
                if (! $existing->is_default) {
                    $existing->update(['is_default' => true]);
                }

                return $existing->fresh();
            }
            throw $e;
        }

        return InventoryWarehouse::withoutGlobalScopes()->findOrFail($id);
    }

    public static function lockFamilyWarehouses(int $familyId): void
    {
        DB::table('families')->where('id', $familyId)->lockForUpdate()->first();
        $ids = InventoryWarehouse::withoutGlobalScopes()->where('family_id', $familyId)->orderBy('id')->pluck('id');
        foreach ($ids as $id) {
            DB::table('inventory_warehouses')->where('id', $id)->lockForUpdate()->first();
        }
    }

    public static function setDefault(InventoryWarehouse $warehouse): void
    {
        $familyId = (int) $warehouse->family_id;
        DB::transaction(function () use ($warehouse, $familyId) {
            self::lockFamilyWarehouses($familyId);
            $fresh = InventoryWarehouse::withoutGlobalScopes()->where('id', $warehouse->id)->first();
            if (! $fresh || $fresh->archived_at) {
                throw ValidationException::withMessages(['warehouse' => Translations::get('inventory.warehouse_archived')]);
            }
            InventoryWarehouse::withoutGlobalScopes()->where('family_id', $familyId)->where('is_default', true)->update(['is_default' => false, 'updated_at' => now()]);
            $fresh->update(['is_default' => true]);
        });
    }

    public static function assertCanArchive(InventoryWarehouse $warehouse): void
    {
        if ($warehouse->is_default && ! $warehouse->archived_at) {
            throw ValidationException::withMessages(['warehouse' => Translations::get('inventory.warehouse_default_archive')]);
        }
        if (InventoryLocation::withoutGlobalScopes()->where('warehouse_id', $warehouse->id)->whereNull('archived_at')->exists()) {
            throw ValidationException::withMessages(['warehouse' => Translations::get('inventory.warehouse_has_locations')]);
        }
        if (Schema::hasTable('inventory_balances')) {
            $hasStock = DB::table('inventory_balances as b')
                ->join('inventory_locations as l', 'l.id', '=', 'b.location_id')
                ->where('l.warehouse_id', $warehouse->id)
                ->where('b.quantity', '>', 0)
                ->exists();
            if ($hasStock) {
                throw ValidationException::withMessages(['warehouse' => Translations::get('inventory.warehouse_has_stock')]);
            }
        }
        if (InventoryAssets::schemaReady()) {
            $locationIds = InventoryLocation::withoutGlobalScopes()->where('warehouse_id', $warehouse->id)->pluck('id');
            if ($locationIds->isNotEmpty() && InventoryAsset::query()->whereIn('location_id', $locationIds)->whereNull('archived_at')->whereIn('status', InventoryTracking::POSSESSED)->exists()) {
                throw ValidationException::withMessages(['warehouse' => Translations::get('inventory.warehouse_has_assets')]);
            }
        }
    }

    public static function breadcrumb(InventoryLocation $location): array
    {
        $parts = [];
        $walk = $location;
        $guard = 0;
        while ($walk && $guard++ < 5) {
            array_unshift($parts, ['id' => $walk->id, 'key' => $walk->key, 'name' => $walk->name, 'isDefault' => (bool) $walk->is_default, 'publicId' => $walk->public_id]);
            $walk = $walk->parent_id ? InventoryLocation::withoutGlobalScopes()->find($walk->parent_id) : null;
        }
        $warehouse = $location->warehouse_id
            ? InventoryWarehouse::withoutGlobalScopes()->find($location->warehouse_id)
            : null;

        return [
            'warehouse' => $warehouse?->toPayload(),
            'locations' => $parts,
        ];
    }

    public static function broadcastChanged(?int $familyId = null): void
    {
        $familyId ??= (int) CurrentFamily::id();
        if ($familyId < 1) {
            return;
        }
        DB::afterCommit(fn () => Realtime::broadcast(new InventoryChanged($familyId)));
    }

    private static function seedFreshTree(int $familyId, InventoryWarehouse $warehouse): void
    {
        $ids = [];
        $now = now();
        foreach (self::FRESH_TREE as $i => $row) {
            $parentId = $row['parent'] ? ($ids[$row['parent']] ?? null) : null;
            $depth = $parentId ? ((int) DB::table('inventory_locations')->where('id', $parentId)->value('depth') + 1) : 1;
            $ids[$row['key']] = DB::table('inventory_locations')->insertGetId([
                'family_id' => $familyId,
                'warehouse_id' => $warehouse->id,
                'key' => $row['key'],
                'name' => $row['name'],
                'icon' => $row['icon'],
                'is_default' => true,
                'position' => $i,
                'parent_id' => $parentId,
                'depth' => $depth,
                'public_id' => InventoryPublicId::make(),
                'archived_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /** @return list<array{key:string,note:string}> */
    private static function attachExisting(int $familyId, InventoryWarehouse $warehouse): array
    {
        $exceptions = [];
        // Parents first: PostgreSQL rejects a child warehouse_id while its parent still has none.
        $locations = DB::table('inventory_locations')->where('family_id', $familyId)->orderBy('depth')->orderBy('id')->get();
        foreach ($locations as $location) {
            if ($location->warehouse_id && (int) $location->warehouse_id !== (int) $warehouse->id) {
                $exceptions[] = ['key' => (string) $location->key, 'note' => 'location already had a warehouse; left unchanged'];

                continue;
            }
            DB::table('inventory_locations')->where('id', $location->id)->update(['warehouse_id' => $warehouse->id]);
        }

        return $exceptions;
    }

    /** @return list<array{key:string,note:string}> */
    private static function conservativeNest(int $familyId): array
    {
        $exceptions = [];
        $kitchen = DB::table('inventory_locations')->where('family_id', $familyId)->where('key', 'kitchen')->first();
        if (! $kitchen || $kitchen->parent_id || $kitchen->archived_at) {
            if ($kitchen && ($kitchen->parent_id || $kitchen->archived_at)) {
                $exceptions[] = ['key' => 'kitchen', 'note' => 'kitchen is not an active root; fridge/freezer/pantry were left in place'];
            }

            return $exceptions;
        }
        foreach (['fridge', 'freezer', 'pantry'] as $key) {
            $row = DB::table('inventory_locations')->where('family_id', $familyId)->where('key', $key)->first();
            if (! $row) {
                continue;
            }
            if ($row->parent_id || $row->archived_at) {
                $exceptions[] = ['key' => $key, 'note' => 'original identity is not an active root; structure preserved'];

                continue;
            }
            $maxChildDepth = (int) DB::table('inventory_locations')->where('family_id', $familyId)->where('parent_id', $row->id)->max('depth');
            $would = 2;
            if ($maxChildDepth > 0) {
                $would = 2 + ($maxChildDepth - (int) $row->depth);
            }
            $grand = DB::table('inventory_locations')->where('family_id', $familyId)->whereIn('parent_id', function ($q) use ($row) {
                $q->select('id')->from('inventory_locations')->where('parent_id', $row->id);
            })->exists();
            if ($grand || $would > 3) {
                $exceptions[] = ['key' => $key, 'note' => 'nesting would exceed depth 3; structure preserved'];

                continue;
            }
            DB::table('inventory_locations')->where('id', $row->id)->update(['parent_id' => $kitchen->id, 'depth' => 2]);
            DB::table('inventory_locations')->where('parent_id', $row->id)->update(['depth' => 3]);
        }

        return $exceptions;
    }

    private static function snapshotMovementWarehouses(int $familyId): void
    {
        if (! Schema::hasColumn('inventory_movement_lines', 'warehouse_id')) {
            return;
        }
        $lines = DB::table('inventory_movement_lines')->where('family_id', $familyId)->whereNull('warehouse_id')->get(['id', 'location_id']);
        InventoryLedger::wipe(function () use ($lines) {
            foreach ($lines as $line) {
                $warehouseId = DB::table('inventory_locations')->where('id', $line->location_id)->value('warehouse_id');
                if ($warehouseId) {
                    DB::table('inventory_movement_lines')->where('id', $line->id)->update(['warehouse_id' => $warehouseId]);
                }
            }
        });
    }

    private static function snapshot(int $familyId): void
    {
        $locations = DB::table('inventory_locations')->where('family_id', $familyId)->orderBy('id')->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'parent_id' => $row->parent_id,
                'depth' => $row->depth,
                'warehouse_id' => $row->warehouse_id ?? null,
            ])->all();
        self::journal($familyId, 'snapshot', [
            'locations' => $locations,
            'seeded_location_ids' => [],
        ]);
    }

    private static function journal(int $familyId, string $action, array $payload): void
    {
        DB::table('inventory_warehouse_migration_journal')->insert([
            'family_id' => $familyId,
            'action' => $action,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private static function mark(int $familyId, string $status, array $exceptions = []): void
    {
        $existing = DB::table('inventory_warehouse_migrations')->where('family_id', $familyId)->first();
        $payload = [
            'version' => self::VERSION,
            'status' => $status,
            'exceptions' => $exceptions === [] ? null : json_encode($exceptions, JSON_THROW_ON_ERROR),
            'completed_at' => $status === 'completed' ? now() : null,
            'updated_at' => now(),
        ];
        if ($existing) {
            DB::table('inventory_warehouse_migrations')->where('id', $existing->id)->update($payload);
        } else {
            DB::table('inventory_warehouse_migrations')->insert($payload + [
                'family_id' => $familyId,
                'created_at' => now(),
            ]);
        }
    }

    private static function migrationCompleted(int $familyId): bool
    {
        return DB::table('inventory_warehouse_migrations')
            ->where('family_id', $familyId)
            ->where('status', 'completed')
            ->exists();
    }
}
