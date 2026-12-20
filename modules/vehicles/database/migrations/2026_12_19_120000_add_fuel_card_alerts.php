<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// FW-007 P3: per-card notification preferences and a durable threshold ledger.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles_fuel_cards', function (Blueprint $table) {
            $table->boolean('notify_enabled')->default(true)->after('rollover_volume');
            $table->boolean('notify_80')->default(true)->after('notify_enabled');
            $table->boolean('notify_90')->default(true)->after('notify_80');
            $table->boolean('notify_100')->default(true)->after('notify_90');
            $table->boolean('notify_exceeded')->default(true)->after('notify_100');
            $table->boolean('notify_renewed')->default(true)->after('notify_exceeded');
            $table->boolean('notify_pre_renewal')->default(true)->after('notify_renewed');
        });

        Schema::create('vehicles_fuel_card_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fuel_card_id')->constrained('vehicles_fuel_cards')->cascadeOnDelete();
            $table->foreignId('period_id')->constrained('vehicles_fuel_card_periods')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->string('identity', 40); // money:80 | volume:exceeded | renewal | pre_renewal
            $table->string('status', 16)->default('claimed'); // claimed | sent | failed
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->timestamps();

            $table->unique(['fuel_card_id', 'period_id', 'recipient_id', 'identity'], 'fuel_card_alert_once');
            $table->index(['status', 'claimed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicles_fuel_card_alerts');
        Schema::table('vehicles_fuel_cards', function (Blueprint $table) {
            $table->dropColumn([
                'notify_enabled', 'notify_80', 'notify_90', 'notify_100',
                'notify_exceeded', 'notify_renewed', 'notify_pre_renewal',
            ]);
        });
    }
};
