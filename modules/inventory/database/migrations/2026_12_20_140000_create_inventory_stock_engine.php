<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Inventory\InventoryCutover;

// P2 stock engine. Additive only. Cutover reads the current inventory_items state, not a P1 snapshot.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->string('quantity_exact', 32)->nullable();
        });

        Schema::create('inventory_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->string('kind', 16); // undated | dated
            $table->date('expires_on')->nullable();
            $table->date('received_on')->nullable();
            $table->string('lot_code', 80)->nullable();
            $table->timestamps();
            $table->unique(['family_id', 'id']);
            $table->unique(['product_id', 'id']);
            $table->index(['family_id', 'product_id']);
            $table->index(['product_id', 'expires_on']);
        });

        Schema::create('inventory_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('location_id');
            $table->unsignedBigInteger('batch_id');
            $table->decimal('quantity', 20, 6);
            $table->timestamps();
            $table->unique(['product_id', 'location_id', 'batch_id']);
            $table->unique(['family_id', 'id']);
            $table->index(['family_id', 'product_id']);
            $table->index('location_id');
        });

        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->string('type', 16);
            $table->string('idempotency_key', 80);
            $table->string('payload_hash', 64);
            $table->unsignedBigInteger('reverses_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('package_id')->nullable();
            $table->decimal('conversion_quantity', 20, 6)->nullable();
            $table->string('note', 500)->nullable();
            $table->json('result')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['family_id', 'idempotency_key']);
            $table->unique('reverses_id');
            $table->unique(['family_id', 'id']);
            $table->unique(['product_id', 'id']);
            $table->index(['family_id', 'created_at']);
            $table->index(['product_id', 'created_at']);
        });

        Schema::create('inventory_movement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('movement_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('location_id');
            $table->unsignedBigInteger('batch_id');
            $table->decimal('delta', 20, 6);
            $table->unsignedInteger('ordinal');
            $table->unique(['movement_id', 'ordinal']);
            $table->index(['movement_id', 'ordinal']);
        });

        $this->constraints();
        InventoryCutover::run();
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movement_lines');
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('inventory_balances');
        Schema::dropIfExists('inventory_batches');
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropColumn('quantity_exact');
        });
    }

    private function constraints(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        DB::statement("CREATE UNIQUE INDEX inventory_batches_one_undated ON inventory_batches (product_id) WHERE kind = 'undated'");

        if ($driver === 'sqlite') {
            return;
        }

        if ($driver !== 'pgsql') {
            return;
        }

        DB::statement("ALTER TABLE inventory_batches ADD CONSTRAINT inventory_batches_kind_check CHECK (kind IN ('undated', 'dated'))");
        DB::statement("ALTER TABLE inventory_batches ADD CONSTRAINT inventory_batches_expiry_check CHECK ((kind = 'undated' AND expires_on IS NULL) OR (kind = 'dated' AND expires_on IS NOT NULL))");
        DB::statement('ALTER TABLE inventory_batches ADD CONSTRAINT inventory_batches_product_fk FOREIGN KEY (family_id, product_id) REFERENCES inventory_products (family_id, id)');
        DB::statement('ALTER TABLE inventory_balances ADD CONSTRAINT inventory_balances_qty_check CHECK (quantity >= 0)');
        DB::statement('ALTER TABLE inventory_balances ADD CONSTRAINT inventory_balances_product_fk FOREIGN KEY (family_id, product_id) REFERENCES inventory_products (family_id, id)');
        DB::statement('ALTER TABLE inventory_balances ADD CONSTRAINT inventory_balances_location_fk FOREIGN KEY (family_id, location_id) REFERENCES inventory_locations (family_id, id)');
        DB::statement('ALTER TABLE inventory_balances ADD CONSTRAINT inventory_balances_batch_fk FOREIGN KEY (product_id, batch_id) REFERENCES inventory_batches (product_id, id)');
        DB::statement("ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_type_check CHECK (type IN ('opening', 'receipt', 'consume', 'transfer', 'waste', 'correct', 'reconcile', 'reverse'))");
        DB::statement('ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_product_fk FOREIGN KEY (family_id, product_id) REFERENCES inventory_products (family_id, id)');
        DB::statement('ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_reverses_fk FOREIGN KEY (reverses_id) REFERENCES inventory_movements (id)');
        DB::statement('ALTER TABLE inventory_movements ADD CONSTRAINT inventory_movements_package_fk FOREIGN KEY (package_id) REFERENCES inventory_product_packages (id)');
        DB::statement('ALTER TABLE inventory_movement_lines ADD CONSTRAINT inventory_movement_lines_delta_check CHECK (delta <> 0)');
        DB::statement('ALTER TABLE inventory_movement_lines ADD CONSTRAINT inventory_movement_lines_movement_fk FOREIGN KEY (family_id, movement_id) REFERENCES inventory_movements (family_id, id) ON DELETE RESTRICT');
        DB::statement('ALTER TABLE inventory_movement_lines ADD CONSTRAINT inventory_movement_lines_product_movement_fk FOREIGN KEY (product_id, movement_id) REFERENCES inventory_movements (product_id, id)');
        DB::statement('ALTER TABLE inventory_movement_lines ADD CONSTRAINT inventory_movement_lines_product_fk FOREIGN KEY (family_id, product_id) REFERENCES inventory_products (family_id, id)');
        DB::statement('ALTER TABLE inventory_movement_lines ADD CONSTRAINT inventory_movement_lines_location_fk FOREIGN KEY (family_id, location_id) REFERENCES inventory_locations (family_id, id)');
        DB::statement('ALTER TABLE inventory_movement_lines ADD CONSTRAINT inventory_movement_lines_batch_fk FOREIGN KEY (product_id, batch_id) REFERENCES inventory_batches (product_id, id)');
    }
};
