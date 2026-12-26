<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('task_reminders_recipient_states') || Schema::hasColumn('task_reminders_recipient_states', 'in_app_status')) {
            return;
        }
        Schema::table('task_reminders_recipient_states', function (Blueprint $table) {
            $table->string('in_app_status', 24)->nullable();
            $table->uuid('in_app_notification_id')->nullable();
            $table->string('push_status', 32)->nullable();
            $table->unsignedTinyInteger('push_attempts')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->string('last_push_error', 120)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('task_reminders_recipient_states', 'in_app_status')) {
            Schema::table('task_reminders_recipient_states', function (Blueprint $table) {
                $table->dropColumn(['in_app_status', 'in_app_notification_id', 'push_status', 'push_attempts', 'next_retry_at', 'last_push_error']);
            });
        }
    }
};
