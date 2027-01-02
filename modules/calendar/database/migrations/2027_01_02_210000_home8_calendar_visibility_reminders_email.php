<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HOME.8: shared Calendar reminders, channel preferences and email delivery state.
 * Additive only. Existing events keep their Shareable visibility. No reminder or email backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('calendar_reminder_settings', function (Blueprint $table) {
            $table->boolean('channel_in_app')->default(true);
            $table->boolean('channel_push')->default(true);
            $table->boolean('channel_email')->default(false);
        });

        Schema::create('calendar_event_shared_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('calendar_events')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('offset_minutes');
            $table->string('recipient_mode', 16);
            $table->boolean('channel_in_app')->default(true);
            $table->boolean('channel_push')->default(true);
            $table->boolean('channel_email')->default(false);
            $table->timestamps();
            $table->unique(['event_id', 'offset_minutes', 'recipient_mode'], 'calendar_event_shared_reminders_once');
        });

        Schema::create('calendar_event_shared_reminder_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shared_reminder_id')->constrained('calendar_event_shared_reminders')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['shared_reminder_id', 'user_id'], 'calendar_event_shared_reminder_recipients_once');
        });

        Schema::create('calendar_event_shared_reminder_mutes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained('calendar_events')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['event_id', 'user_id']);
        });

        Schema::table('calendar_event_reminder_deliveries', function (Blueprint $table) {
            $table->dropForeign(['reminder_id']);
        });
        Schema::table('calendar_event_reminder_deliveries', function (Blueprint $table) {
            $table->unsignedBigInteger('reminder_id')->nullable()->change();
            $table->foreign('reminder_id')->references('id')->on('calendar_event_user_reminders')->cascadeOnDelete();
            $table->foreignId('shared_reminder_id')->nullable()->constrained('calendar_event_shared_reminders')->cascadeOnDelete();
        });

        Schema::table('calendar_event_reminder_recipient_states', function (Blueprint $table) {
            $table->string('email_status', 32)->nullable();
            $table->unsignedTinyInteger('email_attempts')->default(0);
            $table->string('last_email_error', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('calendar_event_reminder_recipient_states', function (Blueprint $table) {
            $table->dropColumn(['email_status', 'email_attempts', 'last_email_error']);
        });
        Schema::table('calendar_event_reminder_deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('shared_reminder_id');
        });
        Schema::dropIfExists('calendar_event_shared_reminder_mutes');
        Schema::dropIfExists('calendar_event_shared_reminder_recipients');
        Schema::dropIfExists('calendar_event_shared_reminders');
        Schema::table('calendar_reminder_settings', function (Blueprint $table) {
            $table->dropColumn(['channel_in_app', 'channel_push', 'channel_email']);
        });
    }
};
