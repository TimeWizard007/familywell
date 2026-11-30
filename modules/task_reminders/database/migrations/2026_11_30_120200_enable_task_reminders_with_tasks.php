<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Enable this addon for every family that already has Tasks on (approved default: alongside Tasks).
 * New families get it through ModuleRegistry::enableAll once the module is installed. Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        $familyIds = DB::table('family_modules')
            ->where('module_id', 'tasks')
            ->where('enabled', true)
            ->pluck('family_id');

        foreach ($familyIds as $familyId) {
            DB::table('family_modules')->updateOrInsert(
                ['family_id' => $familyId, 'module_id' => 'task_reminders'],
                ['enabled' => true],
            );
        }
    }

    public function down(): void
    {
        // Leave enablement alone on rollback: families may have toggled it themselves.
    }
};
