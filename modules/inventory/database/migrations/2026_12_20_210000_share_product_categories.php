<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Shopping\SharedProductCategories;

// P1: shopping_departments becomes the canonical family taxonomy. Inventory category rows stay as a
// compatibility projection. Data rewrite runs only after the alias, completion, and journal tables exist.
// Down restores the pre-migration snapshot, then drops the P1 tables and archived_at.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('inventory_categories') && ! Schema::hasColumn('inventory_categories', 'archived_at')) {
            Schema::table('inventory_categories', function (Blueprint $table) {
                $table->timestamp('archived_at')->nullable();
            });
        }

        if (! Schema::hasTable('inventory_category_aliases')) {
            Schema::create('inventory_category_aliases', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_id')->constrained()->cascadeOnDelete();
                $table->string('namespace', 32);
                $table->string('source_key');
                $table->string('canonical_slug');
                $table->string('note')->nullable();
                $table->timestamps();
                $table->unique(['family_id', 'namespace', 'source_key']);
                $table->index(['family_id', 'canonical_slug']);
            });
        }

        if (! Schema::hasTable('inventory_category_migrations')) {
            Schema::create('inventory_category_migrations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_id')->constrained()->cascadeOnDelete();
                $table->unsignedInteger('version');
                $table->string('status', 32);
                $table->json('exceptions')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->unique('family_id');
            });
        }

        if (! Schema::hasTable('inventory_category_migration_journal')) {
            Schema::create('inventory_category_migration_journal', function (Blueprint $table) {
                $table->id();
                $table->foreignId('family_id')->constrained()->cascadeOnDelete();
                $table->string('action', 32);
                $table->json('payload');
                $table->timestamps();
                $table->index(['family_id', 'action']);
            });
        }

        SharedProductCategories::migrateReadyFamilies();
    }

    public function down(): void
    {
        if (Schema::hasTable('inventory_category_migration_journal')) {
            $familyIds = Schema::hasTable('families')
                ? DB::table('families')->pluck('id')
                : collect();
            foreach ($familyIds as $familyId) {
                SharedProductCategories::rollbackFamily((int) $familyId);
            }
        }

        Schema::dropIfExists('inventory_category_migration_journal');
        Schema::dropIfExists('inventory_category_migrations');
        Schema::dropIfExists('inventory_category_aliases');
        if (Schema::hasTable('inventory_categories') && Schema::hasColumn('inventory_categories', 'archived_at')) {
            Schema::table('inventory_categories', function (Blueprint $table) {
                $table->dropColumn('archived_at');
            });
        }
    }
};
