<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Tombstones keep a deleted custom category slug distinct from a never-catalogued aisle slug,
// so a concurrent reference cannot recreate a live pointer after unused deletion.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopping_department_deletions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->constrained()->cascadeOnDelete();
            $table->string('slug', 60);
            $table->timestamps();
            $table->unique(['family_id', 'slug']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopping_department_deletions');
    }
};
