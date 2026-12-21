<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Follow-up for isolated databases that already applied P3 before SQLite CHECK triggers existed.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite' || ! Schema::hasTable('inventory_products')) {
            return;
        }
        DB::unprepared(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS inventory_products_tracking_mode_insert
BEFORE INSERT ON inventory_products
WHEN NEW.tracking_mode NOT IN ('consumable', 'durable', 'asset')
BEGIN
    SELECT RAISE(ABORT, 'Invalid tracking mode.');
END;
SQL);
        DB::unprepared(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS inventory_products_tracking_mode_update
BEFORE UPDATE OF tracking_mode ON inventory_products
WHEN NEW.tracking_mode NOT IN ('consumable', 'durable', 'asset')
BEGIN
    SELECT RAISE(ABORT, 'Invalid tracking mode.');
END;
SQL);
        if (! Schema::hasTable('inventory_assets')) {
            return;
        }
        DB::unprepared(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS inventory_assets_status_insert
BEFORE INSERT ON inventory_assets
WHEN NEW.status NOT IN ('active', 'storage', 'repair', 'retired', 'sold', 'disposed', 'lost')
   OR (NEW.condition IS NOT NULL AND NEW.condition NOT IN ('new', 'good', 'fair', 'poor', 'broken'))
   OR ((NEW.status IN ('active', 'storage', 'repair', 'retired') AND NEW.location_id IS NULL)
       OR (NEW.status IN ('sold', 'disposed', 'lost') AND NEW.location_id IS NOT NULL))
BEGIN
    SELECT RAISE(ABORT, 'Invalid asset status, condition or location.');
END;
SQL);
        DB::unprepared(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS inventory_assets_status_update
BEFORE UPDATE OF status, condition, location_id ON inventory_assets
WHEN NEW.status NOT IN ('active', 'storage', 'repair', 'retired', 'sold', 'disposed', 'lost')
   OR (NEW.condition IS NOT NULL AND NEW.condition NOT IN ('new', 'good', 'fair', 'poor', 'broken'))
   OR ((NEW.status IN ('active', 'storage', 'repair', 'retired') AND NEW.location_id IS NULL)
       OR (NEW.status IN ('sold', 'disposed', 'lost') AND NEW.location_id IS NOT NULL))
BEGIN
    SELECT RAISE(ABORT, 'Invalid asset status, condition or location.');
END;
SQL);
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            return;
        }
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_products_tracking_mode_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_products_tracking_mode_update');
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_assets_status_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_assets_status_update');
    }
};
