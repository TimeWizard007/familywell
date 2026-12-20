<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// FW-007 P2: explicit, reversible conversion of an existing Spend into a fuel-card fill.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles_fuel_entries', function (Blueprint $table) {
            $table->unsignedInteger('operating_minor')->nullable()->after('fx_status');
            $table->char('operating_currency', 3)->nullable()->after('operating_minor');
            $table->string('operating_fx_status', 16)->nullable()->after('operating_currency');
            $table->date('period_starts_on')->nullable()->after('operating_fx_status');
        });

        Schema::create('vehicles_fuel_conversions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('spend_id')->constrained('spending_spends')->cascadeOnDelete();
            $table->foreignId('fuel_entry_id')->constrained('vehicles_fuel_entries')->cascadeOnDelete();
            $table->foreignId('fuel_card_id')->constrained('vehicles_fuel_cards')->cascadeOnDelete();
            $table->foreignId('vehicle_id')->constrained('vehicles_vehicles')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('created_fill')->default(true);
            $table->boolean('spend_was_household_excluded')->default(false);
            $table->boolean('spend_count_in_monthly_was_null')->default(true);
            $table->boolean('spend_count_in_monthly_before')->nullable();
            $table->string('status', 16)->default('converted'); // converted | reversed
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->unique('spend_id');
            $table->index(['fuel_card_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicles_fuel_conversions');
        Schema::table('vehicles_fuel_entries', function (Blueprint $table) {
            $table->dropColumn(['operating_minor', 'operating_currency', 'operating_fx_status', 'period_starts_on']);
        });
    }
};
