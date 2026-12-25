<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// FW-012 P4: explicit fuel-card visibility. Existing cards stay family-visible.
// New rows default to private. IDs, creators, assignees, periods, fills and archives stay unchanged.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles_fuel_cards', function (Blueprint $table) {
            $table->string('visibility', 16)->default('private')->after('created_by');
            $table->index(['family_id', 'visibility', 'archived_at']);
        });

        DB::table('vehicles_fuel_cards')->update(['visibility' => 'family']);
    }

    public function down(): void
    {
        Schema::table('vehicles_fuel_cards', function (Blueprint $table) {
            $table->dropIndex(['family_id', 'visibility', 'archived_at']);
            $table->dropColumn('visibility');
        });
    }
};
