<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Spending\SpendCategory;

// Adds a normalized name key and an archive timestamp. Existing rows are kept. When two names in one
// family normalize to the same key, the earliest row keeps its stored name and each later row gets a
// deterministic suffix. Nothing is merged or deleted. Expense category keys are not rewritten.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spending_categories', function (Blueprint $table) {
            $table->string('name_key')->nullable();
            $table->timestamp('archived_at')->nullable();
        });

        SpendCategory::backfillNameKeys();

        if (Schema::getConnection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE spending_categories ALTER COLUMN name_key SET NOT NULL');
        }

        Schema::table('spending_categories', function (Blueprint $table) {
            $table->unique(['family_id', 'name_key']);
        });
    }

    public function down(): void
    {
        Schema::table('spending_categories', function (Blueprint $table) {
            $table->dropUnique(['family_id', 'name_key']);
            $table->dropColumn(['name_key', 'archived_at']);
        });
    }
};
