<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_settings', function (Blueprint $table) {
            $table->boolean('notify_expiring')->default(true);
            $table->boolean('off_enabled')->default(false);
        });

        Schema::table('inventory_products', function (Blueprint $table) {
            $table->timestamp('off_accepted_at')->nullable();
            $table->string('off_gtin14', 14)->nullable();
            $table->string('off_source_url', 255)->nullable();
            $table->string('off_attribution', 255)->nullable();
            $table->string('image_license', 80)->nullable();
            $table->string('image_attribution', 255)->nullable();
        });

        Schema::create('inventory_off_cache', function (Blueprint $table) {
            $table->id();
            $table->string('gtin14', 14)->unique();
            $table->string('lookup_code', 14);
            $table->string('status', 16); // found | not_found | unavailable
            $table->json('payload')->nullable();
            $table->string('image_url', 500)->nullable();
            $table->timestamp('fetched_at');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index('expires_at');
        });

        Schema::create('inventory_notification_episodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('inventory_products')->cascadeOnDelete();
            $table->string('condition', 16);
            $table->date('started_on');
            $table->unsignedInteger('reminder_n')->default(0);
            $table->date('last_notified_on')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['product_id', 'closed_at']);
            $table->index(['family_id', 'condition']);
        });

        Schema::create('inventory_notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('inventory_products')->cascadeOnDelete();
            $table->foreignId('recipient_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('episode_id')->constrained('inventory_notification_episodes')->cascadeOnDelete();
            $table->string('condition', 16);
            $table->string('identity', 64);
            $table->string('status', 16); // claimed | sent | failed
            $table->string('claim_token', 64);
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error', 120)->nullable();
            $table->timestamps();
            $table->unique(['product_id', 'recipient_id', 'identity']);
            $table->index(['status', 'claimed_at']);
            $table->index(['family_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_notification_deliveries');
        Schema::dropIfExists('inventory_notification_episodes');
        Schema::dropIfExists('inventory_off_cache');
        Schema::table('inventory_products', function (Blueprint $table) {
            $table->dropColumn([
                'off_accepted_at', 'off_gtin14', 'off_source_url', 'off_attribution',
                'image_license', 'image_attribution',
            ]);
        });
        Schema::table('inventory_settings', function (Blueprint $table) {
            $table->dropColumn(['notify_expiring', 'off_enabled']);
        });
    }
};
