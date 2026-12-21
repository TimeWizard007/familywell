<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// P3 tracking modes and individual assets. Additive only. Existing products become consumable.
// No artificial assets, quantities or movements.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_products') && ! Schema::hasColumn('inventory_products', 'tracking_mode')) {
            Schema::table('inventory_products', function (Blueprint $table) {
                $table->string('tracking_mode', 16)->default('consumable');
            });
        }
        if (Schema::hasTable('inventory_products') && ! Schema::hasColumn('inventory_products', 'model')) {
            Schema::table('inventory_products', function (Blueprint $table) {
                $table->string('model', 120)->nullable();
            });
        }
        if (Schema::hasTable('inventory_products')) {
            DB::table('inventory_products')->whereNull('tracking_mode')->orWhere('tracking_mode', '')->update(['tracking_mode' => 'consumable']);
        }

        if (! Schema::hasTable('inventory_assets')) {
            Schema::create('inventory_assets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('product_id');
                $table->string('public_id', 32);
                $table->string('name', 120)->nullable();
                $table->string('asset_tag', 80)->nullable();
                $table->string('asset_tag_normalized', 80)->nullable();
                $table->string('serial_number', 120)->nullable();
                $table->string('serial_normalized', 120)->nullable();
                $table->string('condition', 16)->nullable();
                $table->string('status', 16)->default('active');
                $table->unsignedBigInteger('location_id')->nullable();
                $table->text('notes')->nullable();
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();
                $table->unique(['family_id', 'id']);
                $table->unique(['family_id', 'public_id']);
                $table->index(['family_id', 'product_id']);
                $table->index(['family_id', 'location_id']);
                $table->index(['family_id', 'status']);
            });
        }

        if (! Schema::hasTable('inventory_movement_assets')) {
            Schema::create('inventory_movement_assets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('movement_id');
                $table->unsignedBigInteger('from_line_id')->nullable();
                $table->unsignedBigInteger('to_line_id')->nullable();
                $table->unsignedBigInteger('asset_id');
                $table->unsignedBigInteger('product_id');
                $table->string('action', 24);
                $table->string('from_status', 16)->nullable();
                $table->string('to_status', 16)->nullable();
                $table->unsignedBigInteger('from_location_id')->nullable();
                $table->unsignedBigInteger('to_location_id')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->unique(['movement_id', 'asset_id']);
                $table->index(['family_id', 'asset_id']);
                $table->index(['family_id', 'movement_id']);
            });
        }

        $this->constraints();
        $this->sqliteChecks();
        $this->guards();
    }

    public function down(): void
    {
        $this->dropSqliteChecks();
        $this->dropGuards();
        Schema::dropIfExists('inventory_movement_assets');
        Schema::dropIfExists('inventory_assets');
        if (Schema::hasTable('inventory_products') && Schema::hasColumn('inventory_products', 'model')) {
            Schema::table('inventory_products', function (Blueprint $table) {
                $table->dropColumn('model');
            });
        }
        if (Schema::hasTable('inventory_products') && Schema::hasColumn('inventory_products', 'tracking_mode')) {
            Schema::table('inventory_products', function (Blueprint $table) {
                $table->dropColumn('tracking_mode');
            });
        }
    }

    private function constraints(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared('CREATE UNIQUE INDEX IF NOT EXISTS inventory_assets_serial_unique ON inventory_assets (family_id, product_id, serial_normalized) WHERE serial_normalized IS NOT NULL');
            DB::unprepared('CREATE UNIQUE INDEX IF NOT EXISTS inventory_assets_tag_unique ON inventory_assets (family_id, asset_tag_normalized) WHERE asset_tag_normalized IS NOT NULL');

            return;
        }
        if ($driver !== 'pgsql') {
            return;
        }
        DB::statement('ALTER TABLE inventory_products DROP CONSTRAINT IF EXISTS inventory_products_tracking_mode_check');
        DB::statement("ALTER TABLE inventory_products ADD CONSTRAINT inventory_products_tracking_mode_check CHECK (tracking_mode IN ('consumable', 'durable', 'asset'))");
        DB::statement('ALTER TABLE inventory_assets DROP CONSTRAINT IF EXISTS inventory_assets_product_fk');
        DB::statement('ALTER TABLE inventory_assets ADD CONSTRAINT inventory_assets_product_fk FOREIGN KEY (family_id, product_id) REFERENCES inventory_products (family_id, id)');
        DB::statement('ALTER TABLE inventory_assets DROP CONSTRAINT IF EXISTS inventory_assets_location_fk');
        DB::statement('ALTER TABLE inventory_assets ADD CONSTRAINT inventory_assets_location_fk FOREIGN KEY (family_id, location_id) REFERENCES inventory_locations (family_id, id)');
        DB::statement('ALTER TABLE inventory_assets DROP CONSTRAINT IF EXISTS inventory_assets_status_check');
        DB::statement("ALTER TABLE inventory_assets ADD CONSTRAINT inventory_assets_status_check CHECK (status IN ('active', 'storage', 'repair', 'retired', 'sold', 'disposed', 'lost'))");
        DB::statement('ALTER TABLE inventory_assets DROP CONSTRAINT IF EXISTS inventory_assets_condition_check');
        DB::statement("ALTER TABLE inventory_assets ADD CONSTRAINT inventory_assets_condition_check CHECK (condition IS NULL OR condition IN ('new', 'good', 'fair', 'poor', 'broken'))");
        DB::statement('ALTER TABLE inventory_assets DROP CONSTRAINT IF EXISTS inventory_assets_possession_check');
        DB::statement("ALTER TABLE inventory_assets ADD CONSTRAINT inventory_assets_possession_check CHECK ((status IN ('active', 'storage', 'repair', 'retired') AND location_id IS NOT NULL) OR (status IN ('sold', 'disposed', 'lost') AND location_id IS NULL))");
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS inventory_assets_serial_unique ON inventory_assets (family_id, product_id, serial_normalized) WHERE serial_normalized IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS inventory_assets_tag_unique ON inventory_assets (family_id, asset_tag_normalized) WHERE asset_tag_normalized IS NOT NULL');
        DB::statement('ALTER TABLE inventory_movement_assets DROP CONSTRAINT IF EXISTS inventory_movement_assets_movement_fk');
        DB::statement('ALTER TABLE inventory_movement_assets ADD CONSTRAINT inventory_movement_assets_movement_fk FOREIGN KEY (movement_id) REFERENCES inventory_movements (id)');
        DB::statement('ALTER TABLE inventory_movement_assets DROP CONSTRAINT IF EXISTS inventory_movement_assets_asset_fk');
        DB::statement('ALTER TABLE inventory_movement_assets ADD CONSTRAINT inventory_movement_assets_asset_fk FOREIGN KEY (family_id, asset_id) REFERENCES inventory_assets (family_id, id)');
    }

    private function guards(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS inventory_movement_assets_immutable_update
BEFORE UPDATE ON inventory_movement_assets
WHEN (
    SELECT CASE
        WHEN NOT EXISTS (SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'inventory_ledger_control') THEN 1
        ELSE (SELECT wipe FROM inventory_ledger_control WHERE id = 1) = 0
    END
)
BEGIN
    SELECT RAISE(ABORT, 'Posted inventory asset movements are immutable.');
END;
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER IF NOT EXISTS inventory_movement_assets_immutable_delete
BEFORE DELETE ON inventory_movement_assets
WHEN (
    SELECT CASE
        WHEN NOT EXISTS (SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'inventory_ledger_control') THEN 1
        ELSE (SELECT wipe FROM inventory_ledger_control WHERE id = 1) = 0
    END
)
BEGIN
    SELECT RAISE(ABORT, 'Posted inventory asset movements cannot be deleted.');
END;
SQL);

            return;
        }
        if ($driver !== 'pgsql') {
            return;
        }
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION inventory_movement_assets_guard_update() RETURNS trigger AS $$
BEGIN
    IF current_setting('familywell.ledger_wipe', true) = 'on'
        OR COALESCE((SELECT wipe FROM inventory_ledger_control WHERE id = 1), 0) = 1 THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'Posted inventory asset movements are immutable.';
