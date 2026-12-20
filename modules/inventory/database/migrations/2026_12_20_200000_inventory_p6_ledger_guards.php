<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// P6: posted ledger rows stay append-only. The first result fill is the only allowed header update.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_ledger_control', function ($table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedTinyInteger('wipe')->default(0);
        });
        DB::table('inventory_ledger_control')->insert(['id' => 1, 'wipe' => 0]);

        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared(<<<'SQL'
CREATE TRIGGER inventory_movements_immutable_update
BEFORE UPDATE ON inventory_movements
FOR EACH ROW
WHEN (SELECT wipe FROM inventory_ledger_control WHERE id = 1) = 0
    AND NOT (OLD.result IS NULL AND NEW.result IS NOT NULL
    AND NEW.family_id = OLD.family_id
    AND NEW.product_id = OLD.product_id
    AND NEW.type = OLD.type
    AND NEW.idempotency_key = OLD.idempotency_key
    AND NEW.payload_hash = OLD.payload_hash
    AND IFNULL(NEW.reverses_id, -1) = IFNULL(OLD.reverses_id, -1)
    AND IFNULL(NEW.user_id, -1) = IFNULL(OLD.user_id, -1)
    AND IFNULL(NEW.package_id, -1) = IFNULL(OLD.package_id, -1)
    AND IFNULL(NEW.conversion_quantity, '') = IFNULL(OLD.conversion_quantity, '')
    AND IFNULL(NEW.note, '') = IFNULL(OLD.note, '')
    AND NEW.created_at = OLD.created_at)
BEGIN
    SELECT RAISE(ABORT, 'Posted inventory movements are immutable.');
END;
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER inventory_movements_immutable_delete
BEFORE DELETE ON inventory_movements
WHEN (SELECT wipe FROM inventory_ledger_control WHERE id = 1) = 0
BEGIN
    SELECT RAISE(ABORT, 'Posted inventory movements cannot be deleted.');
END;
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER inventory_movement_lines_immutable_update
BEFORE UPDATE ON inventory_movement_lines
WHEN (SELECT wipe FROM inventory_ledger_control WHERE id = 1) = 0
BEGIN
    SELECT RAISE(ABORT, 'Posted inventory movement lines are immutable.');
END;
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER inventory_movement_lines_immutable_delete
BEFORE DELETE ON inventory_movement_lines
WHEN (SELECT wipe FROM inventory_ledger_control WHERE id = 1) = 0
BEGIN
    SELECT RAISE(ABORT, 'Posted inventory movement lines cannot be deleted.');
END;
SQL);

            return;
        }

        if ($driver !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION inventory_movements_guard_update() RETURNS trigger AS $$
BEGIN
    IF current_setting('familywell.ledger_wipe', true) = 'on'
        OR COALESCE((SELECT wipe FROM inventory_ledger_control WHERE id = 1), 0) = 1 THEN
        RETURN NEW;
    END IF;
    IF OLD.result IS NULL AND NEW.result IS NOT NULL
        AND NEW.family_id = OLD.family_id
        AND NEW.product_id = OLD.product_id
        AND NEW.type = OLD.type
        AND NEW.idempotency_key = OLD.idempotency_key
        AND NEW.payload_hash = OLD.payload_hash
        AND NEW.reverses_id IS NOT DISTINCT FROM OLD.reverses_id
        AND NEW.user_id IS NOT DISTINCT FROM OLD.user_id
        AND NEW.package_id IS NOT DISTINCT FROM OLD.package_id
        AND NEW.conversion_quantity IS NOT DISTINCT FROM OLD.conversion_quantity
        AND NEW.note IS NOT DISTINCT FROM OLD.note
        AND NEW.created_at = OLD.created_at THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'Posted inventory movements are immutable.';
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER inventory_movements_immutable_update
BEFORE UPDATE ON inventory_movements
FOR EACH ROW EXECUTE FUNCTION inventory_movements_guard_update();
CREATE OR REPLACE FUNCTION inventory_ledger_guard_delete() RETURNS trigger AS $$
BEGIN
    IF current_setting('familywell.ledger_wipe', true) = 'on'
        OR COALESCE((SELECT wipe FROM inventory_ledger_control WHERE id = 1), 0) = 1 THEN
        RETURN OLD;
    END IF;
    RAISE EXCEPTION 'Posted inventory ledger rows cannot be deleted.';
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER inventory_movements_immutable_delete
BEFORE DELETE ON inventory_movements
FOR EACH ROW EXECUTE FUNCTION inventory_ledger_guard_delete();
CREATE OR REPLACE FUNCTION inventory_movement_lines_guard_update() RETURNS trigger AS $$
BEGIN
    IF current_setting('familywell.ledger_wipe', true) = 'on'
        OR COALESCE((SELECT wipe FROM inventory_ledger_control WHERE id = 1), 0) = 1 THEN
        RETURN NEW;
    END IF;
    RAISE EXCEPTION 'Posted inventory movement lines are immutable.';
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER inventory_movement_lines_immutable_update
BEFORE UPDATE ON inventory_movement_lines
FOR EACH ROW EXECUTE FUNCTION inventory_movement_lines_guard_update();
CREATE TRIGGER inventory_movement_lines_immutable_delete
BEFORE DELETE ON inventory_movement_lines
FOR EACH ROW EXECUTE FUNCTION inventory_ledger_guard_delete();
SQL);
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        Schema::dropIfExists('inventory_ledger_control');
        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS inventory_movements_immutable_update');
            DB::unprepared('DROP TRIGGER IF EXISTS inventory_movements_immutable_delete');
            DB::unprepared('DROP TRIGGER IF EXISTS inventory_movement_lines_immutable_update');
            DB::unprepared('DROP TRIGGER IF EXISTS inventory_movement_lines_immutable_delete');

            return;
        }
        if ($driver !== 'pgsql') {
            return;
        }
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_movements_immutable_update ON inventory_movements');
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_movements_immutable_delete ON inventory_movements');
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_movement_lines_immutable_update ON inventory_movement_lines');
        DB::unprepared('DROP TRIGGER IF EXISTS inventory_movement_lines_immutable_delete ON inventory_movement_lines');
        DB::unprepared('DROP FUNCTION IF EXISTS inventory_movements_guard_update()');
        DB::unprepared('DROP FUNCTION IF EXISTS inventory_movement_lines_guard_update()');
        DB::unprepared('DROP FUNCTION IF EXISTS inventory_ledger_guard_delete()');
    }
};
