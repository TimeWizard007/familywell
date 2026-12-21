<?php

namespace Modules\Inventory;

use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class InventoryLocationTree
{
    public const MAX_DEPTH = 3;

    public static function prepareCreate(InventoryLocation $location, ?int $parentId): void
    {
        $location->public_id ??= InventoryPublicId::make();
        if ($parentId === null) {
            $location->parent_id = null;
            $location->depth = 1;

            return;
        }
        $parent = self::parentOrFail($parentId, (int) $location->family_id);
        if ($location->warehouse_id && (int) $parent->warehouse_id !== (int) $location->warehouse_id) {
            throw ValidationException::withMessages(['parent_id' => Translations::get('inventory.location_warehouse_mismatch')]);
        }
        $location->warehouse_id = $parent->warehouse_id ?: $location->warehouse_id;
        $location->parent_id = $parent->id;
        $location->depth = $parent->depth + 1;
        if ($location->depth > self::MAX_DEPTH) {
            throw ValidationException::withMessages(['parent_id' => Translations::get('inventory.location_depth')]);
        }
    }

    public static function reparent(InventoryLocation $location, ?int $parentId): void
    {
        $familyId = (int) $location->family_id;
        $newDepth = 1;
        if ($parentId !== null) {
            if ($parentId === (int) $location->id) {
                throw ValidationException::withMessages(['parent_id' => Translations::get('inventory.location_cycle')]);
            }
            $parent = self::parentOrFail($parentId, $familyId);
            if (self::isDescendant($parent, $location)) {
                throw ValidationException::withMessages(['parent_id' => Translations::get('inventory.location_cycle')]);
            }
            if ((int) $parent->warehouse_id !== (int) $location->warehouse_id) {
                throw ValidationException::withMessages(['parent_id' => Translations::get('inventory.location_cross_warehouse')]);
            }
            $newDepth = $parent->depth + 1;
        }

        $subtree = self::subtree($location);
        $delta = $newDepth - (int) $location->depth;
        foreach ($subtree as $node) {
            $depth = (int) $node->depth + $delta;
            if ($depth < 1 || $depth > self::MAX_DEPTH) {
                throw ValidationException::withMessages(['parent_id' => Translations::get('inventory.location_depth')]);
            }
        }

        $location->parent_id = $parentId;
        $location->depth = $newDepth;
        $location->save();

        foreach ($subtree as $node) {
            if ((int) $node->id === (int) $location->id) {
                continue;
            }
            $node->depth = (int) $node->depth + $delta;
            $node->save();
        }
    }

    public static function assertCanArchive(InventoryLocation $location): void
    {
        $activeChildren = InventoryLocation::query()
            ->where('parent_id', $location->id)
            ->whereNull('archived_at')
            ->count();
        if ($activeChildren > 0) {
            throw ValidationException::withMessages(['location' => Translations::get('inventory.location_has_children')]);
        }
        if (Schema::hasTable('inventory_balances')
            && DB::table('inventory_balances')->where('location_id', $location->id)->where('quantity', '>', 0)->exists()) {
            throw ValidationException::withMessages(['location' => Translations::get('inventory.location_has_stock')]);
        }
        if (InventoryAssets::locationHasPossessed((int) $location->id)) {
            throw ValidationException::withMessages(['location' => Translations::get('inventory.location_has_assets')]);
        }
    }

    public static function assertCanDelete(InventoryLocation $location): void
    {
        if (InventoryLocation::query()->where('parent_id', $location->id)->exists()) {
            throw ValidationException::withMessages(['location' => Translations::get('inventory.location_has_children')]);
        }
        $items = InventoryItem::where('location', $location->key)->count();
        if ($items > 0) {
            throw ValidationException::withMessages(['location' => Translations::choice('inventory.location_in_use_n', $items)]);
        }
        if (InventoryProduct::withTrashed()->where('default_location_id', $location->id)->exists()) {
            throw ValidationException::withMessages(['location' => Translations::get('inventory.location_in_use')]);
        }
        if (Schema::hasTable('inventory_balances')
            && DB::table('inventory_balances')->where('location_id', $location->id)->exists()) {
            throw ValidationException::withMessages(['location' => Translations::get('inventory.location_in_use')]);
        }
    }

    /** @return list<InventoryLocation> */
    public static function subtree(InventoryLocation $location): array
    {
        $all = InventoryLocation::query()->get();
        $byParent = $all->groupBy(fn (InventoryLocation $l) => (string) ($l->parent_id ?? 'root'));
        $out = [];
        $walk = function (InventoryLocation $node) use (&$walk, &$out, $byParent): void {
            $out[] = $node;
            foreach ($byParent->get((string) $node->id, collect()) as $child) {
                $walk($child);
            }
        };
        $walk($location);

        return $out;
    }

    private static function parentOrFail(int $parentId, int $familyId): InventoryLocation
    {
        $parent = InventoryLocation::query()->where('id', $parentId)->first();
        if (! $parent || (int) $parent->family_id !== $familyId) {
            throw ValidationException::withMessages(['parent_id' => Translations::get('inventory.location_parent_invalid')]);
        }
        if ($parent->archived_at) {
            throw ValidationException::withMessages(['parent_id' => Translations::get('inventory.location_parent_archived')]);
        }

        return $parent;
    }

    private static function isDescendant(InventoryLocation $candidate, InventoryLocation $ancestor): bool
    {
        $walk = $candidate;
        $guard = 0;
        while ($walk) {
            if ((int) $walk->id === (int) $ancestor->id) {
                return true;
            }
            if (! $walk->parent_id || $guard++ > 4) {
                return false;
            }
            $walk = InventoryLocation::query()->find($walk->parent_id);
        }

        return false;
    }
}
