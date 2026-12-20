<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// P3 shopping receipts. Additive only. Historical purchased shopping rows are not converted into stock.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_settings', function (Blueprint $table) {
            $table->boolean('auto_receive')->default(false);
        });

        Schema::create('inventory_shopping_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('shopping_item_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedInteger('occurrence_no');
            $table->timestamp('bought_at');
            $table->string('purchased_quantity', 32)->nullable();
            $table->string('purchased_unit', 40)->nullable();
            $table->unsignedBigInteger('package_id')->nullable();
            $table->decimal('conversion_quantity', 20, 6)->nullable();
            $table->decimal('purchased_stock_quantity', 20, 6)->nullable();
            $table->decimal('confirmed_stock_quantity', 20, 6)->nullable();
            $table->decimal('received_stock_quantity', 20, 6)->default(0);
            $table->string('status', 16);
            $table->boolean('auto_pending')->default(false);
            $table->timestamps();
            $table->unique(['shopping_item_id', 'occurrence_no']);
            $table->unique(['family_id', 'id']);
            $table->index(['family_id', 'status']);
            $table->index(['product_id', 'status']);
            $table->index(['shopping_item_id', 'status']);
        });

        Schema::create('inventory_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('occurrence_id');
            $table->unsignedBigInteger('movement_id');
            $table->decimal('quantity_stock', 20, 6);
            $table->string('idempotency_key', 80);
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
            $table->unique(['occurrence_id', 'idempotency_key']);
            $table->unique('movement_id');
            $table->index(['family_id', 'occurrence_id']);
        });

        $this->linkOpenReplenishmentRows();
        $this->constraints();
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_receipts');
        Schema::dropIfExists('inventory_shopping_occurrences');
        Schema::table('inventory_settings', function (Blueprint $table) {
            $table->dropColumn('auto_receive');
        });
    }

    private function linkOpenReplenishmentRows(): void
    {
        if (! Schema::hasTable('inventory_items') || ! Schema::hasColumn('shopping_items', 'inventory_product_id')) {
            return;
        }

        $links = DB::table('inventory_items')
            ->whereNotNull('shopping_item_id')
            ->whereNotNull('product_id')
            ->get(['shopping_item_id', 'product_id']);

        foreach ($links as $link) {
            DB::table('shopping_items')
                ->where('id', $link->shopping_item_id)
                ->whereNull('inventory_product_id')
                ->update(['inventory_product_id' => $link->product_id]);
        }
    }

    private function constraints(): void
    {
        $driver = Schema::getConnection()->getDriverName();
        if ($driver === 'sqlite') {
            return;
        }
        if ($driver !== 'pgsql') {
            return;
        }

        DB::statement("ALTER TABLE inventory_shopping_occurrences ADD CONSTRAINT inventory_occurrences_status_check CHECK (status IN ('pending', 'partial', 'complete', 'cancelled'))");
        DB::statement('ALTER TABLE inventory_shopping_occurrences ADD CONSTRAINT inventory_occurrences_received_check CHECK (received_stock_quantity >= 0)');
        DB::statement('ALTER TABLE inventory_shopping_occurrences ADD CONSTRAINT inventory_occurrences_product_fk FOREIGN KEY (family_id, product_id) REFERENCES inventory_products (family_id, id)');
        DB::statement('ALTER TABLE inventory_receipts ADD CONSTRAINT inventory_receipts_qty_check CHECK (quantity_stock > 0)');
        DB::statement('ALTER TABLE inventory_receipts ADD CONSTRAINT inventory_receipts_occurrence_fk FOREIGN KEY (family_id, occurrence_id) REFERENCES inventory_shopping_occurrences (family_id, id)');
        DB::statement('ALTER TABLE inventory_receipts ADD CONSTRAINT inventory_receipts_movement_fk FOREIGN KEY (family_id, movement_id) REFERENCES inventory_movements (family_id, id)');
    }
};
