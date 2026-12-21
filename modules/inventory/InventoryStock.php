<?php

namespace Modules\Inventory;

use App\Events\InventoryChanged;
use App\Support\Realtime;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sole authoritative stock mutation service after P2 cutover.
 *
 * Lock order: shopping item (linked buy) → occurrence → warehouse ids ascending → product →
 * asset ids ascending → locations by id → undated batch under the product lock → batches by id → balances by id.
 * One transaction per operation. InventoryChanged is broadcast only after commit; broadcast
 * failure does not roll back.
 */
final class InventoryStock
{
    public static function onHand(InventoryProduct|InventoryItem|int $ref): ?string
    {
        $product = self::productFrom($ref);
        if (! $product || $product->stock_state !== 'counted') {
            return $product && $product->stock_state === 'uncounted' ? null : self::legacyFallback($ref);
        }
        $sum = '0';
        foreach (DB::table('inventory_balances')->where('product_id', $product->id)->pluck('quantity') as $qty) {
            $sum = ExactQty::add($sum, ExactQty::fromDb($qty) ?? '0');
        }

        return $sum;
    }

    public static function usable(InventoryProduct $product): ?string
    {
        if ($product->stock_state !== 'counted') {
            return null;
        }
        $today = FamilyClock::today((int) $product->family_id);
        $sum = '0';
        $rows = DB::table('inventory_balances as b')
            ->join('inventory_batches as t', 't.id', '=', 'b.batch_id')
            ->where('b.product_id', $product->id)
            ->get(['b.quantity', 't.kind', 't.expires_on']);
        foreach ($rows as $row) {
            if ($row->kind === 'dated' && $row->expires_on && substr((string) $row->expires_on, 0, 10) < $today) {
                continue;
            }
            $sum = ExactQty::add($sum, ExactQty::fromDb($row->quantity) ?? '0');
        }

        return $sum;
    }

    public static function expiredQuantity(InventoryProduct $product): string
    {
        if ($product->stock_state !== 'counted') {
            return '0';
        }
        $today = FamilyClock::today((int) $product->family_id);
        $sum = '0';
        $rows = DB::table('inventory_balances as b')
            ->join('inventory_batches as t', 't.id', '=', 'b.batch_id')
            ->where('b.product_id', $product->id)
            ->where('t.kind', 'dated')
            ->whereNotNull('t.expires_on')
            ->get(['b.quantity', 't.expires_on']);
        foreach ($rows as $row) {
            if (substr((string) $row->expires_on, 0, 10) < $today) {
                $sum = ExactQty::add($sum, ExactQty::fromDb($row->quantity) ?? '0');
            }
        }

        return $sum;
    }

    public static function earliestExpiry(InventoryProduct $product): ?string
    {
        $dates = DB::table('inventory_balances as b')
            ->join('inventory_batches as t', 't.id', '=', 'b.batch_id')
            ->where('b.product_id', $product->id)
            ->where('b.quantity', '>', 0)
            ->whereNotNull('t.expires_on')
            ->orderBy('t.expires_on')
            ->pluck('t.expires_on');

        return $dates->isEmpty() ? null : substr((string) $dates->first(), 0, 10);
    }

    public static function projectionLocationKey(InventoryProduct $product): ?string
    {
        $locations = DB::table('inventory_balances')
            ->where('product_id', $product->id)
            ->where('quantity', '>', 0)
            ->distinct()
            ->pluck('location_id');
        if ($locations->count() === 1) {
            return DB::table('inventory_locations')->where('id', $locations->first())->value('key');
        }
        if ($product->default_location_id) {
            return DB::table('inventory_locations')->where('id', $product->default_location_id)->value('key');
        }

        return null;
    }

