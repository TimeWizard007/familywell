<?php

namespace App\Support\Sharing;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

// Resolves a user's effective role on a shareable entity, and the abilities that follow.
// Private is owner-only. Otherwise an explicit share row wins; then the visibility default applies.
class ShareAccess
{
    private const RANK = ['viewer' => 1, 'editor' => 2, 'owner' => 3];

    /** @return 'owner'|'editor'|'viewer'|null */
    public function roleFor(?User $user, Model $entity): ?string
    {
        if (! $user) {
            return null;
        }

        $familyId = $entity->sharingFamilyId();
        // A leftover share row must not outlive family membership.
        if (! $familyId || ! $user->families()->whereKey($familyId)->exists()) {
            return null;
        }

        $visibility = method_exists($entity, 'visibility') ? $entity->visibility() : 'family';
        $explicit = $entity->shares()->where('user_id', $user->id)->value('role');

        // Private is owner-only. A leftover grant must not reopen it, and family administrators get no bypass.
        if ($visibility === 'private') {
            return $explicit === 'owner' ? 'owner' : null;
        }

        // Explicit grant always wins (this is also how the creator gets 'owner').
        if ($explicit) {
            return $explicit;
        }

        // Default from visibility. `family` => any member of the entity's family is an editor.
        if ($visibility === 'family') {
            return 'editor';
        }

        return null; // invited with no explicit share, or outside the family
    }

    public function canView(?User $user, Model $entity): bool
    {
        return $this->roleFor($user, $entity) !== null;
    }

    public function canEdit(?User $user, Model $entity): bool
    {
        return $this->atLeast($this->roleFor($user, $entity), 'editor');
    }

    public function canManage(?User $user, Model $entity): bool
    {
        return $this->roleFor($user, $entity) === 'owner';
    }

    private function atLeast(?string $role, string $min): bool
    {
        return $role !== null && self::RANK[$role] >= self::RANK[$min];
    }
}