END;
$$ LANGUAGE plpgsql;
DROP TRIGGER IF EXISTS inventory_movement_assets_immutable_update ON inventory_movement_assets;
CREATE TRIGGER inventory_movement_assets_immutable_update
BEFORE UPDATE ON inventory_movement_assets
FOR EACH ROW EXECUTE FUNCTION inventory_movement_assets_guard_update();
DROP TRIGGER IF EXISTS inventory_movement_assets_immutable_delete ON inventory_movement_assets;
CREATE TRIGGER inventory_movement_assets_immutable_delete
BEFORE DELETE ON inventory_movement_assets
FOR EACH ROW EXECUTE FUNCTION inventory_ledger_guard_delete();
SQL);
    }

    private function sqliteChecks(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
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

    private function dropSqliteChecks(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            return;
        }
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_products_tracking_mode_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_products_tracking_mode_update');
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_assets_status_insert');
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_assets_status_update');
    }

    private function dropGuards(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS inventory_movement_assets_immutable_update');
            DB::unprepared('DROP TRIGGER IF EXISTS inventory_movement_assets_immutable_delete');

            return;
        }
        if ($driver !== 'pgsql') {
            return;
        }
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_movement_assets_immutable_update ON inventory_movement_assets');
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_movement_assets_immutable_delete ON inventory_movement_assets');
        DB::unprepared('DROP FUNCTION IF EXISTS inventory_movement_assets_guard_update()');
    }
};
