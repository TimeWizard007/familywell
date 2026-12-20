<?php

namespace Modules\Inventory;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only ledger helpers. Demo reset may wipe a throwaway family; ordinary paths may not.
 */
final class InventoryLedger
{
    public static function wipe(callable $callback): mixed
    {
        if (! Schema::hasTable('inventory_ledger_control')) {
            return $callback();
        }
        DB::table('inventory_ledger_control')->update(['wipe' => 1]);
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement("SELECT set_config('familywell.ledger_wipe', 'on', false)");
        }
        try {
            return $callback();
        } finally {
            if (Schema::getConnection()->getDriverName() === 'pgsql') {
                DB::statement("SELECT set_config('familywell.ledger_wipe', 'off', false)");
            }
            if (Schema::hasTable('inventory_ledger_control')) {
                DB::table('inventory_ledger_control')->update(['wipe' => 0]);
            }
        }
    }
}
