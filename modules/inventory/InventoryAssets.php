<?php

namespace Modules\Inventory;

use App\Events\InventoryChanged;
use App\Support\Realtime;
use App\Support\Translations;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Individual asset instances. Stock mutations go through InventoryStock.
 * Lock order matches InventoryStock: shopping → warehouses → product → assets → locations → batches → balances.
 */
final class InventoryAssets
{
    private static int $authorized = 0;

    public static function authorized(): bool
    {
        return self::$authorized > 0;
    }

    public static function schemaReady(): bool
    {
        return Schema::hasTable('inventory_assets');
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function register(InventoryProduct $product, array $input, ?int $userId): array
    {
        $key = self::requireKey($input);
        $groups = self::registerGroups($product, $input);
        $stockLines = [];
        $total = 0;
        foreach ($groups as $group) {
            $count = count($group['assets']);
            $total += $count;
            $stockLines[] = ['location_id' => $group['location_id'], 'quantity' => (string) $count];
        }

        return DB::transaction(function () use ($product, $input, $userId, $key, $groups, $stockLines, $total) {
            return self::withAuthorization(function () use ($product, $input, $userId, $key, $groups, $stockLines, $total) {
                self::assertAssetProduct($product);
                foreach ($groups as $group) {
                    self::requireOpenLocation($product, $group['location_id']);
                }
                $result = InventoryStock::operate($product, 'receipt', [
                    'quantity' => (string) $total,
                    'location_id' => $stockLines[0]['location_id'],
                    'lines' => $stockLines,
                    'idempotency_key' => $key,
                    'note' => $input['note'] ?? null,
                    'asset_instances' => array_merge(...array_map(fn (array $group) => $group['assets'], $groups)),
                    'shopping_item_id' => $input['shopping_item_id'] ?? null,
                    'occurrence_id' => $input['occurrence_id'] ?? null,
                ], $userId);
                $movementId = (int) ($result['movementId'] ?? 0);
                $existing = self::assetsForMovement($movementId);
                if ($existing !== []) {
                    return $result + ['assets' => $existing, 'replayed' => true];
                }
                $created = [];
                foreach ($groups as $group) {
                    $atLocation = [];
                    foreach ($group['assets'] as $row) {
                        $asset = self::insertAsset($product, $group['location_id'], $row);
                        $created[] = $asset;
                        $atLocation[] = $asset;
                    }
                    self::associate($product, $movementId, $atLocation, 'register', null, 'active', null, $group['location_id']);
                }

                return $result + ['assets' => array_map(fn (InventoryAsset $asset) => self::payload($asset->fresh(['product', 'location'])), $created)];
            });
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function transfer(InventoryProduct $product, array $input, ?int $userId): array
    {
        $key = self::requireKey($input);
        $ids = self::assetIds($input);
        $to = (int) ($input['to_location_id'] ?? 0);

        return DB::transaction(function () use ($product, $input, $userId, $key, $ids, $to) {
            return self::withAuthorization(function () use ($product, $input, $userId, $key, $ids, $to) {
                self::assertAssetProduct($product);
                $preview = self::loadAssets($product, $ids);
                $from = null;
                foreach ($preview as $asset) {
                    self::assertPossessed($asset);
                    if ($from === null) {
                        $from = (int) $asset->location_id;
                    } elseif ((int) $asset->location_id !== $from) {
                        throw ValidationException::withMessages(['asset_ids' => Translations::get('inventory.asset_transfer_same_source')]);
                    }
                }
                $to = self::requireOpenLocation($product, $to);
                if ($from === $to) {
                    throw ValidationException::withMessages(['to_location_id' => Translations::get('inventory.transfer_same_location')]);
                }
                $batchId = InventoryCutover::undatedBatchId((int) $product->family_id, (int) $product->id);
                $result = InventoryStock::operate($product, 'transfer', [
                    'quantity' => (string) count($preview),
                    'from_location_id' => $from,
                    'to_location_id' => $to,
                    'batch_id' => $batchId,
                    'idempotency_key' => $key,
                    'note' => $input['note'] ?? null,
                    'asset_ids' => $ids,
                ], $userId);
                $movementId = (int) ($result['movementId'] ?? 0);
                if (self::assetsForMovement($movementId) !== []) {
                    return $result + ['assets' => self::assetsForMovement($movementId), 'replayed' => true];
                }
                $assets = self::lockAssets($product, $ids);
                foreach ($assets as $asset) {
                    self::assertPossessed($asset);
                    if ((int) $asset->location_id !== $from) {
                        throw ValidationException::withMessages(['asset_ids' => Translations::get('inventory.asset_transfer_same_source')]);
                    }
                    $asset->update(['location_id' => $to]);
                }
                self::associate($product, $movementId, $assets, 'transfer', null, null, $from, $to);

                return $result + ['assets' => array_map(fn (InventoryAsset $asset) => self::payload($asset->fresh(['product', 'location'])), $assets)];
            });
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function setPossessedStatus(InventoryAsset $asset, array $input, ?int $userId): array
    {
        unset($userId);
        $status = (string) ($input['status'] ?? '');
        if (! in_array($status, InventoryTracking::POSSESSED, true)) {
            throw ValidationException::withMessages(['status' => Translations::get('inventory.asset_status_possessed_only')]);
        }

        $payload = DB::transaction(function () use ($asset, $status) {
            $product = InventoryProduct::query()->findOrFail($asset->product_id);
            self::lockProductGraph($product, [(int) $asset->id], [(int) $asset->location_id]);
            $fresh = InventoryAsset::query()->where('id', $asset->id)->lockForUpdate()->firstOrFail();
            self::assertPossessed($fresh);
            $fresh->update(['status' => $status]);

            return self::payload($fresh->fresh(['product', 'location']));
        });
        self::broadcast((int) $asset->family_id);

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function close(InventoryAsset $asset, array $input, ?int $userId): array
    {
        $key = self::requireKey($input);
        $status = (string) ($input['status'] ?? '');
        if (! in_array($status, InventoryTracking::CLOSED, true)) {
            throw ValidationException::withMessages(['status' => Translations::get('inventory.asset_status_close_only')]);
        }
        $reason = trim((string) ($input['reason'] ?? $input['note'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => Translations::get('inventory.waste_reason_required')]);
        }

        return DB::transaction(function () use ($asset, $input, $userId, $key, $status, $reason) {
            return self::withAuthorization(function () use ($asset, $input, $userId, $key, $status, $reason) {
                $product = InventoryProduct::query()->findOrFail($asset->product_id);
                self::assertAssetProduct($product);
                $preview = self::loadAssets($product, [(int) $asset->id])[0];
                self::assertPossessed($preview);
                $from = (int) $preview->location_id;
                $fromStatus = (string) $preview->status;
                $result = InventoryStock::operate($product, 'waste', [
                    'quantity' => '1',
                    'location_id' => $from,
                    'reason' => $reason,
                    'idempotency_key' => $key,
                    'note' => $input['note'] ?? $reason,
                    'asset_ids' => [(int) $preview->id],
                ], $userId);
                $movementId = (int) ($result['movementId'] ?? 0);
                if (self::assetsForMovement($movementId) !== []) {
                    return $result + ['asset' => self::payload($preview->fresh(['product', 'location'])), 'replayed' => true];
                }
                $locked = self::lockAssets($product, [(int) $preview->id])[0];
                self::assertPossessed($locked);
                $locked->update(['status' => $status, 'location_id' => null]);
                if (InventoryAssetCare::schemaReady()) {
                    InventoryAssetCare::recordClose($locked->fresh(), $input, $userId);
                }
                self::associate($product, $movementId, [$locked], $status, $fromStatus, $status, $from, null);

                return $result + ['asset' => InventoryAssetCare::schemaReady()
                    ? InventoryAssetCare::payload($locked->fresh(['product', 'location']), $userId)
                    : self::payload($locked->fresh(['product', 'location']))];
            });
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function restore(InventoryAsset $asset, array $input, ?int $userId): array
    {
        $key = self::requireKey($input);
        $locationId = (int) ($input['location_id'] ?? 0);
        $status = (string) ($input['status'] ?? 'active');
        if (! in_array($status, InventoryTracking::POSSESSED, true)) {
            $status = 'active';
        }

        return DB::transaction(function () use ($asset, $input, $userId, $key, $locationId, $status) {
            return self::withAuthorization(function () use ($asset, $input, $userId, $key, $locationId, $status) {
                $product = InventoryProduct::query()->findOrFail($asset->product_id);
                self::assertAssetProduct($product);
                $preview = self::loadAssets($product, [(int) $asset->id])[0];
                if ($preview->possessed()) {
                    throw ValidationException::withMessages(['status' => Translations::get('inventory.asset_already_possessed')]);
                }
                $locationId = self::requireOpenLocation($product, $locationId);
                $fromStatus = (string) $preview->status;
                $result = InventoryStock::operate($product, 'receipt', [
                    'quantity' => '1',
                    'location_id' => $locationId,
                    'idempotency_key' => $key,
                    'note' => $input['note'] ?? null,
                    'asset_ids' => [(int) $preview->id],
                    'asset_restore' => true,
                ], $userId);
                $movementId = (int) ($result['movementId'] ?? 0);
                if (self::assetsForMovement($movementId) !== []) {
                    return $result + ['asset' => self::payload($preview->fresh(['product', 'location'])), 'replayed' => true];
                }
                $locked = self::lockAssets($product, [(int) $preview->id])[0];
                if ($locked->possessed()) {
                    throw ValidationException::withMessages(['status' => Translations::get('inventory.asset_already_possessed')]);
                }
                $locked->update(['status' => $status, 'location_id' => $locationId, 'archived_at' => null]);
                if (InventoryAssetCare::schemaReady()) {
                    InventoryAssetCare::clearClose($locked->fresh(), $userId);
                }
                self::associate($product, $movementId, [$locked], 'restore', $fromStatus, $status, null, $locationId);

                return $result + ['asset' => InventoryAssetCare::schemaReady()
                    ? InventoryAssetCare::payload($locked->fresh(['product', 'location']), $userId)
                    : self::payload($locked->fresh(['product', 'location']))];
            });
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function updateMetadata(InventoryAsset $asset, array $input): array
    {
        $updates = [];
        foreach (['name', 'notes'] as $field) {
            if (array_key_exists($field, $input)) {
                $updates[$field] = $input[$field] === '' ? null : $input[$field];
            }
        }
        if (array_key_exists('condition', $input)) {
            $condition = $input['condition'] === '' || $input['condition'] === null ? null : (string) $input['condition'];
            if ($condition !== null && ! in_array($condition, InventoryTracking::CONDITIONS, true)) {
                throw ValidationException::withMessages(['condition' => Translations::get('inventory.asset_condition_invalid')]);
            }
            $updates['condition'] = $condition;
        }
        if (array_key_exists('serial_number', $input) || array_key_exists('asset_tag', $input)) {
            throw ValidationException::withMessages(['serial_number' => Translations::get('inventory.asset_identity_locked')]);
        }
        if (array_key_exists('status', $input) || array_key_exists('location_id', $input)) {
            throw ValidationException::withMessages(['status' => Translations::get('inventory.asset_status_locked')]);
        }
        $asset->update($updates);
        self::broadcast((int) $asset->family_id);

        return self::payload($asset->fresh(['product', 'location']));
    }

    public static function archive(InventoryAsset $asset): void
    {
        DB::transaction(function () use ($asset) {
            $locked = InventoryAsset::query()->where('id', $asset->id)->lockForUpdate()->firstOrFail();
            if ($locked->possessed()) {
                throw ValidationException::withMessages(['asset' => Translations::get('inventory.asset_archive_possessed')]);
            }
            $locked->update(['archived_at' => now()]);
        });
        self::broadcast((int) $asset->family_id);
    }

    /**
     * Whether this asset's original registration receipt can still be reversed.
     * Uses the same later-change and status/location checks as afterReverse.
     *
     * @return array{eligible:bool,reason:?string,movementId:?int}
     */
    public static function registrationCorrection(InventoryAsset $asset): array
    {
        if (! self::schemaReady()) {
            return ['eligible' => false, 'reason' => 'unavailable', 'movementId' => null];
        }
        $register = InventoryMovementAsset::query()
            ->where('asset_id', $asset->id)
            ->where('action', 'register')
            ->orderBy('id')
            ->first();
        if (! $register) {
            return ['eligible' => false, 'reason' => 'no_register', 'movementId' => null];
        }
        $movement = InventoryMovement::query()->where('id', $register->movement_id)->first();
        if (! $movement || in_array($movement->type, ['opening', 'reverse'], true)) {
            return ['eligible' => false, 'reason' => 'no_register', 'movementId' => null];
        }
        if (InventoryMovement::query()->where('reverses_id', $movement->id)->exists()) {
            return ['eligible' => false, 'reason' => 'already_reversed', 'movementId' => (int) $movement->id];
        }
        if (InventoryMovementAsset::query()->where('movement_id', $movement->id)->count() !== 1) {
            return ['eligible' => false, 'reason' => 'group', 'movementId' => (int) $movement->id];
        }
        $later = InventoryMovementAsset::query()
            ->where('asset_id', $asset->id)
            ->where('movement_id', '>', $movement->id)
            ->exists();
        $asset->refresh();
        $mismatch = (string) $asset->status !== (string) $register->to_status
            || (int) ($asset->location_id ?? 0) !== (int) ($register->to_location_id ?? 0);
        if ($later || $mismatch || ! $asset->possessed()) {
            return ['eligible' => false, 'reason' => 'later', 'movementId' => (int) $movement->id];
        }

        return ['eligible' => true, 'reason' => null, 'movementId' => (int) $movement->id];
    }

    /**
     * Reverse a still-safe registration receipt. Does not invent a second ledger
     * and does not bypass InventoryStock reverse or afterReverse restrictions.
     *
     * @return array<string, mixed>
     */
    public static function correctRegistration(InventoryAsset $asset, int $userId): array
    {
        $info = self::registrationCorrection($asset);
        if (! $info['eligible'] || empty($info['movementId'])) {
            $key = match ($info['reason'] ?? '') {
                'group' => 'inventory.correct_registration_group',
                'later' => 'inventory.asset_reverse_unsafe',
                default => 'inventory.correct_registration_blocked',
            };
            throw ValidationException::withMessages(['correction' => Translations::get($key)]);
        }
        $product = InventoryProduct::query()->findOrFail($asset->product_id);

        return InventoryStock::operate($product, 'reverse', [
            'movement_id' => $info['movementId'],
            'idempotency_key' => 'correct:'.$asset->id.':'.$info['movementId'],
        ], $userId);
    }

    public static function afterReverse(InventoryProduct $product, InventoryMovement $original, int $reverseMovementId): void
    {
        if (! self::schemaReady() || ! InventoryTracking::isAsset($product)) {
            return;
        }
        $rows = InventoryMovementAsset::query()->where('movement_id', $original->id)->orderBy('asset_id')->get();
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['movement_id' => Translations::get('inventory.asset_reverse_identity')]);
        }
        foreach ($rows as $row) {
            $later = InventoryMovementAsset::query()
                ->where('asset_id', $row->asset_id)
                ->where('movement_id', '>', $original->id)
                ->exists();
            if ($later) {
                throw ValidationException::withMessages(['movement_id' => Translations::get('inventory.asset_reverse_unsafe')]);
            }
            $asset = InventoryAsset::query()->where('id', $row->asset_id)->lockForUpdate()->firstOrFail();
            if ((string) $asset->status !== (string) $row->to_status
                || (int) ($asset->location_id ?? 0) !== (int) ($row->to_location_id ?? 0)) {
                throw ValidationException::withMessages(['movement_id' => Translations::get('inventory.asset_reverse_unsafe')]);
            }
            if ($row->action === 'register') {
                $asset->update(['status' => 'disposed', 'location_id' => null, 'archived_at' => now()]);
            } else {
                $asset->update([
                    'status' => $row->from_status ?: 'active',
                    'location_id' => $row->from_location_id,
                    'archived_at' => null,
                ]);
            }
            InventoryMovementAsset::query()->create([
                'family_id' => $product->family_id,
                'movement_id' => $reverseMovementId,
                'asset_id' => $asset->id,
                'product_id' => $product->id,
                'action' => 'reverse',
                'from_status' => $row->to_status,
                'to_status' => $row->action === 'register' ? 'disposed' : $row->from_status,
                'from_location_id' => $row->to_location_id,
                'to_location_id' => $row->action === 'register' ? null : $row->from_location_id,
                'created_at' => now(),
            ]);
        }
    }

    public static function assertGenericAllowed(InventoryProduct $product, string $type): void
    {
        if (! InventoryTracking::isAsset($product)) {
            return;
        }
        if ($type === 'reverse') {
            return;
        }
        if (! self::authorized()) {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.asset_stock_restricted')]);
        }
        if (in_array($type, ['correct', 'reconcile'], true)) {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.asset_stock_restricted')]);
        }
    }

    public static function assertReceiptShape(InventoryProduct $product, array $input): void
    {
        if (! InventoryTracking::isAsset($product)) {
            return;
        }
        if (! empty($input['expires_on']) || ! empty($input['batch_id']) || ! empty($input['package_id'])) {
            throw ValidationException::withMessages(['expires_on' => Translations::get('inventory.asset_no_expiry')]);
        }
        foreach ($input['lines'] ?? [] as $line) {
            if (! empty($line['expires_on']) || ! empty($line['batch_id']) || ! empty($line['package_id'])) {
                throw ValidationException::withMessages(['expires_on' => Translations::get('inventory.asset_no_expiry')]);
            }
        }
        $qty = ExactQty::fromInput($input['quantity'] ?? '0');
        if (ExactQty::fractionalCount($qty) || ExactQty::compare($qty, '0') !== 1) {
            throw ValidationException::withMessages(['quantity' => Translations::get('inventory.asset_integer_quantity')]);
        }
    }

    /** @return array{ok:bool,rows:list<array<string,mixed>>} */
    public static function invariant(InventoryProduct $product): array
    {
        if (! InventoryTracking::isAsset($product) || ! self::schemaReady()) {
            return ['ok' => true, 'rows' => []];
        }
        $rows = [];
        $ok = true;
        $balances = DB::table('inventory_balances')->where('product_id', $product->id)->get();
        $possessed = InventoryAsset::query()
            ->where('product_id', $product->id)
            ->whereNull('archived_at')
            ->whereIn('status', InventoryTracking::POSSESSED)
            ->get();
        $byLocation = [];
        foreach ($possessed as $asset) {
            $byLocation[(int) $asset->location_id] = ($byLocation[(int) $asset->location_id] ?? 0) + 1;
        }
        $seen = [];
        foreach ($balances as $balance) {
            $loc = (int) $balance->location_id;
            $seen[$loc] = true;
            $qty = ExactQty::fromDb($balance->quantity) ?? '0';
            $count = (string) ($byLocation[$loc] ?? 0);
            $match = ExactQty::compare($qty, $count) === 0 && ! ExactQty::fractionalCount($qty);
            $ok = $ok && $match;
            $rows[] = ['locationId' => $loc, 'balance' => $qty, 'possessed' => (int) $count, 'ok' => $match];
        }
        foreach ($byLocation as $loc => $count) {
            if (! isset($seen[$loc])) {
                $ok = false;
                $rows[] = ['locationId' => $loc, 'balance' => '0', 'possessed' => $count, 'ok' => false];
            }
        }

        return ['ok' => $ok, 'rows' => $rows];
    }

    public static function assertNoPossessed(InventoryProduct $product, string $field = 'product'): void
    {
        if (! self::schemaReady()) {
            return;
        }
        if (InventoryAsset::query()->where('product_id', $product->id)->whereNull('archived_at')->whereIn('status', InventoryTracking::POSSESSED)->exists()) {
            throw ValidationException::withMessages([$field => Translations::get('inventory.product_has_assets')]);
        }
    }

    public static function locationHasPossessed(int $locationId): bool
    {
        return self::schemaReady()
            && InventoryAsset::query()->where('location_id', $locationId)->whereNull('archived_at')->whereIn('status', InventoryTracking::POSSESSED)->exists();
    }

    /**
     * Ledger status stays disposed after a registration reverse. Presentation can
     * still say the registration was corrected.
     */
    public static function presentationStatus(InventoryAsset $asset): string
    {
        if ((string) $asset->status !== 'disposed' || ! self::schemaReady()) {
            return (string) $asset->status;
        }
        $last = InventoryMovementAsset::query()->where('asset_id', $asset->id)->orderByDesc('id')->first();
        if (! $last || $last->action !== 'reverse') {
            return (string) $asset->status;
        }
        $reverse = InventoryMovement::query()->where('id', $last->movement_id)->first();
        if (! $reverse || ! $reverse->reverses_id) {
            return (string) $asset->status;
        }
        $registered = InventoryMovementAsset::query()
            ->where('movement_id', $reverse->reverses_id)
            ->where('asset_id', $asset->id)
            ->where('action', 'register')
            ->exists();

        return $registered ? 'registration_reversed' : (string) $asset->status;
    }

    public static function payload(InventoryAsset $asset): array
    {
        $asset->loadMissing(['product.stockUnit', 'location']);
        $location = $asset->location;
        $warehouse = $location?->warehouse_id ? InventoryWarehouse::query()->find($location->warehouse_id) : null;

        return [
            'id' => $asset->public_id,
            'internalId' => $asset->id,
            'name' => $asset->name,
            'assetTag' => $asset->asset_tag,
            'serialNumber' => $asset->serial_number,
            'condition' => $asset->condition,
            'status' => $asset->status,
            'presentationStatus' => self::presentationStatus($asset),
            'possessed' => $asset->possessed(),
            'notes' => $asset->notes,
            'archived' => $asset->archived_at !== null,
            'locationId' => $asset->location_id,
            'location' => $location?->name,
            'locationKey' => $location?->key,
            'locationIsDefault' => (bool) $location?->is_default,
            'warehouseId' => $warehouse?->id,
            'warehouse' => $warehouse?->name,
            'warehouseKey' => $warehouse?->key,
            'productId' => $asset->product?->public_id,
            'product' => $asset->product?->name,
            'brand' => $asset->product?->brand,
            'model' => $asset->product?->model,
            'category' => $asset->product?->category,
            'photoUrl' => $asset->product?->photoUrl(true),
            'updatedAt' => optional($asset->updated_at)?->toIso8601String(),
        ];
    }

    public static function normalizeSerial(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    public static function normalizeTag(mixed $value): ?string
    {
        return self::normalizeSerial($value);
    }

    /** @param  callable(): mixed  $callback */
    private static function withAuthorization(callable $callback): mixed
    {
        self::$authorized++;
        try {
            return $callback();
        } finally {
            self::$authorized--;
        }
    }

    private static function requireKey(array $input): string
    {
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        if ($key === '') {
            throw ValidationException::withMessages(['idempotency_key' => Translations::get('inventory.idempotency_required')]);
        }

        return $key;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array{location_id:int,assets:list<array<string, mixed>>}>
     */
    private static function registerGroups(InventoryProduct $product, array $input): array
    {
        $raw = $input['lines'] ?? null;
        if (is_array($raw) && $raw !== []) {
            $groups = [];
            $total = 0;
            foreach ($raw as $line) {
                $locationId = (int) ($line['location_id'] ?? $input['location_id'] ?? $product->default_location_id);
                $assets = $line['assets'] ?? $line['instances'] ?? null;
                if (! is_array($assets) || $assets === []) {
                    $count = (int) ($line['count'] ?? $line['quantity'] ?? 0);
                    if ($count < 1) {
                        throw ValidationException::withMessages(['assets' => Translations::get('inventory.asset_integer_quantity')]);
                    }
                    $assets = array_fill(0, $count, [
                        'name' => $line['name'] ?? $input['name'] ?? null,
                        'condition' => $line['condition'] ?? $input['condition'] ?? null,
                        'notes' => $line['notes'] ?? $input['notes'] ?? null,
                    ]);
                }
                $total += count($assets);
                $groups[] = ['location_id' => $locationId, 'assets' => array_values($assets)];
            }
            if ($total < 1 || $total > 100) {
                throw ValidationException::withMessages(['assets' => Translations::get('inventory.asset_integer_quantity')]);
            }

            return $groups;
        }

        $instances = self::instancesFrom($input);
        $locationId = (int) ($input['location_id'] ?? $product->default_location_id);

        return [['location_id' => $locationId, 'assets' => $instances]];
    }

    /** @return list<array<string, mixed>> */
    private static function instancesFrom(array $input): array
    {
        $rows = $input['assets'] ?? $input['instances'] ?? null;
        if (! is_array($rows) || $rows === []) {
            $count = (int) ($input['count'] ?? 1);
            if ($count < 1) {
                throw ValidationException::withMessages(['count' => Translations::get('inventory.asset_integer_quantity')]);
            }
            $rows = [];
            for ($i = 0; $i < $count; $i++) {
                $rows[] = [
                    'name' => $input['name'] ?? null,
                    'asset_tag' => $count === 1 ? ($input['asset_tag'] ?? null) : null,
                    'serial_number' => $count === 1 ? ($input['serial_number'] ?? null) : null,
                    'condition' => $input['condition'] ?? null,
                    'notes' => $input['notes'] ?? null,
                ];
            }
        }
        if (count($rows) > 100) {
            throw ValidationException::withMessages(['assets' => Translations::get('inventory.asset_integer_quantity')]);
        }

        return array_values($rows);
    }

    /** @return list<int> */
    private static function assetIds(array $input): array
    {
        $ids = $input['asset_ids'] ?? [];
        if (! is_array($ids) || $ids === []) {
            throw ValidationException::withMessages(['asset_ids' => Translations::get('inventory.asset_ids_required')]);
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }

    private static function assertAssetProduct(InventoryProduct $product): void
    {
        $product->refresh();
        if (! InventoryTracking::isAsset($product)) {
            throw ValidationException::withMessages(['product' => Translations::get('inventory.asset_product_required')]);
        }
        if ($product->archived_at || $product->trashed()) {
            throw ValidationException::withMessages(['product' => Translations::get('inventory.product_archived')]);
        }
        $unit = $product->stockUnit?->key ?? InventoryUnit::query()->where('id', $product->stock_unit_id)->value('key');
        if ($unit !== 'pieces') {
            throw ValidationException::withMessages(['stock_unit' => Translations::get('inventory.asset_unit_pieces')]);
        }
    }

    private static function requireOpenLocation(InventoryProduct $product, int $locationId): int
    {
        $location = InventoryLocation::query()->where('id', $locationId)->first();
        if (! $location || (int) $location->family_id !== (int) $product->family_id) {
            throw ValidationException::withMessages(['location_id' => Translations::get('inventory.location_parent_invalid')]);
        }
        if ($location->archived_at) {
            throw ValidationException::withMessages(['location_id' => Translations::get('inventory.location_archived')]);
        }
        if ($location->warehouse_id) {
            $warehouse = InventoryWarehouse::query()->find($location->warehouse_id);
            if (! $warehouse || $warehouse->archived_at) {
                throw ValidationException::withMessages(['location_id' => Translations::get('inventory.warehouse_archived')]);
            }
        }

        return (int) $location->id;
    }

    /** @param  list<int>  $ids @return list<InventoryAsset> */
    private static function loadAssets(InventoryProduct $product, array $ids): array
    {
        sort($ids);
        $assets = [];
        foreach ($ids as $id) {
            $asset = InventoryAsset::query()->where('id', $id)->first();
            if (! $asset || (int) $asset->product_id !== (int) $product->id || (int) $asset->family_id !== (int) $product->family_id) {
                throw ValidationException::withMessages(['asset_ids' => Translations::get('inventory.asset_missing')]);
            }
            $assets[] = $asset;
        }

        return $assets;
    }

    /** @param  list<int>  $ids @return list<InventoryAsset> */
    private static function lockAssets(InventoryProduct $product, array $ids): array
    {
        sort($ids);
        $assets = [];
        foreach ($ids as $id) {
            $asset = InventoryAsset::query()->where('id', $id)->lockForUpdate()->first();
            if (! $asset || (int) $asset->product_id !== (int) $product->id || (int) $asset->family_id !== (int) $product->family_id) {
                throw ValidationException::withMessages(['asset_ids' => Translations::get('inventory.asset_missing')]);
            }
            $assets[] = $asset;
        }

        return $assets;
    }

    private static function lockProductGraph(InventoryProduct $product, array $assetIds, array $locationIds): void
    {
        $warehouseIds = DB::table('inventory_locations')->whereIn('id', array_filter($locationIds))->whereNotNull('warehouse_id')->pluck('warehouse_id')->all();
        sort($warehouseIds);
        foreach (array_unique($warehouseIds) as $id) {
            DB::table('inventory_warehouses')->where('id', $id)->lockForUpdate()->first();
        }
        DB::table('inventory_products')->where('id', $product->id)->lockForUpdate()->first();
        sort($assetIds);
        foreach (array_unique($assetIds) as $id) {
            DB::table('inventory_assets')->where('id', $id)->lockForUpdate()->first();
        }
        sort($locationIds);
        foreach (array_unique(array_filter($locationIds)) as $id) {
            DB::table('inventory_locations')->where('id', $id)->lockForUpdate()->first();
        }
    }

    private static function assertPossessed(InventoryAsset $asset): void
    {
        if (! $asset->possessed()) {
            throw ValidationException::withMessages(['asset' => Translations::get('inventory.asset_not_possessed')]);
        }
    }

    /** @param  array<string, mixed>  $row */
    private static function insertAsset(InventoryProduct $product, int $locationId, array $row): InventoryAsset
    {
        $serial = self::normalizeSerial($row['serial_number'] ?? null);
        $tag = self::normalizeTag($row['asset_tag'] ?? null);
        $condition = $row['condition'] ?? null;
        if ($condition === '') {
            $condition = null;
        }
        if ($condition !== null && ! in_array($condition, InventoryTracking::CONDITIONS, true)) {
            throw ValidationException::withMessages(['condition' => Translations::get('inventory.asset_condition_invalid')]);
        }
        try {
            return InventoryAsset::query()->create([
                'family_id' => $product->family_id,
                'product_id' => $product->id,
                'public_id' => InventoryPublicId::make(),
                'name' => ($row['name'] ?? null) ?: null,
                'asset_tag' => $tag,
                'asset_tag_normalized' => $tag,
                'serial_number' => $serial,
                'serial_normalized' => $serial,
                'condition' => $condition,
                'status' => 'active',
                'location_id' => $locationId,
                'notes' => ($row['notes'] ?? null) ?: null,
            ]);
        } catch (QueryException $e) {
            if (self::uniqueViolation($e)) {
                throw ValidationException::withMessages(['serial_number' => Translations::get('inventory.asset_identity_taken')]);
            }
            throw $e;
        }
    }

    private static function uniqueViolation(QueryException $e): bool
    {
        $code = (string) ($e->errorInfo[0] ?? '');
        $message = $e->getMessage();

        return $code === '23505' || str_contains($message, 'UNIQUE') || str_contains($message, 'unique');
    }

    /** @param  list<InventoryAsset>  $assets */
    private static function associate(InventoryProduct $product, int $movementId, array $assets, string $action, ?string $fromStatus, ?string $toStatus, ?int $fromLocation, ?int $toLocation): void
    {
        $lines = InventoryMovementLine::query()->where('movement_id', $movementId)->orderBy('ordinal')->get();
        $fromLine = $fromLocation ? $lines->firstWhere('location_id', $fromLocation)?->id : null;
        $toLine = $toLocation ? $lines->firstWhere('location_id', $toLocation)?->id : $lines->first()?->id;
        foreach ($assets as $asset) {
            InventoryMovementAsset::query()->create([
                'family_id' => $product->family_id,
                'movement_id' => $movementId,
                'from_line_id' => $fromLine,
                'to_line_id' => $toLine,
                'asset_id' => $asset->id,
                'product_id' => $product->id,
                'action' => $action,
                'from_status' => $fromStatus ?? ($action === 'register' ? null : $asset->status),
                'to_status' => $toStatus ?? ($action === 'transfer' ? $asset->status : $asset->fresh()->status),
                'from_location_id' => $fromLocation,
                'to_location_id' => $toLocation ?? ($action === 'register' ? $asset->location_id : null),
                'created_at' => now(),
            ]);
        }
    }

    /** @return list<array<string, mixed>> */
    private static function assetsForMovement(int $movementId): array
    {
        if ($movementId < 1) {
            return [];
        }

        return InventoryMovementAsset::query()->with('asset.product', 'asset.location')->where('movement_id', $movementId)->orderBy('asset_id')->get()
            ->map(fn (InventoryMovementAsset $row) => $row->asset ? self::payload($row->asset) : null)
            ->filter()
            ->values()
            ->all();
    }

    private static function broadcast(int $familyId): void
    {
        DB::afterCommit(fn () => Realtime::broadcast(new InventoryChanged($familyId)));
    }
}
