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
 * Durable replay protection for one logical card usage. The usage row stores the family-scoped
 * key and payload hash. Callers that omit a key are not exactly-once.
 */
final class FuelCardUsageIdempotency
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  callable(): FuelCardUsageEntry  $create
     */
    public static function run(?string $key, array $payload, User $actor, FuelCard $card, callable $create): FuelCardUsageEntry
    {
        $key = trim((string) $key);
        if ($key === '') {
            return $create();
        }
        if (strlen($key) > 80) {
            throw ValidationException::withMessages([
                'idempotency_key' => Translations::get('vehicles.fuel_usage_idempotency_conflict'),
            ]);
        }

        $hash = FuelFillIdempotency::hash($payload);
        $familyId = (int) CurrentFamily::id();

        try {
            return DB::transaction(function () use ($key, $hash, $familyId, $actor, $card, $create) {
                $existing = self::locked($familyId, $key);
                if ($existing) {
                    return self::replay($existing, $hash, $actor, $card);
                }

                FuelCardUsageIdempotencyContext::set($key, $hash);
                try {
                    return $create();
                } finally {
                    FuelCardUsageIdempotencyContext::clear();
                }
            });
        } catch (UniqueConstraintViolationException) {
            return self::recover($familyId, $key, $hash, $actor, $card);
        } catch (QueryException $e) {
            if (! self::uniqueViolation($e)) {
                throw $e;
            }

            return self::recover($familyId, $key, $hash, $actor, $card);
        }
    }

    private static function recover(int $familyId, string $key, string $hash, User $actor, FuelCard $card): FuelCardUsageEntry
    {
        return DB::transaction(function () use ($familyId, $key, $hash, $actor, $card) {
            $winner = self::locked($familyId, $key);
            if (! $winner) {
                throw ValidationException::withMessages([
                    'idempotency_key' => Translations::get('vehicles.fuel_usage_idempotency_busy'),
                ]);
            }

            return self::replay($winner, $hash, $actor, $card);
        });
    }

    private static function locked(int $familyId, string $key): ?FuelCardUsageEntry
    {
        return FuelCardUsageEntry::withoutGlobalScopes()
            ->withTrashed()
            ->where('family_id', $familyId)
            ->where('idempotency_key', $key)
            ->lockForUpdate()
            ->first();
    }

    private static function replay(FuelCardUsageEntry $entry, string $hash, User $actor, FuelCard $card): FuelCardUsageEntry
    {
        abort_unless((int) $entry->family_id === (int) CurrentFamily::id(), 404);
        abort_unless((int) $entry->fuel_card_id === (int) $card->id, 404);
        abort_unless(FuelCardAccess::isAdult($actor, (int) $entry->family_id), 404);
        abort_unless(FuelCardAccess::canView($actor, $card), 404);
        if ($entry->payload_hash !== $hash) {
            throw ValidationException::withMessages([
                'idempotency_key' => Translations::get('vehicles.fuel_usage_idempotency_conflict'),
            ]);
        }
        if ($entry->trashed()) {
            throw ValidationException::withMessages([
                'idempotency_key' => Translations::get('vehicles.fuel_usage_idempotency_conflict'),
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
