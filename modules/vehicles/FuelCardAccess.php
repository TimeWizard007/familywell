<?php

namespace Modules\Vehicles;

use App\Models\Family;
use App\Models\User;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Database\Eloquent\Builder;

/**
 * Fuel-card ownership and visibility. Administrator status never bypasses a private card.
 * `created_by` is the durable owner while that user row exists. `assigned_user_id` is alerts only.
 */
final class FuelCardAccess
{
    public const PRIVATE = 'private';

    public const FAMILY = 'family';

    public const VISIBILITIES = [self::PRIVATE, self::FAMILY];

    public static function role(?User $user, ?int $familyId = null): ?string
    {
        $familyId ??= CurrentFamily::id() ? (int) CurrentFamily::id() : null;
        if (! $user || ! $familyId) {
            return null;
        }

        $member = Family::query()->find($familyId)?->members()->where('users.id', $user->id)->first();

        return $member?->pivot?->role;
    }

    public static function isAdult(?User $user, ?int $familyId = null): bool
    {
        return in_array(self::role($user, $familyId), ['admin', 'member'], true);
    }

    public static function isAdmin(?User $user, ?int $familyId = null): bool
    {
        return self::role($user, $familyId) === 'admin';
    }

    public static function canCreate(?User $user, ?int $familyId = null): bool
    {
        return self::isAdult($user, $familyId);
    }

    public static function isOwner(?User $user, FuelCard $card): bool
    {
        return $user !== null && $card->created_by !== null && (int) $card->created_by === (int) $user->id;
    }

    public static function canView(?User $user, FuelCard $card): bool
    {
        if (! self::isAdult($user, (int) $card->family_id)) {
            return false;
        }
        if ($card->visibility === self::FAMILY) {
            return true;
        }

        return $card->visibility === self::PRIVATE && self::isOwner($user, $card);
    }

    public static function canUse(?User $user, FuelCard $card): bool
    {
        return self::canView($user, $card);
    }

    public static function canManage(?User $user, FuelCard $card): bool
    {
        if (! self::canView($user, $card) && ! (self::isAdmin($user, (int) $card->family_id) && $card->visibility === self::FAMILY)) {
            return false;
        }
        if (self::isOwner($user, $card) && self::isAdult($user, (int) $card->family_id)) {
            return true;
        }

        return self::isAdmin($user, (int) $card->family_id) && $card->visibility === self::FAMILY;
    }

    public static function canChangeVisibility(?User $user, FuelCard $card): bool
    {
        return self::isOwner($user, $card) && self::isAdult($user, (int) $card->family_id);
    }

    /** @param  Builder<FuelCard>  $query */
    public static function constrainVisible(Builder $query, ?User $user): Builder
    {
        $familyId = CurrentFamily::id() ? (int) CurrentFamily::id() : null;
        if (! self::isAdult($user, $familyId)) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $inner) use ($user) {
            $inner->where('visibility', self::FAMILY)
                ->orWhere(function (Builder $private) use ($user) {
                    $private->where('visibility', self::PRIVATE)->where('created_by', $user->id);
                });
        });
    }

    public static function visibleQuery(?User $user): Builder
    {
        return self::constrainVisible(FuelCard::query(), $user);
    }

    /** @param  array<string, mixed>  $payload */
    public static function redactEntryPayload(array $payload, ?User $user): array
    {
        $cardId = $payload['fuelCardId'] ?? null;
        if (! $cardId) {
            return $payload;
        }
        $card = FuelCard::query()->find($cardId);
        if ($card && self::canView($user, $card)) {
            return $payload;
        }
        $payload['fuelCardId'] = null;

        return $payload;
    }
}
