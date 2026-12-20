<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Inventory\CatalogBackfill;

// P1 catalog foundation. Additive only. Legacy inventory_items.quantity stays the stock authority.
// No balances, batches, or movement ledger are created here.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->string('key', 40);
            $table->string('name', 40);
            $table->string('kind', 16); // count | fraction
            $table->unsignedTinyInteger('scale'); // 0 or 6
            $table->string('dimension', 16); // count | mass | volume | custom
            $table->decimal('canonical_factor', 20, 6)->nullable();
            $table->boolean('is_builtin')->default(false);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['family_id', 'key']);
            $table->unique(['family_id', 'id']);
        });

        Schema::table('inventory_locations', function (Blueprint $table) {
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->unsignedTinyInteger('depth')->default(1);
            $table->string('public_id', 32)->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->index(['family_id', 'parent_id']);
        });

        Schema::create('inventory_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('legacy_item_id')->nullable();
            $table->string('public_id', 32);
            $table->string('name');
            $table->string('name_key');
            $table->text('description')->nullable();
            $table->string('brand', 120)->nullable();
            $table->text('notes')->nullable();
            $table->string('category')->nullable();
            $table->string('image_path')->nullable();
            $table->unsignedBigInteger('stock_unit_id');
            $table->unsignedBigInteger('default_purchase_unit_id')->nullable();
            $table->unsignedBigInteger('default_package_id')->nullable();
            $table->decimal('purchase_to_stock', 20, 6)->nullable();
            $table->unsignedBigInteger('default_location_id')->nullable();
            $table->decimal('min_quantity', 20, 6)->default(0);
            $table->decimal('target_quantity', 20, 6)->nullable();
            $table->boolean('auto_replenish')->default(true);
            $table->string('shop')->nullable();
            $table->string('stock_state', 16)->default('uncounted'); // metadata only until P2
            $table->boolean('legacy_fractional_count')->default(false);
            $table->timestamp('units_locked_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['family_id', 'public_id']);
            $table->unique(['family_id', 'id']);
            $table->unique('legacy_item_id');
            $table->index(['family_id', 'name_key']);
            $table->index(['family_id', 'archived_at']);
        });

        Schema::create('inventory_product_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->string('name', 80);
            $table->unsignedBigInteger('purchase_unit_id');
            $table->decimal('stock_quantity', 20, 6);
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();
            $table->unique(['family_id', 'id']);
            $table->unique(['product_id', 'id']);
            $table->index(['family_id', 'product_id']);
        });

        Schema::create('inventory_product_barcodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('package_id')->nullable();
            $table->string('code_raw', 32);
            $table->string('format', 16);
            $table->string('gtin14', 14)->nullable();
            $table->timestamps();
            $table->index(['family_id', 'product_id']);
            $table->index(['product_id', 'package_id']);
        });

        Schema::table('inventory_items', function (Blueprint $table) {
            $table->unsignedBigInteger('product_id')->nullable();
            $table->index('product_id');
        });

        $this->constraints();
        CatalogBackfill::run();
    }

    public function down(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropIndex(['product_id']);
            $table->dropColumn('product_id');
        });
        Schema::dropIfExists('inventory_product_barcodes');
        Schema::dropIfExists('inventory_product_packages');
        Schema::dropIfExists('inventory_products');
        Schema::dropIfExists('inventory_units');
        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS inventory_locations_hierarchy_trg ON inventory_locations');
            DB::statement('DROP FUNCTION IF EXISTS inventory_locations_hierarchy()');
            DB::statement('DROP FUNCTION IF EXISTS inventory_default_package_same_product()');
            DB::statement('ALTER TABLE inventory_locations DROP CONSTRAINT IF EXISTS inventory_locations_parent_family_fk');
            DB::statement('ALTER TABLE inventory_locations DROP CONSTRAINT IF EXISTS inventory_locations_depth_check');
            DB::statement('DROP INDEX IF EXISTS inventory_locations_family_id_unique');
        }
        DB::statement('DROP INDEX IF EXISTS inventory_locations_family_public_id_unique');
        Schema::table('inventory_locations', function (Blueprint $table) {
            $table->dropIndex(['family_id', 'parent_id']);
            $table->dropColumn(['parent_id', 'depth', 'public_id', 'archived_at']);
        });
    }

    private function constraints(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        DB::statement('CREATE UNIQUE INDEX inventory_locations_family_public_id_unique ON inventory_locations (family_id, public_id)');
        DB::statement('CREATE UNIQUE INDEX inventory_product_barcodes_family_gtin14_unique ON inventory_product_barcodes (family_id, gtin14) WHERE gtin14 IS NOT NULL');

        if ($driver === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX inventory_locations_family_id_unique ON inventory_locations (family_id, id)');
            DB::statement('ALTER TABLE inventory_locations ADD CONSTRAINT inventory_locations_depth_check CHECK (depth BETWEEN 1 AND 3)');
            DB::statement('ALTER TABLE inventory_locations ADD CONSTRAINT inventory_locations_parent_family_fk FOREIGN KEY (family_id, parent_id) REFERENCES inventory_locations (family_id, id)');
            DB::statement('ALTER TABLE inventory_products ADD CONSTRAINT inventory_products_stock_unit_fk FOREIGN KEY (family_id, stock_unit_id) REFERENCES inventory_units (family_id, id)');
            DB::statement('ALTER TABLE inventory_products ADD CONSTRAINT inventory_products_purchase_unit_fk FOREIGN KEY (family_id, default_purchase_unit_id) REFERENCES inventory_units (family_id, id)');
            DB::statement('ALTER TABLE inventory_products ADD CONSTRAINT inventory_products_location_fk FOREIGN KEY (family_id, default_location_id) REFERENCES inventory_locations (family_id, id)');
            DB::statement('ALTER TABLE inventory_products ADD CONSTRAINT inventory_products_legacy_item_fk FOREIGN KEY (legacy_item_id) REFERENCES inventory_items (id) ON DELETE SET NULL');
            DB::statement('ALTER TABLE inventory_products ADD CONSTRAINT inventory_products_purchase_factor_check CHECK (purchase_to_stock IS NULL OR purchase_to_stock > 0)');
            DB::statement('ALTER TABLE inventory_product_packages ADD CONSTRAINT inventory_packages_product_fk FOREIGN KEY (family_id, product_id) REFERENCES inventory_products (family_id, id) ON DELETE CASCADE');
            DB::statement('ALTER TABLE inventory_product_packages ADD CONSTRAINT inventory_packages_unit_fk FOREIGN KEY (family_id, purchase_unit_id) REFERENCES inventory_units (family_id, id)');
            DB::statement('ALTER TABLE inventory_product_packages ADD CONSTRAINT inventory_packages_stock_quantity_check CHECK (stock_quantity > 0)');
            DB::statement('ALTER TABLE inventory_product_barcodes ADD CONSTRAINT inventory_barcodes_product_fk FOREIGN KEY (family_id, product_id) REFERENCES inventory_products (family_id, id) ON DELETE CASCADE');
            DB::statement('ALTER TABLE inventory_product_barcodes ADD CONSTRAINT inventory_barcodes_package_fk FOREIGN KEY (product_id, package_id) REFERENCES inventory_product_packages (product_id, id)');
            DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION inventory_locations_hierarchy() RETURNS trigger AS $$
DECLARE
  parent_depth smallint;
  parent_family bigint;
  walk bigint;
  steps int := 0;
BEGIN
  IF NEW.parent_id IS NULL THEN
    NEW.depth := 1;
    RETURN NEW;
  END IF;
  IF NEW.id IS NOT NULL AND NEW.parent_id = NEW.id THEN
    RAISE EXCEPTION 'location cycle';
  END IF;
  SELECT depth, family_id INTO parent_depth, parent_family FROM inventory_locations WHERE id = NEW.parent_id;
  IF parent_family IS DISTINCT FROM NEW.family_id THEN
    RAISE EXCEPTION 'cross-family parent';
  END IF;
  IF parent_depth IS NULL THEN
    RAISE EXCEPTION 'missing parent';
  END IF;
  NEW.depth := parent_depth + 1;
  IF NEW.depth > 3 THEN
    RAISE EXCEPTION 'location depth';
  END IF;
  walk := NEW.parent_id;
  WHILE walk IS NOT NULL LOOP
    steps := steps + 1;
    IF NEW.id IS NOT NULL AND walk = NEW.id THEN
      RAISE EXCEPTION 'location cycle';
    END IF;
    IF steps > 4 THEN
      RAISE EXCEPTION 'location cycle';
    END IF;
    SELECT parent_id INTO walk FROM inventory_locations WHERE id = walk;
  END LOOP;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;
SQL);
            DB::statement('CREATE TRIGGER inventory_locations_hierarchy_trg BEFORE INSERT OR UPDATE OF parent_id, family_id ON inventory_locations FOR EACH ROW EXECUTE FUNCTION inventory_locations_hierarchy()');
            DB::statement(<<<'SQL'
CREATE OR REPLACE FUNCTION inventory_default_package_same_product() RETURNS trigger AS $$
BEGIN
  IF NEW.default_package_id IS NULL THEN
    RETURN NEW;
  END IF;
  IF NOT EXISTS (
    SELECT 1 FROM inventory_product_packages p
    WHERE p.id = NEW.default_package_id AND p.product_id = NEW.id AND p.family_id = NEW.family_id
  ) THEN
    RAISE EXCEPTION 'default package must belong to the same product';
  END IF;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;
SQL);
            DB::statement('CREATE TRIGGER inventory_default_package_same_product_trg BEFORE INSERT OR UPDATE OF default_package_id ON inventory_products FOR EACH ROW EXECUTE FUNCTION inventory_default_package_same_product()');
        }
    }
};