    /** @return array<string, mixed> */
    public static function snapshot(InventoryProduct $product): array
    {
        $product->loadMissing('stockUnit');
        $today = FamilyClock::today((int) $product->family_id);
        $balances = InventoryBalance::query()->with(['location', 'batch'])->where('product_id', $product->id)->orderBy('id')->get();

        return [
            'stockState' => $product->stock_state,
            'onHand' => self::onHand($product),
            'usable' => self::usable($product),
            'expired' => self::expiredQuantity($product),
            'legacyFractionalCount' => (bool) $product->legacy_fractional_count,
            'balances' => $balances->map(function (InventoryBalance $b) use ($today) {
                $expires = optional($b->batch?->expires_on)->toDateString();

                return [
                    'id' => $b->id,
                    'locationId' => $b->location_id,
                    'location' => $b->location?->name,
                    'locationKey' => $b->location?->key,
                    'batchId' => $b->batch_id,
                    'kind' => $b->batch?->kind,
                    'expiresOn' => $expires,
                    'receivedOn' => optional($b->batch?->received_on)->toDateString(),
                    'lotCode' => $b->batch?->lot_code,
                    'quantity' => ExactQty::fromDb($b->quantity) ?? '0',
                    'expired' => $expires !== null && $expires < $today,
                ];
            })->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function operate(InventoryProduct $product, string $type, array $input, ?int $userId): array
    {
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        if ($key === '') {
            throw ValidationException::withMessages(['idempotency_key' => Translations::get('inventory.idempotency_required')]);
        }
        $canonical = self::canonicalize($type, $product->id, $input);
        $hash = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));

        try {
            $result = DB::transaction(function () use ($product, $type, $input, $userId, $key, $hash) {
                // Lock order: shopping item → occurrence → warehouses → product → assets → locations → batches → balances.
                if ($type === 'reverse') {
                    $receipt = DB::table('inventory_receipts')->where('movement_id', (int) ($input['movement_id'] ?? 0))->first();
                    if ($receipt) {
                        $occurrence = DB::table('inventory_shopping_occurrences')->where('id', $receipt->occurrence_id)->first();
                        if ($occurrence) {
                            DB::table('shopping_items')->where('id', $occurrence->shopping_item_id)->lockForUpdate()->first();
                            DB::table('inventory_shopping_occurrences')->where('id', $occurrence->id)->lockForUpdate()->first();
                        }
                    }
                }
                if (! empty($input['shopping_item_id'])) {
                    DB::table('shopping_items')->where('id', (int) $input['shopping_item_id'])->lockForUpdate()->first();
                }
                if (! empty($input['occurrence_id'])) {
                    DB::table('inventory_shopping_occurrences')->where('id', (int) $input['occurrence_id'])->lockForUpdate()->first();
                }
                self::lockWarehousesFor($product, $type, $input);
                self::lockProduct($product->id);
                self::lockAssetsFor($product, $type, $input);
                $existing = self::existingIdempotent($product, $key, $hash);
                if ($existing !== null) {
                    return $existing;
                }

                $product->refresh();
                if ($product->trashed()) {
                    throw ValidationException::withMessages(['product' => Translations::get('inventory.product_trashed')]);
                }
                InventoryAssets::assertGenericAllowed($product, $type);
                if (InventoryAssets::authorized() && $type !== 'reverse' && ! InventoryTracking::isAsset($product)) {
                    throw ValidationException::withMessages(['product' => Translations::get('inventory.asset_product_required')]);
                }
                if (InventoryTracking::isAsset($product) && in_array($type, ['receipt', 'consume', 'waste', 'transfer'], true)) {
                    InventoryAssets::assertReceiptShape($product, $type === 'receipt' ? $input : ['quantity' => $input['quantity'] ?? '0']);
                }

                return match ($type) {
                    'receipt' => self::receipt($product, $input, $userId, $key, $hash),
                    'consume' => self::consume($product, $input, $userId, $key, $hash, false),
                    'waste' => self::consume($product, $input, $userId, $key, $hash, true),
                    'transfer' => self::transfer($product, $input, $userId, $key, $hash),
                    'correct', 'reconcile' => self::correct($product, $input, $userId, $key, $hash, $type),
                    'reverse' => self::reverse($product, $input, $userId, $key, $hash),
                    default => throw ValidationException::withMessages(['type' => 'Unknown stock operation.']),
                };
            });
        } catch (\Throwable $e) {
            $replay = DB::transaction(fn () => self::existingIdempotent($product, $key, $hash));
            if ($replay !== null) {
                $result = $replay;
            } else {
                throw $e;
            }
        }

        $familyId = (int) ($product->family_id ?: CurrentFamily::id());
        DB::afterCommit(fn () => Realtime::broadcast(new InventoryChanged($familyId)));

        return $result;
    }

    /** @return list<array<string, mixed>> */
    public static function fefoPreview(InventoryProduct $product, string $quantity, ?int $locationId, bool $useExpired, ?array $explicit = null): array
    {
        $scale = (int) ($product->stockUnit?->scale ?? 6);
        $need = ExactQty::parseStock($quantity, $scale, (bool) $product->legacy_fractional_count);
        if ($explicit) {
            return self::explicitAllocation($product, $need, $explicit, $useExpired);
        }

        return self::allocateFefo($product, $need, $locationId, $useExpired);
    }

    public static function setAbsolute(InventoryItem $item, mixed $after, ?int $userId, string $type = 'correct'): void
    {
        InventoryCutover::ensureOpened($item);
        $product = self::requireProduct($item);
        if ($after === null) {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.unknown_after_count')]);
        }
        $qty = ExactQty::fromInput($after);
        self::operate($product, $type === 'reconcile' ? 'reconcile' : 'correct', [
            'quantity' => $qty,
            'idempotency_key' => 'legacy-set:'.$item->id.':'.bin2hex(random_bytes(8)),
        ], $userId);
        $item->refresh();
    }

    public static function initializeCreated(InventoryItem $item, ?int $userId): void
    {
        InventoryCutover::ensureOpened($item);
        unset($userId);
    }

    public static function topUpToTarget(InventoryItem $item, ?int $userId): void
    {
        InventoryCutover::ensureOpened($item);
        $product = self::requireProduct($item);
        $target = self::replenishTarget($item, $product);
        $before = self::onHand($product);
        if ($before !== null && ExactQty::compare($before, $target) >= 0) {
            return;
        }
        $need = $before === null ? $target : ExactQty::sub($target, $before);
        if (ExactQty::isNegative($need) || ExactQty::isZero($need)) {
            return;
        }
        $locationId = self::defaultLocationId($product, $item);
        self::operate($product, 'receipt', [
            'quantity' => $need,
            'location_id' => $locationId,
            'idempotency_key' => 'replenish:'.$item->id.':'.($item->shopping_item_id ?? 'x').':'.bin2hex(random_bytes(6)),
            'note' => 'linked purchase top-up',
        ], $userId);
    }

