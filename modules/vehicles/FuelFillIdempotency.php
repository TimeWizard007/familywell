<?php

namespace Modules\Vehicles;

use App\Models\User;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Durable replay protection for one logical refuel. The fill row stores the family-scoped key
 * and payload hash. Cache is not the source of truth. Callers that omit a key are not exactly-once.
 */
final class FuelFillIdempotency
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  callable(): VehicleFuelEntry  $create
     */
    public static function run(?string $key, array $payload, User $actor, Vehicle $vehicle, callable $create): VehicleFuelEntry
    {
        $key = trim((string) $key);
        if ($key === '') {
            return $create();
        }
        if (strlen($key) > 80) {
            throw ValidationException::withMessages([
                'idempotency_key' => Translations::get('vehicles.fuel_idempotency_conflict'),
            ]);
        }

        $hash = self::hash($payload);
        $familyId = (int) CurrentFamily::id();

        try {
            return DB::transaction(function () use ($key, $hash, $familyId, $actor, $vehicle, $create) {
                $existing = self::locked($familyId, $key);
                if ($existing) {
                    return self::replay($existing, $hash, $actor, $vehicle);
                }

                FuelFillIdempotencyContext::set($key, $hash);
                try {
                    return $create();
                } finally {
                    FuelFillIdempotencyContext::clear();
                }
            });
        } catch (UniqueConstraintViolationException) {
            return DB::transaction(function () use ($familyId, $key, $hash, $actor, $vehicle) {
                $winner = self::locked($familyId, $key);
                if (! $winner) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => Translations::get('vehicles.fuel_idempotency_busy'),
                    ]);
                }

                return self::replay($winner, $hash, $actor, $vehicle);
            });
        } catch (QueryException $e) {
            if (! self::uniqueViolation($e)) {
                throw $e;
            }

            return DB::transaction(function () use ($familyId, $key, $hash, $actor, $vehicle) {
                $winner = self::locked($familyId, $key);
                if (! $winner) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => Translations::get('vehicles.fuel_idempotency_busy'),
                    ]);
                }

                return self::replay($winner, $hash, $actor, $vehicle);
            });
        }
    }

    /** @param  array<string, mixed>  $payload */
    public static function hash(array $payload): string
    {
        unset($payload['idempotency_key']);
        ksort($payload);

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private static function locked(int $familyId, string $key): ?VehicleFuelEntry
    {
        return VehicleFuelEntry::withoutGlobalScopes()
            ->withTrashed()
            ->where('family_id', $familyId)
            ->where('idempotency_key', $key)
            ->lockForUpdate()
            ->first();
    }

    private static function replay(VehicleFuelEntry $entry, string $hash, User $actor, Vehicle $vehicle): VehicleFuelEntry
    {
        abort_unless((int) $entry->family_id === (int) CurrentFamily::id(), 404);
        abort_unless((int) $entry->vehicle_id === (int) $vehicle->id, 404);
        abort_unless(FuelCardAccess::isAdult($actor, (int) $entry->family_id), 404);
        if ($entry->fuel_card_id) {
            $card = FuelCard::withoutGlobalScopes()->find($entry->fuel_card_id);
            abort_unless($card && FuelCardAccess::canView($actor, $card), 404);
        }
        if ($entry->payload_hash !== $hash) {
            throw ValidationException::withMessages([
                'idempotency_key' => Translations::get('vehicles.fuel_idempotency_conflict'),
            ]);
        }
        if ($entry->trashed()) {
            throw ValidationException::withMessages([
                'idempotency_key' => Translations::get('vehicles.fuel_idempotency_conflict'),
            ]);
        }

        return $entry;
    }

    private static function uniqueViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? '');

        return in_array($sqlState, ['23000', '23505'], true);
    }
}
