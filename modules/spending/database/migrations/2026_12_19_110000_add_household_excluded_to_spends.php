<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// FW-007 P2: employer-funded fuel conversions keep the original Spend identity but must leave every
// household total and balance. count_in_monthly=false is not enough: list totals and settle-up still
// sum those rows. Default false preserves every existing expense.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spending_spends', function (Blueprint $table) {
            $table->boolean('household_excluded')->default(false)->after('count_in_monthly');
            $table->index(['family_id', 'household_excluded']);
        });
    }

    public function down(): void
    {
        Schema::table('spending_spends', function (Blueprint $table) {
            $table->dropIndex(['family_id', 'household_excluded']);
            $table->dropColumn('household_excluded');
        });
    }
};