    public static function replenishTarget(InventoryItem $item, ?InventoryProduct $product = null): string
    {
        $product ??= self::productFrom($item);
        $target = $product?->target_quantity ?? ($item->getRawOriginal('target_quantity') !== null ? ExactQty::fromDb($item->getRawOriginal('target_quantity')) : null);
        if ($target !== null && ExactQty::compare($target, '0') === 1) {
            return ExactQty::trimScale($target, 6);
        }
        $min = ExactQty::fromDb($product?->min_quantity ?? $item->getRawOriginal('min_quantity')) ?? '0';
        if (ExactQty::compare($min, '0') === 1) {
            return ExactQty::add($min, $min);
        }
        $onHand = $product ? (self::onHand($product) ?? '0') : '0';

        return ExactQty::compare($onHand, '1') === 1 ? $onHand : '1';
    }

    /** @return array<string, mixed> */
    public static function reconstruct(InventoryProduct $product): array
    {
        $fromLedger = [];
        $lines = DB::table('inventory_movement_lines')->where('product_id', $product->id)->orderBy('id')->get();
        foreach ($lines as $line) {
            $key = $line->location_id.':'.$line->batch_id;
            $fromLedger[$key] = ExactQty::sub($fromLedger[$key] ?? '0', '0');
            $delta = (string) $line->delta;
            $fromLedger[$key] = str_starts_with($delta, '-')
                ? ExactQty::sub($fromLedger[$key], ExactQty::abs($delta))
                : ExactQty::add($fromLedger[$key], ExactQty::normalize($delta));
        }
        $fromBalances = [];
        foreach (DB::table('inventory_balances')->where('product_id', $product->id)->get() as $row) {
            $fromBalances[$row->location_id.':'.$row->batch_id] = ExactQty::fromDb($row->quantity) ?? '0';
        }
        ksort($fromLedger);
        ksort($fromBalances);

        return ['ledger' => $fromLedger, 'balances' => $fromBalances, 'match' => $fromLedger == $fromBalances || self::zeroBalancesMatch($fromLedger, $fromBalances)];
    }

    private static function receipt(InventoryProduct $product, array $input, ?int $userId, string $key, string $hash): array
    {
        self::assertMutable($product);
        $rawLines = is_array($input['lines'] ?? null) && $input['lines'] !== []
            ? $input['lines']
            : [[
                'location_id' => $input['location_id'] ?? $product->default_location_id,
                'quantity' => $input['quantity'] ?? '',
                'expires_on' => $input['expires_on'] ?? null,
                'lot_code' => $input['lot_code'] ?? null,
                'batch_id' => $input['batch_id'] ?? null,
                'package_id' => $input['package_id'] ?? null,
                'packages' => $input['packages'] ?? null,
            ]];
        $prepared = [];
        $locationIds = [];
        foreach ($rawLines as $row) {
            $locationId = self::requireLocation($product, (int) ($row['location_id'] ?? $product->default_location_id));
            $qty = self::incomingQuantity($product, array_merge($input, $row), false);
            $prepared[] = ['location_id' => $locationId, 'quantity' => $qty, 'input' => array_merge($input, $row)];
            $locationIds[] = $locationId;
        }
        self::lockProduct($product->id);
        $batchIds = [];
        $movementLines = [];
        foreach ($prepared as $row) {
            $batchId = self::receiptBatch($product, $row['input']);
            $batchIds[] = $batchId;
            $movementLines[] = ['location_id' => $row['location_id'], 'batch_id' => $batchId, 'delta' => $row['quantity'], 'quantity' => $row['quantity']];
        }
        self::lockGraph($product->id, $locationIds, $batchIds);
        foreach ($movementLines as $line) {
            self::applyDelta($product, (int) $line['location_id'], (int) $line['batch_id'], $line['delta']);
        }
        $packageId = ! empty($input['package_id']) ? (int) $input['package_id'] : null;
        $conversion = null;
        if ($packageId) {
            $conversion = ExactQty::fromDb(InventoryProductPackage::query()->where('id', $packageId)->value('stock_quantity'));
        }
        self::lockUnits($product, $packageId);
        $product->stock_state = 'counted';
        $product->save();

        return self::commitMovement($product, 'receipt', $key, $hash, $userId, $input['note'] ?? null, array_map(
            fn ($line) => ['location_id' => $line['location_id'], 'batch_id' => $line['batch_id'], 'delta' => $line['delta']],
            $movementLines,
        ), null, $packageId, $conversion);
    }

