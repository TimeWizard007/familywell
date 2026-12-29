<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallet_cards', function (Blueprint $table) {
            $table->string('photo_back_path')->nullable()->after('photo_path');
        });
    }

    public function down(): void
    {
        Schema::table('wallet_cards', function (Blueprint $table) {
            $table->dropColumn('photo_back_path');
        });
    }
};
