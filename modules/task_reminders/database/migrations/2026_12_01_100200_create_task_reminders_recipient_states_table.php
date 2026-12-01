<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FW-003 P1: per-recipient delivery state (sent / suppressed while snoozed / skipped / cancelled).
 * Authorization and wantsPush remain evaluated at send time in P2+; this table only records outcomes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_reminders_recipient_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('delivery_id')->constrained('task_reminders_deliveries')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // pending | sent | skipped | suppressed | cancelled
            $table->string('status', 16)->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['delivery_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_reminders_recipient_states');
    }
};
