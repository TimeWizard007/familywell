<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Shopping\DepartmentCatalog;

// Adds any missing grocery department for families that already shop. Existing rows are not
// rewritten: a custom name, icon, position, or archived flag stays. A slug that already means
// something else gets a suffixed slug instead of being skipped. Down does not delete those rows,
// because a family may have used them; dropping them would not be lossless.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shopping_departments')) {
            return;
        }

        $ids = collect();
        foreach (['shopping_departments', 'shopping_aisles', 'shopping_items', 'shopping_lists'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'family_id')) {
                $ids = $ids->merge(DB::table($table)->distinct()->pluck('family_id'));
            }
        }
        foreach ($ids->unique()->filter() as $familyId) {
            DepartmentCatalog::ensureBuiltins((int) $familyId);
        }
    }

    public function down(): void
    {
        // Intentionally empty. Inserted departments are not removed: the family may have
        // renamed, archived, or assigned them after this migration ran.
    }
};
