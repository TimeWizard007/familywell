<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Optional catalog link. Plain id, no cross-module FK: shopping migrates independently of inventory,
// and historical free-text items stay unlinked. The receipt workflow is not activated in P1.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopping_items', function (Blueprint $table) {
            $table->unsignedBigInteger('inventory_product_id')->nullable();
            $table->index('inventory_product_id');
        });
    }

    public function down(): void
    {
        Schema::table('shopping_items', function (Blueprint $table) {
            $table->dropIndex(['inventory_product_id']);
            $table->dropColumn('inventory_product_id');
        });
    }
};
