<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Prefixed with the module id so modules:migrate's namespace guard accepts it.
        Schema::create('task_reminders_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            // One reminder per task; cascades away with the task (no orphans).
            $table->foreignId('task_id')->constrained('tasks_tasks')->cascadeOnDelete();
            // Minutes before the effective due instant (0 = at due). Max 30 days = 43200.
            $table->unsignedInteger('offset_minutes');
            // Occurrence key already claimed/notified (Y-m-d or Y-m-d\TH:i). Null = never sent for current due.
            $table->string('reminded_for', 16)->nullable();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();
            $table->unique('task_id');
            $table->index('family_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_reminders_rules');
    }
};
