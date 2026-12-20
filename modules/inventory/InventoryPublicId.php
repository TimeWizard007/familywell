<?php

namespace Modules\Inventory;

// Opaque public identifiers for products and locations. 32 lowercase hex chars from 16 random bytes.
// They are stable after insert and unique per family. Sequential database ids stay internal.
final class InventoryPublicId
{
    public static function make(): string
    {
        return bin2hex(random_bytes(16));
    }
}
