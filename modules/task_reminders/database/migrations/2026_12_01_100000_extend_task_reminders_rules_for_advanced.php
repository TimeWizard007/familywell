<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FW-003 P1: extend per-task reminder config for multi-delivery + notify_at_due.
 * Tick still reads offset_minutes / reminded_for until P2; new columns default to today's behaviour.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_reminders_rules', function (Blueprint $table) {
            // Initial pre-due offset remains offset_minutes. Repeats off until explicitly configured.
            $table->unsignedInteger('repeat_every_minutes')->nullable()->after('offset_minutes');
            $table->unsignedSmallInteger('repeat_max')->default(1)->after('repeat_every_minutes');
            // Exact-due ping; backfilled for offset=0 rows (see data step below).
            $table->boolean('notify_at_due')->default(false)->after('repeat_max');
            $table->unsignedInteger('overdue_every_minutes')->nullable()->after('notify_at_due');
            $table->unsignedSmallInteger('overdue_max')->default(0)->after('overdue_every_minutes');
        });

        // Preserve "offset 0 = at due" as a single at-due notification (no duplicate pre+due).
        DB::table('task_reminders_rules')->where('offset_minutes', 0)->update(['notify_at_due' => true]);
    }

    public function down(): void
    {
        Schema::table('task_reminders_rules', function (Blueprint $table) {
            $table->dropColumn([
                'repeat_every_minutes',
                'repeat_max',
                'notify_at_due',
                'overdue_every_minutes',
                'overdue_max',
            ]);
        });
    }
};
