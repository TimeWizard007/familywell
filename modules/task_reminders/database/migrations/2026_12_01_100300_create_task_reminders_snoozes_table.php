<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FW-003 P1: per-user snooze window for an occurrence.
 * Does not alter tasks.due_date / due_time. While until_at is in the future, P2 suppresses that
 * user's scheduled deliveries for the occurrence and coalesces into one wake at until_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_reminders_snoozes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->constrained('tasks_tasks')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('occurrence_key', 16);
            $table->unsignedSmallInteger('duration_minutes');
            $table->timestamp('until_at');
            // Optional link to the snooze wake delivery row (filled when materialised).
            $table->foreignId('wake_delivery_id')->nullable()->constrained('task_reminders_deliveries')->nullOnDelete();
            $table->timestamps();

            $table->unique(['task_id', 'user_id', 'occurrence_key']);
            $table->index(['user_id', 'until_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_reminders_snoozes');
    }
};
