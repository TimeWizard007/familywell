<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// FW-016 P2: standalone fuel-card usage, separate from vehicle refueling. Historical fills stay as
// stored. A usage may optionally link to one fill when vehicle, volume and mileage are all present.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles_fuel_card_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fuel_card_id')->constrained('vehicles_fuel_cards')->cascadeOnDelete();
            $table->date('used_on');
            $table->decimal('cost', 12, 2)->nullable();
            $table->char('currency', 3)->nullable();
            $table->unsignedInteger('cost_minor')->nullable();
            $table->unsignedInteger('settled_money_minor')->nullable();
            $table->decimal('fx_rate', 16, 8)->nullable();
            $table->string('fx_status', 16)->nullable();
            $table->string('volume_unit', 8)->nullable();
            $table->string('volume_quantity', 24)->nullable();
            $table->unsignedBigInteger('volume_nl')->nullable();
            $table->decimal('liters', 8, 2)->nullable();
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles_vehicles')->nullOnDelete();
            $table->unsignedInteger('mileage')->nullable();
            $table->string('station', 120)->nullable();
            $table->string('note', 255)->nullable();
            $table->string('funding_source', 24)->nullable();
            $table->date('period_starts_on')->nullable();
            $table->foreignId('fuel_entry_id')->nullable()->constrained('vehicles_fuel_entries')->nullOnDelete();
            $table->foreignId('spend_id')->nullable()->constrained('spending_spends')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 80)->nullable();
            $table->char('payload_hash', 64)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['family_id', 'idempotency_key'], 'vehicles_fuel_card_usages_family_idempotency');
            $table->unique('fuel_entry_id');
            $table->index(['fuel_card_id', 'used_on']);
            $table->index(['vehicle_id', 'used_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicles_fuel_card_usages');
    }
};
