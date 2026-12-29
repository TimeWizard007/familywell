<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_cards', function (Blueprint $table) {
            $table->string('kind', 20)->default('card')->after('type');
            $table->string('offer_type', 20)->nullable()->after('kind');
            $table->string('usage', 20)->nullable()->after('offer_type');
            $table->string('status', 20)->default('active')->after('usage');
            $table->text('redemption_code')->nullable()->after('code_payload');
            $table->string('provider_name', 80)->nullable()->after('provider_url');
            $table->string('discount_percent', 16)->nullable()->after('provider_name');
            $table->string('discount_amount', 16)->nullable()->after('discount_percent');
            $table->string('initial_value', 16)->nullable()->after('discount_amount');
            $table->string('remaining_value', 16)->nullable()->after('initial_value');
            $table->string('currency', 3)->nullable()->after('remaining_value');
            $table->boolean('remind_expiry')->default(true)->after('expires_on');
        });

        Schema::create('wallet_card_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id');
            $table->foreignId('wallet_card_id');
            $table->foreignId('user_id');
            $table->string('action', 20);
            $table->string('amount', 16)->nullable();
            $table->string('remaining_after', 16)->nullable();
            $table->string('idempotency_key', 80);
            $table->foreignId('corrects_id')->nullable();
            $table->string('note', 200)->nullable();
            $table->timestamps();
            $table->unique(['wallet_card_id', 'idempotency_key']);
        });

        Schema::create('wallet_card_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id');
            $table->foreignId('wallet_card_id');
            $table->foreignId('user_id');
            $table->unsignedTinyInteger('days_before');
            $table->date('expires_on');
            $table->timestamp('sent_at')->nullable();
            $table->string('in_app_status', 24)->nullable();
            $table->string('in_app_notification_id')->nullable();
            $table->string('push_status', 32)->nullable();
            $table->unsignedTinyInteger('push_attempts')->default(0);
            $table->timestamp('next_retry_at')->nullable();
            $table->string('last_push_error', 80)->nullable();
            $table->timestamps();
            $table->unique(['wallet_card_id', 'user_id', 'days_before', 'expires_on'], 'wallet_card_reminders_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_card_reminders');
        Schema::dropIfExists('wallet_card_redemptions');
        Schema::table('wallet_cards', function (Blueprint $table) {
            $table->dropColumn([
                'kind', 'offer_type', 'usage', 'status', 'redemption_code', 'provider_name',
                'discount_percent', 'discount_amount', 'initial_value', 'remaining_value',
                'currency', 'remind_expiry',
            ]);
        });
    }
};
