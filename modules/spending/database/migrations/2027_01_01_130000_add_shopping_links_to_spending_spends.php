<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Optional Shopping list and shop associations on an expense. No cross-module foreign keys:
// Spending stays usable when Shopping is off, and rename, merge, trash or deletion must not
// rewrite historical store names or amounts. idempotency_key stops a repeated Finish shopping
// from creating a second expense.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spending_spends', function (Blueprint $table) {
            $table->unsignedBigInteger('shopping_list_id')->nullable()->after('store');
            $table->string('shopping_list_name', 120)->nullable()->after('shopping_list_id');
            $table->unsignedBigInteger('shopping_shop_id')->nullable()->after('shopping_list_name');
            $table->string('shopping_shop_name', 120)->nullable()->after('shopping_shop_id');
            $table->string('idempotency_key', 80)->nullable()->after('shopping_shop_name');
            $table->index('shopping_list_id');
            $table->index('shopping_shop_id');
            $table->unique(['family_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        Schema::table('spending_spends', function (Blueprint $table) {
            $table->dropUnique(['family_id', 'idempotency_key']);
            $table->dropIndex(['shopping_list_id']);
            $table->dropIndex(['shopping_shop_id']);
            $table->dropColumn([
                'shopping_list_id',
                'shopping_list_name',
                'shopping_shop_id',
                'shopping_shop_name',
                'idempotency_key',
            ]);
        });
    }
};
