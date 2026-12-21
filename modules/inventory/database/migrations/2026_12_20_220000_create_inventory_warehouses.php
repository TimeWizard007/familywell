<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Inventory\InventoryWarehouseCatalog;

// P2 warehouses. Additive only. Stock quantities stay on inventory_balances.
// Down detaches warehouse columns after restoring nothing about quantities.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('inventory_warehouses')) {
            Schema::create('inventory_warehouses', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_id')->constrained()->cascadeOnDelete();
                $table->string('public_id', 32);
                $table->string('key', 40)->nullable();
                $table->string('name', 80);
                $table->string('name_key', 80);
                $table->text('description')->nullable();
                $table->string('icon', 40)->nullable();
                $table->string('color', 16)->nullable();
                $table->unsignedInteger('position')->default(0);
                $table->boolean('is_default')->default(false);
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();
                $table->unique(['family_id', 'id']);
                $table->unique(['family_id', 'name_key']);
                $table->unique('public_id');
                $table->index(['family_id', 'position']);
            });
        }

        if (! Schema::hasTable('inventory_warehouse_migrations')) {
            Schema::create('inventory_warehouse_migrations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_id')->constrained()->cascadeOnDelete();
                $table->unsignedInteger('version');
                $table->string('status', 32);
                $table->json('exceptions')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->unique('family_id');
            });
        }

        if (! Schema::hasTable('inventory_warehouse_migration_journal')) {
            Schema::create('inventory_warehouse_migration_journal', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_id')->constrained()->cascadeOnDelete();
                $table->string('action', 32);
                $table->json('payload');
                $table->timestamps();
                $table->index(['family_id', 'action']);
            });
        }

        if (Schema::hasTable('inventory_locations') && ! Schema::hasColumn('inventory_locations', 'warehouse_id')) {
            Schema::table('inventory_locations', function (Blueprint $table) {
                $table->unsignedBigInteger('warehouse_id')->nullable();
                $table->index(['family_id', 'warehouse_id']);
            });
        }

        if (Schema::hasTable('inventory_movement_lines') && ! Schema::hasColumn('inventory_movement_lines', 'warehouse_id')) {
            Schema::table('inventory_movement_lines', function (Blueprint $table) {
                $table->unsignedBigInteger('warehouse_id')->nullable();
                $table->index(['family_id', 'warehouse_id']);
            });
        }

        $this->constraints();
        InventoryWarehouseCatalog::migrateReadyFamilies();
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_warehouse_migration_journal')) {
            $familyIds = Schema::hasTable('families') ? DB::table('families')->pluck('id') : collect();
            foreach ($familyIds as $familyId) {
                InventoryWarehouseCatalog::rollbackFamily((int) $familyId);
            }
        }

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS inventory_locations_warehouse_trg ON inventory_locations');
            DB::statement('DROP FUNCTION IF EXISTS inventory_locations_warehouse()');
            DB::statement('ALTER TABLE inventory_locations DROP CONSTRAINT IF EXISTS inventory_locations_warehouse_fk');
            DB::statement('ALTER TABLE inventory_movement_lines DROP CONSTRAINT IF EXISTS inventory_movement_lines_warehouse_fk');
            DB::statement('DROP INDEX IF EXISTS inventory_warehouses_one_default');
            DB::statement('ALTER TABLE inventory_warehouses DROP CONSTRAINT IF EXISTS inventory_warehouses_default_not_archived');
        }

        if (Schema::hasTable('inventory_movement_lines') && Schema::hasColumn('inventory_movement_lines', 'warehouse_id')) {
            Schema::table('inventory_movement_lines', function (Blueprint $table) {
                $table->dropIndex(['family_id', 'warehouse_id']);
                $table->dropColumn('warehouse_id');
            });
        }
        if (Schema::hasTable('inventory_locations') && Schema::hasColumn('inventory_locations', 'warehouse_id')) {
            Schema::table('inventory_locations', function (Blueprint $table) {
                $table->dropIndex(['family_id', 'warehouse_id']);
                $table->dropColumn('warehouse_id');
            });
        }
        Schema::dropIfExists('inventory_warehouse_migration_journal');
        Schema::dropIfExists('inventory_warehouse_migrations');
        Schema::dropIfExists('inventory_warehouses');
    }

    private function constraints(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS inventory_warehouses_one_default ON inventory_warehouses (family_id) WHERE is_default AND archived_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS inventory_warehouses_family_key ON inventory_warehouses (family_id, key) WHERE key IS NOT NULL');

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE inventory_warehouses DROP CONSTRAINT IF EXISTS inventory_warehouses_default_not_archived');
            DB::statement('ALTER TABLE inventory_warehouses ADD CONSTRAINT inventory_warehouses_default_not_archived CHECK (NOT (is_default AND archived_at IS NOT NULL))');
            DB::statement('ALTER TABLE inventory_locations DROP CONSTRAINT IF EXISTS inventory_locations_warehouse_fk');
            DB::statement('ALTER TABLE inventory_locations ADD CONSTRAINT inventory_locations_warehouse_fk FOREIGN KEY (family_id, warehouse_id) REFERENCES inventory_warehouses (family_id, id)');
            if (Schema::hasTable('inventory_movement_lines')) {
                DB::statement('ALTER TABLE inventory_movement_lines DROP CONSTRAINT IF EXISTS inventory_movement_lines_warehouse_fk');
                DB::statement('ALTER TABLE inventory_movement_lines ADD CONSTRAINT inventory_movement_lines_warehouse_fk FOREIGN KEY (family_id, warehouse_id) REFERENCES inventory_warehouses (family_id, id)');
            }
            DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION inventory_locations_warehouse() RETURNS trigger AS $$
DECLARE
  parent_warehouse bigint;
  parent_family bigint;
BEGIN
  IF NEW.warehouse_id IS NULL THEN
    RAISE EXCEPTION 'location warehouse required';
  END IF;
  IF NOT EXISTS (
    SELECT 1 FROM inventory_warehouses w
    WHERE w.id = NEW.warehouse_id AND w.family_id = NEW.family_id
  ) THEN
    RAISE EXCEPTION 'cross-family warehouse';
  END IF;
  IF NEW.parent_id IS NOT NULL THEN
    SELECT warehouse_id, family_id INTO parent_warehouse, parent_family
    FROM inventory_locations WHERE id = NEW.parent_id;
    IF parent_family IS DISTINCT FROM NEW.family_id THEN
      RAISE EXCEPTION 'cross-family parent';
    END IF;
    IF parent_warehouse IS DISTINCT FROM NEW.warehouse_id THEN
      RAISE EXCEPTION 'cross-warehouse parent';
    END IF;
  END IF;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;
SQL);
            DB::statement('DROP TRIGGER IF EXISTS inventory_locations_warehouse_trg ON inventory_locations');
            DB::statement('CREATE TRIGGER inventory_locations_warehouse_trg BEFORE INSERT OR UPDATE OF parent_id, family_id, warehouse_id ON inventory_locations FOR EACH ROW EXECUTE FUNCTION inventory_locations_warehouse()');
        }
    }
};
