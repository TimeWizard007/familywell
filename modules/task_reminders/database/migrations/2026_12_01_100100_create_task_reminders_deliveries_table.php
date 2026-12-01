<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FW-003 P1: multi-identity delivery ledger (shared series slots + per-user snooze wakes).
 * P1 does not change the tick; rows are backfilled from reminded_for so P2 will not re-send.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_reminders_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->constrained('tasks_tasks')->cascadeOnDelete();
            $table->foreignId('rule_id')->constrained('task_reminders_rules')->cascadeOnDelete();
            // Same shape as ReminderRule::occurrenceKey (Y-m-d or Y-m-d\TH:i).
            $table->string('occurrence_key', 16);
            // pre | due | overdue | snooze
            $table->string('series', 16);
            $table->unsignedSmallInteger('seq')->default(0);
            // Null = shared series slot; set for per-user snooze wake rows.
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('delivery_key', 96);
            $table->timestamp('fire_at');
            // pending | sent | skipped | cancelled — aggregate; per-user detail in recipient_states.
            $table->string('status', 16)->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique('delivery_key');
            $table->index(['status', 'fire_at']);
            $table->index(['task_id', 'occurrence_key']);
            $table->index(['rule_id', 'series', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_reminders_deliveries');
    }
};
