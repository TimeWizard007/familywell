<?php

namespace Modules\Vehicles;

/** Request-local key/hash written onto the usage row during the create transaction. */
final class FuelCardUsageIdempotencyContext
{
    private static ?string $key = null;

    private static ?string $hash = null;

    public static function set(string $key, string $hash): void
    {
        self::$key = $key;
        self::$hash = $hash;
    }

    public static function clear(): void
    {
        self::$key = null;
        self::$hash = null;
    }

    /** @return array{idempotency_key:?string, payload_hash:?string} */
    public static function fields(): array
    {
        return [
            'idempotency_key' => self::$key,
            'payload_hash' => self::$hash,
        ];
    }
}