    private static function consume(InventoryProduct $product, array $input, ?int $userId, string $key, string $hash, bool $waste): array
    {
        self::assertCounted($product);
        if ($waste && trim((string) ($input['reason'] ?? $input['note'] ?? '')) === '') {
            throw ValidationException::withMessages(['reason' => Translations::get('inventory.waste_reason_required')]);
        }
        $scale = (int) ($product->stockUnit?->scale ?? 6);
        $need = ExactQty::parseStock(ExactQty::fromInput($input['quantity'] ?? ''), $scale, (bool) $product->legacy_fractional_count);
        $useExpired = $waste || (bool) ($input['use_expired'] ?? false);
        if (! $waste && self::selectionTouchesExpired($product, $input) && ! $useExpired) {
            throw ValidationException::withMessages(['use_expired' => Translations::get('inventory.expired_confirm')]);
        }
        $locationId = isset($input['location_id']) ? (int) $input['location_id'] : null;
        $explicit = $input['batches'] ?? null;
        $preview = $explicit
            ? self::explicitAllocation($product, $need, $explicit, $useExpired)
            : self::allocateFefo($product, $need, $locationId, $useExpired);
        if (! empty($input['allocation_hash']) && $input['allocation_hash'] !== self::allocationHash($preview)) {
            throw new InventoryConflictException(Translations::get('inventory.allocation_conflict'), [
                'allocation' => $preview,
                'allocationHash' => self::allocationHash($preview),
            ]);
        }
        $locationIds = array_values(array_unique(array_map(fn ($l) => (int) $l['locationId'], $preview)));
        $batchIds = array_values(array_unique(array_map(fn ($l) => (int) $l['batchId'], $preview)));
        self::lockGraph($product->id, $locationIds, $batchIds);
        $fresh = $explicit
            ? self::explicitAllocation($product, $need, $explicit, $useExpired)
            : self::allocateFefo($product, $need, $locationId, $useExpired);
        if (self::allocationHash($fresh) !== self::allocationHash($preview)) {
            throw new InventoryConflictException(Translations::get('inventory.allocation_conflict'), [
                'allocation' => $fresh,
                'allocationHash' => self::allocationHash($fresh),
            ]);
        }
        $lines = [];
        foreach ($fresh as $row) {
            self::applyDelta($product, (int) $row['locationId'], (int) $row['batchId'], ExactQty::negate($row['quantity']));
            $lines[] = ['location_id' => $row['locationId'], 'batch_id' => $row['batchId'], 'delta' => ExactQty::negate($row['quantity'])];
        }

        return self::commitMovement($product, $waste ? 'waste' : 'consume', $key, $hash, $userId, $input['note'] ?? ($input['reason'] ?? null), $lines);
    }

    private static function transfer(InventoryProduct $product, array $input, ?int $userId, string $key, string $hash): array
    {
        self::assertCounted($product);
        $from = self::requireLocation($product, (int) $input['from_location_id']);
        $to = self::requireLocation($product, (int) $input['to_location_id']);
        if ($from === $to) {
            throw ValidationException::withMessages(['to_location_id' => Translations::get('inventory.transfer_same_location')]);
        }
        $scale = (int) ($product->stockUnit?->scale ?? 6);
        $qty = ExactQty::parseStock(ExactQty::fromInput($input['quantity'] ?? ''), $scale, (bool) $product->legacy_fractional_count);
        $batchId = (int) ($input['batch_id'] ?? 0);
        $batch = InventoryBatch::query()->where('product_id', $product->id)->where('id', $batchId)->first();
        if (! $batch) {
            throw ValidationException::withMessages(['batch_id' => Translations::get('inventory.batch_required')]);
        }
        self::lockGraph($product->id, [$from, $to], [$batchId]);
        self::applyDelta($product, $from, $batchId, ExactQty::negate($qty));
        self::applyDelta($product, $to, $batchId, $qty);

        return self::commitMovement($product, 'transfer', $key, $hash, $userId, $input['note'] ?? null, [
            ['location_id' => $from, 'batch_id' => $batchId, 'delta' => ExactQty::negate($qty)],
            ['location_id' => $to, 'batch_id' => $batchId, 'delta' => $qty],
        ]);
    }

    private static function correct(InventoryProduct $product, array $input, ?int $userId, string $key, string $hash, string $type): array
    {
        self::assertMutable($product);
        $scale = (int) ($product->stockUnit?->scale ?? 6);
        $allowFractional = (bool) $product->legacy_fractional_count
            || ($current = self::onHand($product)) !== null && ExactQty::fractionalCount($current);
        $target = ExactQty::parseStock(ExactQty::fromInput($input['quantity'] ?? ''), $scale, $allowFractional || $scale > 0);
        $current = self::onHand($product);
        if ($current !== null && ExactQty::compare($current, $target) === 0) {
            return ['noop' => true, 'quantity' => $current, 'movementId' => null];
        }
        $locationId = self::requireLocation($product, isset($input['location_id']) ? (int) $input['location_id'] : self::defaultLocationId($product));
        $today = FamilyClock::today((int) $product->family_id);
        if ($current === null || ExactQty::compare($target, $current ?? '0') === 1) {
            $delta = $current === null ? $target : ExactQty::sub($target, $current);
            $batchId = isset($input['batch_id']) ? (int) $input['batch_id'] : InventoryCutover::undatedBatchId((int) $product->family_id, (int) $product->id, $today);
            self::lockGraph($product->id, [$locationId], [$batchId]);
            self::applyDelta($product, $locationId, $batchId, $delta);
            $product->stock_state = 'counted';
            $product->save();
            self::lockUnits($product, null);

            return self::commitMovement($product, $type, $key, $hash, $userId, $input['note'] ?? null, [
                ['location_id' => $locationId, 'batch_id' => $batchId, 'delta' => $delta],
            ]);
        }

        $need = ExactQty::sub($current, $target);
        $preview = self::allocateFefo($product, $need, isset($input['location_id']) ? $locationId : null, true);
        $locationIds = array_values(array_unique(array_map(fn ($l) => (int) $l['locationId'], $preview)));
        $batchIds = array_values(array_unique(array_map(fn ($l) => (int) $l['batchId'], $preview)));
        self::lockGraph($product->id, $locationIds, $batchIds);
        $fresh = self::allocateFefo($product, $need, isset($input['location_id']) ? $locationId : null, true);
        $lines = [];
        foreach ($fresh as $row) {
            self::applyDelta($product, (int) $row['locationId'], (int) $row['batchId'], ExactQty::negate($row['quantity']));
            $lines[] = ['location_id' => $row['locationId'], 'batch_id' => $row['batchId'], 'delta' => ExactQty::negate($row['quantity'])];
        }
        self::lockUnits($product, null);

        return self::commitMovement($product, $type, $key, $hash, $userId, $input['note'] ?? null, $lines);
    }

