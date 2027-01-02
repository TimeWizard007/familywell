<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Family-private custom shop logo. Automatic brand logos stay on `brand`. Existing shops keep
// automatic retrieval until a member uploads a custom file.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopping_shops', function (Blueprint $table) {
            $table->string('logo_path')->nullable()->after('brand');
        });
    }

    public function down(): void
    {
        Schema::table('shopping_shops', function (Blueprint $table) {
            $table->dropColumn('logo_path');
        });
    }
};
