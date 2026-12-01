<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

/**
 * FW-003 P1: copy historical reminded_for stamps into the delivery ledger as status=sent
 * so a future tick that reads the ledger will not re-send those occurrences.
 * Does not invent recipient_states (recipients were not recorded historically).
 */
return new class extends Migration
{
    public function up(): void
    {
        $rules = DB::table('task_reminders_rules')
            ->whereNotNull('reminded_for')
            ->orderBy('id')
            ->get(['id', 'family_id', 'task_id', 'offset_minutes', 'notify_at_due', 'reminded_for', 'last_sent_at']);

        $now = now();
        foreach ($rules as $rule) {
            $occurrenceKey = (string) $rule->reminded_for;
            // Historical single send: offset 0 was "at due"; otherwise the first (only) pre.
            $series = (int) $rule->offset_minutes === 0 ? 'due' : 'pre';
            // Include task_id so identical occurrence keys across tasks/families do not collide.
            $deliveryKey = $rule->task_id.'|'.$occurrenceKey.'|'.$series.'|0';
            if (DB::table('task_reminders_deliveries')->where('delivery_key', $deliveryKey)->exists()) {
                continue;
            }

            $fireAt = $rule->last_sent_at
                ? Carbon::parse($rule->last_sent_at)
                : $now;

            DB::table('task_reminders_deliveries')->insert([
                'family_id' => $rule->family_id,
                'task_id' => $rule->task_id,
                'rule_id' => $rule->id,
                'occurrence_key' => $occurrenceKey,
                'series' => $series,
                'seq' => 0,
                'user_id' => null,
                'delivery_key' => $deliveryKey,
                'fire_at' => $fireAt,
                'status' => 'sent',
                'sent_at' => $fireAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Only remove backfilled sent shared slots (seq 0, no user) — leave any later rows alone.
        DB::table('task_reminders_deliveries')
            ->whereNull('user_id')
            ->where('status', 'sent')
            ->where('seq', 0)
            ->whereIn('series', ['pre', 'due'])
            ->delete();
    }
};
