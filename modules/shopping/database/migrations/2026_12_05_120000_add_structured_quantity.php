<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Optional structured amount and unit beside the existing free-text quantity. Existing rows are not
// rewritten: the new columns are nullable and this migration does not read `quantity`.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopping_items', function (Blueprint $table) {
            $table->string('quantity_amount', 24)->nullable();
            $table->string('quantity_unit', 60)->nullable();
            $table->string('quantity_mode', 16)->nullable();
        });

        Schema::create('shopping_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id');
            $table->string('slug');
            $table->string('name');
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['family_id', 'slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopping_units');
        Schema::table('shopping_items', function (Blueprint $table) {
            $table->dropColumn(['quantity_amount', 'quantity_unit', 'quantity_mode']);
        });
    }
};
