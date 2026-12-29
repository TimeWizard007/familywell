<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_product_memories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->string('name_key');
            $table->string('display_name');
            $table->string('category', 60)->nullable();
            $table->unsignedBigInteger('inventory_product_id')->nullable();
            $table->timestamps();

            $table->unique(['family_id', 'name_key']);
            $table->index(['family_id', 'inventory_product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_product_memories');
    }
};
