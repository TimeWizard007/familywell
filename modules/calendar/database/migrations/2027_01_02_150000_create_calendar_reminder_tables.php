<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HOME.7 P1/P2: per-user Calendar reminders. Additive only. Existing events get no rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_reminder_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('all_day_hour')->default(9);
            $table->json('default_offsets')->nullable();
            $table->boolean('muted')->default(false);
            $table->timestamps();
            $table->unique(['family_id', 'user_id']);
        });

        Schema::create('calendar_event_user_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('calendar_events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('offset_minutes');
            $table->timestamps();
            $table->unique(['event_id', 'user_id', 'offset_minutes'], 'calendar_event_user_reminders_once');
            $table->index(['user_id', 'event_id']);
        });

        Schema::create('calendar_event_reminder_mutes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('calendar_events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['event_id', 'user_id']);
        });

        Schema::create('calendar_event_reminder_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('calendar_events')->cascadeOnDelete();
            $table->foreignId('reminder_id')->constrained('calendar_event_user_reminders')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('occurrence_key', 16);
            $table->string('delivery_key', 96);
            $table->timestamp('fire_at');
            $table->string('status', 16)->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique('delivery_key');
            $table->index(['status', 'fire_at']);
            $table->index(['event_id', 'user_id', 'occurrence_key']);
        });

        Schema::create('calendar_event_reminder_recipient_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('delivery_id')->constrained('calendar_event_reminder_deliveries')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16)->default('pending');
            $table->timestamp('sent_at')->nullable();
            $table->string('in_app_status', 24)->nullable();
            $table->uuid('in_app_notification_id')->nullable();
            $table->string('push_status', 32)->nullable();
            $table->unsignedTinyInteger('push_attempts')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->string('last_push_error', 120)->nullable();
            $table->timestamps();
            $table->unique(['delivery_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_event_reminder_recipient_states');
        Schema::dropIfExists('calendar_event_reminder_deliveries');
        Schema::dropIfExists('calendar_event_reminder_mutes');
        Schema::dropIfExists('calendar_event_user_reminders');
        Schema::dropIfExists('calendar_reminder_settings');
    }
};
