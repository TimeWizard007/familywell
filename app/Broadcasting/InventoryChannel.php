<?php

namespace App\Broadcasting;

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\DB;

class InventoryChannel
{
    // Adult family members only, and only while Inventory is enabled. Teens stay excluded.
    public function join(User $user, int $familyId): bool
    {
        $member = Family::where('id', $familyId)
            ->whereHas('members', fn ($q) => $q->where('users.id', $user->id))
            ->exists();
        if (! $member) {
            return false;
        }

        $role = DB::table('family_user')->where(['family_id' => $familyId, 'user_id' => $user->id])->value('role');
        if ($role === 'teen') {
            return false;
        }

        return app(ModuleRegistry::class)->isEnabled('inventory', $familyId);
    }
}
