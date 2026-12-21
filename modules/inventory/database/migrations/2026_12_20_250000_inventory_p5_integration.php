<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// P5 integration: receipt payload hashes, asset reminder deliveries, private file cleanup.
// Additive only. Existing receipts, reminder seeds and notification history stay intact.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_receipts') && ! Schema::hasColumn('inventory_receipts', 'payload_hash')) {
            Schema::table('inventory_receipts', function (Blueprint $table) {
                $table->string('payload_hash', 64)->nullable();
            });
        }

        if (! Schema::hasTable('inventory_asset_notification_deliveries')) {
            Schema::create('inventory_asset_notification_deliveries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('asset_id');
                $table->unsignedBigInteger('reminder_id')->nullable();
                $table->unsignedBigInteger('recipient_id');
                $table->string('kind', 24);
                $table->string('identity', 120);
                $table->string('status', 16);
                $table->uuid('claim_token');
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamp('claimed_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->string('last_error', 80)->nullable();
                $table->timestamps();
                $table->unique(['family_id', 'recipient_id', 'identity'], 'inventory_asset_notify_identity');
                $table->index(['family_id', 'status']);
                $table->index(['family_id', 'asset_id']);
            });
        }

        if (! Schema::hasTable('inventory_file_cleanups')) {
            Schema::create('inventory_file_cleanups', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('asset_id');
                $table->string('kind', 16);
                $table->string('storage_name', 80);
                $table->string('last_error', 80)->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamps();
                $table->unique(['family_id', 'kind', 'storage_name'], 'inventory_file_cleanups_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_file_cleanups');
        Schema::dropIfExists('inventory_asset_notification_deliveries');
        if (Schema::hasTable('inventory_receipts') && Schema::hasColumn('inventory_receipts', 'payload_hash')) {
            Schema::table('inventory_receipts', function (Blueprint $table) {
                $table->dropColumn('payload_hash');
            });
        }
    }
};
