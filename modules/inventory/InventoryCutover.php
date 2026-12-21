<?php

namespace Modules\Inventory;

use App\Support\Tenancy\FamilyClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Atomic cutover from the live legacy inventory_items state. Opening records are written once.
 * Unknown stock stays uncounted. Known zero gets a zero balance and an opening header with no lines.
 */
final class InventoryCutover
{
    public static function run(): void
    {
        if (! Schema::hasTable('inventory_balances') || ! Schema::hasTable('inventory_items')) {
            return;
        }

        CatalogBackfill::run();

        DB::transaction(function () {
            $items = DB::table('inventory_items')->orderBy('id')->get();
            foreach ($items as $item) {
                self::openItemRow($item);
            }
        });
    }

    public static function ensureOpened(InventoryItem $item): void
    {
        if (! InventoryProjection::ready() || InventoryProjection::$writing) {
            return;
        }
        $row = DB::table('inventory_items')->where('id', $item->id)->first();
        if ($row) {
            self::openItemRow($row);
        }
    }

    public static function openItemRow(object $item): void
    {
        CatalogBackfill::productFromLegacyRow($item);
        $product = DB::table('inventory_products')->where('legacy_item_id', $item->id)->first();
        if (! $product) {
            return;
        }
        if (self::alreadyOpened((int) $product->id, (int) $item->family_id)) {
            return;
        }

        DB::transaction(function () use ($item, $product) {
            $locked = DB::table('inventory_products')->where('id', $product->id)->lockForUpdate()->first();
            if (! $locked || self::alreadyOpened((int) $product->id, (int) $item->family_id)) {
                return;
            }

            $familyId = (int) $item->family_id;
            InventoryUnit::ensureDefaults($familyId);
            InventoryLocation::ensureDefaults($familyId);

            $raw = $item->quantity;
            if ($raw === null || $raw === '') {
                DB::table('inventory_products')->where('id', $product->id)->update([
                    'stock_state' => 'uncounted',
                    'updated_at' => now(),
                ]);
                DB::table('inventory_items')->where('id', $item->id)->update([
                    'quantity_exact' => null,
                    'updated_at' => now(),
                ]);

                return;
            }

            $qty = ExactQty::fromDb($raw) ?? '0';
            $locationId = self::locationId($familyId, $item->location ?? null);
            $today = FamilyClock::today($familyId);
            $expires = $item->expires_at ? substr((string) $item->expires_at, 0, 10) : null;

            $batchId = $expires
                ? DB::table('inventory_batches')->insertGetId([
                    'family_id' => $familyId,
                    'product_id' => $product->id,
                    'kind' => 'dated',
                    'expires_on' => $expires,
                    'received_on' => $today,
                    'lot_code' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ])
                : self::undatedBatchId($familyId, (int) $product->id, $today);

            // Counted products always keep the single undated batch, even when opening stock is dated.
            self::undatedBatchId($familyId, (int) $product->id, $today);

            DB::table('inventory_balances')->insert([
                'family_id' => $familyId,
                'product_id' => $product->id,
                'location_id' => $locationId,
                'batch_id' => $batchId,
                'quantity' => $qty,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $payload = [
                'type' => 'opening',
                'product_id' => (int) $product->id,
                'quantity' => $qty,
                'location_id' => $locationId,
                'batch_id' => $batchId,
            ];
            $movementId = DB::table('inventory_movements')->insertGetId([
                'family_id' => $familyId,
                'product_id' => $product->id,
                'type' => 'opening',
                'idempotency_key' => 'opening:'.$product->id,
                'payload_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
                'user_id' => $item->created_by ?? null,
                'note' => ExactQty::isZero($qty) ? 'zero-state opening' : 'opening',
                'result' => json_encode(['quantity' => $qty, 'zero' => ExactQty::isZero($qty)]),
                'created_at' => now(),
            ]);

            if (! ExactQty::isZero($qty)) {
                $line = [
                    'family_id' => $familyId,
                    'movement_id' => $movementId,
                    'product_id' => $product->id,
                    'location_id' => $locationId,
                    'batch_id' => $batchId,
                    'delta' => $qty,
                    'ordinal' => 1,
                ];
                if (Schema::hasColumn('inventory_movement_lines', 'warehouse_id')) {
                    $line['warehouse_id'] = DB::table('inventory_locations')->where('id', $locationId)->value('warehouse_id');
                }
                DB::table('inventory_movement_lines')->insert($line);
            }

            $unitKey = DB::table('inventory_units')->where('id', $product->stock_unit_id)->value('key');
            $fractional = in_array($unitKey, InventoryUnit::COUNT_KEYS, true) && ExactQty::fractionalCount($qty);
            DB::table('inventory_products')->where('id', $product->id)->update([
                'stock_state' => 'counted',
                'legacy_fractional_count' => $fractional || (bool) $product->legacy_fractional_count,
                'units_locked_at' => now(),
                'updated_at' => now(),
            ]);

            $legacy = ExactQty::fitsLegacyProjection($qty) ? $qty : null;
            DB::table('inventory_items')->where('id', $item->id)->update([
                'quantity' => $legacy,
                'quantity_exact' => $qty,
                'updated_at' => now(),
            ]);
        });
    }

    private static function alreadyOpened(int $productId, int $familyId): bool
    {
        if (DB::table('inventory_movements')->where('product_id', $productId)->exists()) {
            return true;
        }
        if (DB::table('inventory_balances')->where('product_id', $productId)->exists()) {
            return true;
        }
        $product = DB::table('inventory_products')->where('id', $productId)->first();
        $item = DB::table('inventory_items')->where('id', $product->legacy_item_id ?? 0)->first();

        // Unknown stock: uncounted, no balances, no opening header.
        return $product
            && $product->stock_state === 'uncounted'
            && $item
            && $item->quantity === null
            && ($item->quantity_exact ?? null) === null
            && Schema::hasColumn('inventory_items', 'quantity_exact');
    }

    public static function undatedBatchId(int $familyId, int $productId, ?string $receivedOn = null): int
    {
        $existing = DB::table('inventory_batches')->where('product_id', $productId)->where('kind', 'undated')->value('id');
        if ($existing) {
            return (int) $existing;
        }

        try {
            return (int) DB::transaction(function () use ($familyId, $productId, $receivedOn) {
                $again = DB::table('inventory_batches')->where('product_id', $productId)->where('kind', 'undated')->lockForUpdate()->value('id');
                if ($again) {
                    return (int) $again;
                }

                return (int) DB::table('inventory_batches')->insertGetId([
                    'family_id' => $familyId,
                    'product_id' => $productId,
                    'kind' => 'undated',
                    'expires_on' => null,
                    'received_on' => $receivedOn ?? FamilyClock::today($familyId),
                    'lot_code' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (\Throwable $e) {
            $retry = DB::table('inventory_batches')->where('product_id', $productId)->where('kind', 'undated')->value('id');
            if ($retry) {
                return (int) $retry;
            }
            throw $e;
        }
    }

    private static function locationId(int $familyId, ?string $key): int
    {
        if ($key) {
            $id = DB::table('inventory_locations')->where('family_id', $familyId)->where('key', $key)->value('id');
            if ($id) {
                return (int) $id;
            }
        }
        InventoryLocation::ensureDefaults($familyId);
        $other = DB::table('inventory_locations')->where('family_id', $familyId)->where('key', 'other')->value('id');
        if ($other) {
            return (int) $other;
        }

        return (int) DB::table('inventory_locations')->where('family_id', $familyId)->orderBy('id')->value('id');
    }
}