    private static function reverse(InventoryProduct $product, array $input, ?int $userId, string $key, string $hash): array
    {
        $original = InventoryMovement::query()->where('product_id', $product->id)->where('id', (int) ($input['movement_id'] ?? 0))->first();
        if (! $original) {
            throw ValidationException::withMessages(['movement_id' => Translations::get('inventory.movement_missing')]);
        }
        if ($original->type === 'opening') {
            throw ValidationException::withMessages(['movement_id' => Translations::get('inventory.cannot_reverse_opening')]);
        }
        if ($original->type === 'reverse') {
            throw ValidationException::withMessages(['movement_id' => Translations::get('inventory.cannot_reverse_reversal')]);
        }
        if (InventoryMovement::query()->where('reverses_id', $original->id)->exists()) {
            throw ValidationException::withMessages(['movement_id' => Translations::get('inventory.already_reversed')]);
        }
        $lines = $original->lines()->orderBy('ordinal')->get();
        $locationIds = $lines->pluck('location_id')->unique()->all();
        $batchIds = $lines->pluck('batch_id')->unique()->all();
        self::lockGraph($product->id, $locationIds, $batchIds);
        $inverse = [];
        foreach ($lines as $line) {
            $delta = ExactQty::negate((string) $line->delta);
            $balance = self::balanceQty($product->id, (int) $line->location_id, (int) $line->batch_id);
            $next = str_starts_with($delta, '-') ? ExactQty::sub($balance, ExactQty::abs($delta)) : ExactQty::add($balance, $delta);
            if (ExactQty::isNegative($next)) {
                throw ValidationException::withMessages(['movement_id' => Translations::get('inventory.reverse_blocked')]);
            }
            $inverse[] = ['location_id' => $line->location_id, 'batch_id' => $line->batch_id, 'delta' => $delta];
        }
        foreach ($inverse as $line) {
            self::applyDelta($product, (int) $line['location_id'], (int) $line['batch_id'], $line['delta']);
        }

        $result = self::commitMovement($product, 'reverse', $key, $hash, $userId, $input['note'] ?? null, $inverse, $original->id);
        InventoryReceipts::afterReverse((int) $original->id);
        InventoryAssets::afterReverse($product, $original, (int) $result['movementId']);

        return $result;
    }

    /** @param  list<array{location_id:int,batch_id:int,delta:string}>  $lines */
    private static function commitMovement(InventoryProduct $product, string $type, string $key, string $hash, ?int $userId, ?string $note, array $lines, ?int $reversesId = null, ?int $packageId = null, ?string $conversion = null): array
    {
        $movement = InventoryMovement::create([
            'family_id' => $product->family_id,
            'product_id' => $product->id,
            'type' => $type,
            'idempotency_key' => $key,
            'payload_hash' => $hash,
            'reverses_id' => $reversesId,
            'user_id' => $userId,
            'package_id' => $packageId,
            'conversion_quantity' => $conversion,
            'note' => $note,
            'created_at' => now(),
        ]);
        $ordinal = 1;
        foreach ($lines as $line) {
            if (ExactQty::isZero(ExactQty::abs($line['delta']))) {
                continue;
            }
            InventoryMovementLine::create([
                'family_id' => $product->family_id,
                'movement_id' => $movement->id,
                'product_id' => $product->id,
                'location_id' => $line['location_id'],
                'warehouse_id' => $line['warehouse_id'] ?? DB::table('inventory_locations')->where('id', $line['location_id'])->value('warehouse_id'),
                'batch_id' => $line['batch_id'],
                'delta' => $line['delta'],
                'ordinal' => $ordinal++,
            ]);
        }
        InventoryProjection::write($product->fresh());
        $fresh = $product->fresh();
        $result = [
            'movementId' => $movement->id,
            'type' => $type,
            'quantity' => self::onHand($fresh),
            'usable' => self::usable($fresh),
        ];
        $movement->forceFill(['result' => $result])->save();

        return $result;
    }

