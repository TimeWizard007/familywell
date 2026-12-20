<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// FW-007 P1: fuel cards, billing-period snapshots, current-period allowance adjustments, and nullable
// fill columns for later refuel integration. Additive only — existing fills keep litres/cost as stored.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles_fuel_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->string('icon', 40)->default('fuel');
            $table->string('color', 7);
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles_vehicles')->nullOnDelete();
            $table->timestamp('archived_at')->nullable();
            $table->char('currency', 3);
            $table->string('volume_unit', 8); // l | us_gal | imp_gal
            $table->string('funding_source', 16); // personal | employer
            $table->unsignedTinyInteger('billing_start_day')->default(1);
            $table->unsignedBigInteger('money_limit_minor')->nullable();
            $table->unsignedBigInteger('volume_limit_nl')->nullable();
            $table->boolean('rollover_money')->default(false);
            $table->boolean('rollover_volume')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['family_id', 'archived_at']);
            $table->index('assigned_user_id');
        });

        Schema::create('vehicles_fuel_card_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fuel_card_id')->constrained('vehicles_fuel_cards')->cascadeOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            // Snapshot taken when the period is opened, not only when it closes.
            $table->unsignedTinyInteger('billing_start_day');
            $table->unsignedBigInteger('money_limit_minor')->nullable();
            $table->unsignedBigInteger('volume_limit_nl')->nullable();
            $table->boolean('rollover_money');
            $table->boolean('rollover_volume');
            $table->char('currency', 3);
            $table->string('volume_unit', 8);
            $table->string('funding_source', 16);
            $table->unsignedBigInteger('rollover_in_money_minor')->default(0);
            $table->unsignedBigInteger('rollover_in_volume_nl')->default(0);
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['fuel_card_id', 'starts_on']);
            $table->index(['fuel_card_id', 'ends_on']);
            $table->index(['family_id', 'starts_on']);
        });

        Schema::create('vehicles_fuel_card_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fuel_card_id')->constrained('vehicles_fuel_cards')->cascadeOnDelete();
            $table->foreignId('period_id')->constrained('vehicles_fuel_card_periods')->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('money_limit_minor_before')->nullable();
            $table->unsignedBigInteger('money_limit_minor_after')->nullable();
            $table->unsignedBigInteger('volume_limit_nl_before')->nullable();
            $table->unsignedBigInteger('volume_limit_nl_after')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamps();

            $table->index(['period_id', 'id']);
        });

        Schema::table('vehicles_fuel_entries', function (Blueprint $table) {
            $table->foreignId('fuel_card_id')->nullable()->after('vehicle_id')
                ->constrained('vehicles_fuel_cards')->nullOnDelete();
            $table->string('funding_source', 24)->nullable()->after('fuel_card_id');
            $table->char('currency', 3)->nullable()->after('cost');
            $table->string('volume_unit', 8)->nullable()->after('liters');
            $table->string('volume_quantity', 24)->nullable()->after('volume_unit');
            $table->unsignedBigInteger('volume_nl')->nullable()->after('volume_quantity');
            $table->unsignedInteger('cost_minor')->nullable()->after('currency');
            $table->unsignedInteger('settled_money_minor')->nullable()->after('cost_minor');
            $table->decimal('fx_rate', 16, 8)->nullable()->after('settled_money_minor');
            $table->string('fx_status', 16)->nullable()->after('fx_rate');
            $table->index(['fuel_card_id', 'filled_on']);
        });
    }

    public function down(): void
    {
        Schema::table('vehicles_fuel_entries', function (Blueprint $table) {
            $table->dropIndex(['fuel_card_id', 'filled_on']);
            $table->dropConstrainedForeignId('fuel_card_id');
            $table->dropColumn([
                'funding_source', 'currency', 'volume_unit', 'volume_quantity', 'volume_nl',
                'cost_minor', 'settled_money_minor', 'fx_rate', 'fx_status',
            ]);
        });
        Schema::dropIfExists('vehicles_fuel_card_adjustments');
        Schema::dropIfExists('vehicles_fuel_card_periods');
        Schema::dropIfExists('vehicles_fuel_cards');
    }
};
