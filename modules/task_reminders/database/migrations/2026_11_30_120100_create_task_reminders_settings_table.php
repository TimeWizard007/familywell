<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Family-local hour for date-only task reminders (when due_time is null). Default 09:00.
        Schema::create('task_reminders_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('send_hour')->default(9);
            $table->timestamps();
            $table->unique('family_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_reminders_settings');
    }
};
