<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// FW-015 P3A: durable fill identity. Historical rows stay null. PostgreSQL and SQLite unique
// indexes treat NULL as distinct, so callers without a key remain compatible.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles_fuel_entries', function (Blueprint $table) {
            $table->string('idempotency_key', 80)->nullable()->after('created_by');
            $table->char('payload_hash', 64)->nullable()->after('idempotency_key');
            $table->unique(['family_id', 'idempotency_key'], 'vehicles_fuel_entries_family_idempotency');
        });
    }

    public function down(): void
    {
        Schema::table('vehicles_fuel_entries', function (Blueprint $table) {
            $table->dropUnique('vehicles_fuel_entries_family_idempotency');
            $table->dropColumn(['idempotency_key', 'payload_hash']);
        });
    }
};
