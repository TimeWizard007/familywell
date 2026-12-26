<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['inventory_notification_deliveries', 'inventory_asset_notification_deliveries'] as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'in_app_status')) {
                continue;
            }
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->string('in_app_status', 24)->nullable();
                $blueprint->uuid('in_app_notification_id')->nullable();
                $blueprint->string('push_status', 32)->nullable();
                $blueprint->unsignedTinyInteger('push_attempts')->default(0);
                $blueprint->timestamp('next_retry_at')->nullable();
                $blueprint->string('last_push_error', 120)->nullable();
            });
        }
    }

    public function down(): void
    {
        $columns = ['in_app_status', 'in_app_notification_id', 'push_status', 'push_attempts', 'next_retry_at', 'last_push_error'];
        foreach (['inventory_notification_deliveries', 'inventory_asset_notification_deliveries'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'in_app_status')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($columns));
            }
        }
    }
};