    private static function applyDelta(InventoryProduct $product, int $locationId, int $batchId, string $delta): void
    {
        $row = DB::table('inventory_balances')
            ->where('product_id', $product->id)
            ->where('location_id', $locationId)
            ->where('batch_id', $batchId)
            ->lockForUpdate()
            ->first();
        $current = $row ? (ExactQty::fromDb($row->quantity) ?? '0') : '0';
        $next = str_starts_with($delta, '-')
            ? ExactQty::sub($current, ExactQty::abs($delta))
            : ExactQty::add($current, ExactQty::normalize(ltrim($delta, '+')));
        if (ExactQty::isNegative($next)) {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.insufficient_stock')]);
        }
        ExactQty::assertFits(ExactQty::abs($next));
        if ($row) {
            DB::table('inventory_balances')->where('id', $row->id)->update(['quantity' => $next, 'updated_at' => now()]);
        } else {
            DB::table('inventory_balances')->insert([
                'family_id' => $product->family_id,
                'product_id' => $product->id,
                'location_id' => $locationId,
                'batch_id' => $batchId,
                'quantity' => $next,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $total = self::onHand($product->fresh()) ?? '0';
        ExactQty::assertFits($total);
    }

    /** @return list<array<string, mixed>> */
    private static function allocateFefo(InventoryProduct $product, string $need, ?int $locationId, bool $useExpired): array
    {
        $today = FamilyClock::today((int) $product->family_id);
        $rows = InventoryBalance::query()->with('batch')->where('product_id', $product->id)
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))
            ->get()
            ->filter(fn (InventoryBalance $b) => ExactQty::compare(ExactQty::fromDb($b->quantity) ?? '0', '0') === 1)
            ->sort(function (InventoryBalance $a, InventoryBalance $b) use ($today) {
                return self::fefoRank($a, $today) <=> self::fefoRank($b, $today);
            })
            ->values();

        $left = $need;
        $out = [];
        foreach ($rows as $row) {
            $expires = optional($row->batch?->expires_on)->toDateString();
            $expired = $expires !== null && $expires < $today;
            if ($expired && ! $useExpired) {
                continue;
            }
            if (ExactQty::isZero($left)) {
                break;
            }
            $have = ExactQty::fromDb($row->quantity) ?? '0';
            $take = ExactQty::compare($have, $left) === 1 ? $left : $have;
            $out[] = [
                'locationId' => $row->location_id,
                'batchId' => $row->batch_id,
                'quantity' => $take,
                'expiresOn' => $expires,
                'expired' => $expired,
            ];
            $left = ExactQty::sub($left, $take);
        }
        if (! ExactQty::isZero($left) && ! ExactQty::isNegative($left)) {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.insufficient_stock')]);
        }

        return $out;
    }

    /** @param  list<array<string, mixed>>  $explicit */
    private static function explicitAllocation(InventoryProduct $product, string $need, array $explicit, bool $useExpired): array
    {
        $today = FamilyClock::today((int) $product->family_id);
        $sum = '0';
        $out = [];
        foreach ($explicit as $row) {
            $batchId = (int) ($row['batch_id'] ?? $row['batchId'] ?? 0);
            $locationId = (int) ($row['location_id'] ?? $row['locationId'] ?? 0);
            $qty = ExactQty::normalize((string) ($row['quantity'] ?? '0'));
            $batch = InventoryBatch::query()->where('product_id', $product->id)->where('id', $batchId)->first();
            if (! $batch) {
                throw ValidationException::withMessages(['batches' => Translations::get('inventory.batch_required')]);
            }
            $expires = optional($batch->expires_on)->toDateString();
            if ($expires !== null && $expires < $today && ! $useExpired) {
                throw ValidationException::withMessages(['use_expired' => Translations::get('inventory.expired_confirm')]);
            }
            $have = self::balanceQty($product->id, $locationId, $batchId);
            if (ExactQty::compare($qty, $have) === 1) {
                throw ValidationException::withMessages(['quantity' => Translations::get('inventory.insufficient_stock')]);
            }
            $sum = ExactQty::add($sum, $qty);
            $out[] = ['locationId' => $locationId, 'batchId' => $batchId, 'quantity' => $qty, 'expiresOn' => $expires, 'expired' => $expires !== null && $expires < $today];
        }
        if (ExactQty::compare($sum, $need) !== 0) {
            throw ValidationException::withMessages(['batches' => Translations::get('inventory.allocation_mismatch')]);
        }

        return $out;
    }

    private static function fefoRank(InventoryBalance $balance, string $today): string
    {
        $batch = $balance->batch;
        $expires = optional($batch?->expires_on)->toDateString();
        $expired = $expires !== null && $expires < $today;
        $undated = ($batch?->kind ?? 'undated') === 'undated';
        $group = $expired ? '3' : ($undated ? '2' : '1');
        $exp = $expires ?? '9999-99-99';
        $received = optional($batch?->received_on)->toDateString() ?? '9999-99-99';

        return $group.'|'.$exp.'|'.$received.'|'.str_pad((string) $batch?->id, 12, '0', STR_PAD_LEFT);
    }

    private static function incomingQuantity(InventoryProduct $product, array $input, bool $allowGrandfather): string
    {
        $scale = (int) ($product->stockUnit?->scale ?? 6);
        if (! empty($input['package_id'])) {
            $package = InventoryProductPackage::query()->where('product_id', $product->id)->where('id', (int) $input['package_id'])->first();
            if (! $package) {
                throw ValidationException::withMessages(['package_id' => Translations::get('inventory.package_mismatch')]);
            }
            $packages = ExactQty::parseStock(ExactQty::fromInput($input['packages'] ?? $input['quantity'] ?? '1'), 0, false);

            return ExactQty::mulExact($packages, ExactQty::fromDb($package->stock_quantity) ?? '0', $scale);
        }
        $raw = ExactQty::fromInput($input['quantity'] ?? '');
        $allow = $allowGrandfather || ((bool) $product->legacy_fractional_count && ExactQty::fractionalCount($raw) && $scale === 0);
        // New receipts of count units never accept a fresh fractional quantity.
        if ($scale === 0 && ExactQty::fractionalCount($raw) && ! $allowGrandfather) {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.fractional_count_receipt')]);
        }

        return ExactQty::parseStock($raw, $scale, $allow && $allowGrandfather);
    }

    private static function receiptBatch(InventoryProduct $product, array $input): int
    {
        $today = FamilyClock::today((int) $product->family_id);
        if (! empty($input['batch_id'])) {
            $batch = InventoryBatch::query()->where('product_id', $product->id)->where('id', (int) $input['batch_id'])->first();
            if (! $batch) {
                throw ValidationException::withMessages(['batch_id' => Translations::get('inventory.batch_required')]);
            }

            return (int) $batch->id;
        }
        if (! empty($input['expires_on'])) {
            return (int) InventoryBatch::create([
                'family_id' => $product->family_id,
                'product_id' => $product->id,
                'kind' => 'dated',
                'expires_on' => $input['expires_on'],
                'received_on' => $input['received_on'] ?? $today,
                'lot_code' => $input['lot_code'] ?? null,
            ])->id;
        }

        return InventoryCutover::undatedBatchId((int) $product->family_id, (int) $product->id, $today);
    }

    private static function lockProduct(int $productId): void
    {
        DB::table('inventory_products')->where('id', $productId)->lockForUpdate()->first();
    }

    /** @param  array<string, mixed>  $input */
    private static function lockAssetsFor(InventoryProduct $product, string $type, array $input): void
    {
        if (! InventoryAssets::schemaReady()) {
            return;
        }
        $ids = [];
        if ($type === 'reverse') {
            $ids = DB::table('inventory_movement_assets')->where('movement_id', (int) ($input['movement_id'] ?? 0))->pluck('asset_id')->all();
        } elseif (! empty($input['asset_ids']) && is_array($input['asset_ids'])) {
            $ids = $input['asset_ids'];
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        foreach ($ids as $id) {
            if ($id > 0) {
                DB::table('inventory_assets')->where('id', $id)->where('product_id', $product->id)->lockForUpdate()->first();
            }
        }
    }

    /** @param  list<int>  $locationIds @param  list<int>  $batchIds */
    private static function lockGraph(int $productId, array $locationIds, array $batchIds): void
    {
        self::lockWarehouseIds(self::warehouseIdsForLocations($locationIds));
        self::lockProduct($productId);
        sort($locationIds);
        foreach (array_unique($locationIds) as $id) {
            DB::table('inventory_locations')->where('id', $id)->lockForUpdate()->first();
        }
        InventoryCutover::undatedBatchId((int) InventoryProduct::query()->where('id', $productId)->value('family_id'), $productId);
        sort($batchIds);
        foreach (array_unique($batchIds) as $id) {
            DB::table('inventory_batches')->where('id', $id)->lockForUpdate()->first();
        }
        $balances = DB::table('inventory_balances')->where('product_id', $productId)->orderBy('id')->lockForUpdate()->get();
        unset($balances);
    }

    private static function requireLocation(InventoryProduct $product, ?int $locationId): int
    {
        $locationId = $locationId ?: self::defaultLocationId($product);
        $location = InventoryLocation::query()->where('id', $locationId)->first();
        if (! $location || (int) $location->family_id !== (int) $product->family_id) {
            throw ValidationException::withMessages(['location_id' => Translations::get('inventory.location_parent_invalid')]);
        }
        self::assertLocationOpen($location);

        return (int) $location->id;
    }

    private static function assertLocationOpen(InventoryLocation $location): void
    {
        if ($location->archived_at) {
            throw ValidationException::withMessages(['location_id' => Translations::get('inventory.location_archived')]);
        }
        if ($location->warehouse_id) {
            $warehouse = InventoryWarehouse::query()->where('id', $location->warehouse_id)->first();
            if (! $warehouse || $warehouse->archived_at) {
                throw ValidationException::withMessages(['location_id' => Translations::get('inventory.warehouse_archived')]);
            }
        }
    }

    private static function lockWarehousesFor(InventoryProduct $product, string $type, array $input): void
    {
        $locationIds = [];
        if ($type === 'transfer') {
            $locationIds[] = (int) ($input['from_location_id'] ?? 0);
            $locationIds[] = (int) ($input['to_location_id'] ?? 0);
        } elseif ($type === 'reverse') {
            $movementId = (int) ($input['movement_id'] ?? 0);
            $locationIds = DB::table('inventory_movement_lines')->where('movement_id', $movementId)->pluck('location_id')->all();
        } else {
            if (! empty($input['location_id'])) {
                $locationIds[] = (int) $input['location_id'];
            }
            foreach ($input['lines'] ?? [] as $row) {
                if (! empty($row['location_id'])) {
                    $locationIds[] = (int) $row['location_id'];
                }
            }
            if ($locationIds === [] && $product->default_location_id) {
                $locationIds[] = (int) $product->default_location_id;
            }
        }
        $locationIds = array_values(array_filter(array_map('intval', $locationIds)));
        if ($locationIds === []) {
            $locationIds = DB::table('inventory_balances')->where('product_id', $product->id)->pluck('location_id')->all();
        }
        self::lockWarehouseIds(self::warehouseIdsForLocations($locationIds));
    }

    /** @param  list<int|string>  $locationIds @return list<int> */
    private static function warehouseIdsForLocations(array $locationIds): array
    {
        if ($locationIds === [] || ! InventoryWarehouse::schemaReady()) {
            return [];
        }

        return DB::table('inventory_locations')->whereIn('id', $locationIds)->whereNotNull('warehouse_id')->pluck('warehouse_id')->all();
    }

    /** @param  list<int|string>  $warehouseIds */
    private static function lockWarehouseIds(array $warehouseIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $warehouseIds)));
        sort($ids);
        foreach ($ids as $id) {
            if ($id > 0) {
                DB::table('inventory_warehouses')->where('id', $id)->lockForUpdate()->first();
            }
        }
    }

    private static function defaultLocationId(InventoryProduct $product, ?InventoryItem $item = null): int
    {
        if ($product->default_location_id) {
            return (int) $product->default_location_id;
        }
        $item ??= $product->legacy_item_id ? InventoryItem::withTrashed()->find($product->legacy_item_id) : null;
        if ($item?->location) {
            $id = InventoryLocation::query()->where('key', $item->location)->value('id');
            if ($id) {
                return (int) $id;
            }
        }
        InventoryLocation::ensureDefaults((int) $product->family_id);

        return (int) InventoryLocation::query()->where('key', 'other')->value('id');
    }

    private static function assertMutable(InventoryProduct $product): void
    {
        if ($product->archived_at) {
            throw ValidationException::withMessages(['product' => Translations::get('inventory.product_archived')]);
        }
    }

    private static function assertCounted(InventoryProduct $product): void
    {
        self::assertMutable($product);
        if ($product->stock_state !== 'counted') {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.stock_uncounted')]);
        }
    }

    private static function lockUnits(InventoryProduct $product, mixed $packageId): void
    {
        if (! $product->units_locked_at) {
            $product->forceFill(['units_locked_at' => now()])->save();
        }
        if ($packageId) {
            InventoryProductPackage::query()->where('id', (int) $packageId)->whereNull('locked_at')->update(['locked_at' => now()]);
        }
    }

    private static function balanceQty(int $productId, int $locationId, int $batchId): string
    {
        $qty = DB::table('inventory_balances')->where('product_id', $productId)->where('location_id', $locationId)->where('batch_id', $batchId)->value('quantity');

        return ExactQty::fromDb($qty) ?? '0';
    }

    /** @return array<string, mixed>|null */
    private static function existingIdempotent(InventoryProduct $product, string $key, string $hash): ?array
    {
        $existing = InventoryMovement::query()->where('idempotency_key', $key)->lockForUpdate()->first();
        if (! $existing) {
            return null;
        }
        if ($existing->payload_hash !== $hash) {
            throw ValidationException::withMessages(['idempotency_key' => Translations::get('inventory.idempotency_conflict')]);
        }

        return $existing->result ?? ['replayed' => true, 'movementId' => $existing->id];
    }

    /** @param  array<string, mixed>  $input */
    private static function canonicalize(string $type, int $productId, array $input): array
    {
        $copy = $input;
        unset($copy['idempotency_key']);
        ksort($copy);

        return ['type' => $type, 'product_id' => $productId, 'payload' => $copy];
    }

    /** @param  list<array<string, mixed>>  $allocation */
    public static function allocationHash(array $allocation): string
    {
        return hash('sha256', json_encode($allocation, JSON_THROW_ON_ERROR));
    }

    private static function selectionTouchesExpired(InventoryProduct $product, array $input): bool
    {
        if (empty($input['batches']) || ! is_array($input['batches'])) {
            return false;
        }
        $today = FamilyClock::today((int) $product->family_id);
        foreach ($input['batches'] as $row) {
            $batch = InventoryBatch::query()->find((int) ($row['batch_id'] ?? $row['batchId'] ?? 0));
            $expires = optional($batch?->expires_on)->toDateString();
            if ($expires !== null && $expires < $today) {
                return true;
            }
        }

        return false;
    }

    private static function productFrom(InventoryProduct|InventoryItem|int $ref): ?InventoryProduct
    {
        if ($ref instanceof InventoryProduct) {
            return $ref;
        }
        if ($ref instanceof InventoryItem) {
            if ($ref->product_id) {
                return InventoryProduct::withTrashed()->find($ref->product_id);
            }

            return InventoryProduct::withTrashed()->where('legacy_item_id', $ref->id)->first();
        }

        return InventoryProduct::withTrashed()->find($ref);
    }

    private static function requireProduct(InventoryItem $item): InventoryProduct
    {
        $product = self::productFrom($item);
        if (! $product) {
            CatalogBackfill::productFromLegacyRow((object) $item->getAttributes());
            $product = self::productFrom($item->fresh());
        }
        if (! $product) {
            throw ValidationException::withMessages(['product' => 'Missing catalog product.']);
        }

        return $product;
    }

    private static function legacyFallback(InventoryProduct|InventoryItem|int $ref): ?string
    {
        if ($ref instanceof InventoryItem) {
            return ExactQty::fromDb($ref->getRawOriginal('quantity_exact') ?? $ref->getRawOriginal('quantity'));
        }

        return null;
    }

    /** @param  array<string, string>  $ledger @param  array<string, string>  $balances */
    private static function zeroBalancesMatch(array $ledger, array $balances): bool
    {
        foreach ($balances as $key => $qty) {
            $left = $ledger[$key] ?? '0';
            if (ExactQty::compare($left, $qty) !== 0) {
                return false;
            }
        }
        foreach ($ledger as $key => $qty) {
            if (! isset($balances[$key]) && ! ExactQty::isZero($qty)) {
                return false;
            }
        }

        return true;
    }
}
