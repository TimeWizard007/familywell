<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Optional wall-clock due time (H:i), same shape as calendar_events.start_time. Null = date-only (existing behaviour).
// Cleared automatically when due_date is cleared (Task::saving).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks_tasks', function (Blueprint $table) {
            $table->string('due_time', 5)->nullable()->after('due_date');
        });
    }

    public function down(): void
    {
        Schema::table('tasks_tasks', function (Blueprint $table) {
            $table->dropColumn('due_time');
        });
    }
};
