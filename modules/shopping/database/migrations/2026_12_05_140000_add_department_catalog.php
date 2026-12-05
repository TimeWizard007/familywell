<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Shopping\DepartmentCatalog;

// Family department catalog beside the existing per-shop aisles. Does not rewrite
// shopping_items.department and does not drop shopping_aisles.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopping_departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->index();
            $table->string('slug');
            $table->string('name');
            $table->string('name_key');
            $table->string('icon')->default('basket');
            $table->unsignedInteger('position')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['family_id', 'slug']);
            $table->unique(['family_id', 'name_key']);
        });

        Schema::create('shopping_shop_departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('family_id')->index();
            $table->string('store');
            $table->string('department_slug');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
            $table->unique(['family_id', 'store', 'department_slug'], 'shopping_shop_departments_unique');
        });

        Schema::table('shopping_aisles', function (Blueprint $table) {
            $table->string('catalog_slug')->nullable()->after('slug');
            $table->index(['family_id', 'catalog_slug']);
        });

        DepartmentCatalog::importExisting();
    }

    public function down(): void
    {
        Schema::table('shopping_aisles', function (Blueprint $table) {
            $table->dropIndex(['family_id', 'catalog_slug']);
            $table->dropColumn('catalog_slug');
        });
        Schema::dropIfExists('shopping_shop_departments');
        Schema::dropIfExists('shopping_departments');
    }
};
