<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_cards', function (Blueprint $table) {
            // Optional link to an existing Shopping store. No cross-module FK: wallet and
            // shopping migrate independently, and a renamed, merged or removed shop must
            // not delete Wallet items or redemption history.
            $table->unsignedBigInteger('shopping_shop_id')->nullable()->after('provider_name');
            $table->string('shopping_shop_name', 120)->nullable()->after('shopping_shop_id');
            $table->index('shopping_shop_id');
        });
    }

    public function down(): void
    {
        Schema::table('wallet_cards', function (Blueprint $table) {
            $table->dropIndex(['shopping_shop_id']);
            $table->dropColumn(['shopping_shop_id', 'shopping_shop_name']);
        });
    }
};
