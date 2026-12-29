<?php

namespace Modules\Wallet;

use App\Models\Family;
use App\Models\User;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Database\Eloquent\Builder;

/**
 * Wallet ownership and visibility. Card ownership is owner_user_id, independent of the named
 * cardholder. Administrator status never bypasses a private or selected-member card.
 * Teens can open Wallet: they manage their own items and can see family items and items
 * explicitly shared with them. Sharing grants visibility, not edit, delete or redemption.
 */
final class WalletCardAccess
{
    public const PRIVATE = 'private';

    public const FAMILY = 'family';

    public const ADULTS = 'adults';

    public const MEMBERS = 'members';

    public const VISIBILITIES = [self::PRIVATE, self::FAMILY, self::ADULTS, self::MEMBERS];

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

    public static function isTeen(?User $user, ?int $familyId = null): bool
    {
        return self::role($user, $familyId) === 'teen';
    }

    public static function isMember(?User $user, ?int $familyId = null): bool
    {
        return in_array(self::role($user, $familyId), ['admin', 'member', 'teen'], true);
    }

    public static function isAdmin(?User $user, ?int $familyId = null): bool
    {
        return self::role($user, $familyId) === 'admin';
    }

    public static function canCreate(?User $user, ?int $familyId = null): bool
    {
        return self::isMember($user, $familyId);
    }

    public static function isOwner(?User $user, WalletCard $card): bool
    {
        return $user !== null && (int) $card->owner_user_id === (int) $user->id;
    }

    public static function canView(?User $user, WalletCard $card): bool
    {
        if (! self::isMember($user, (int) $card->family_id)) {
            return false;
        }
        if (self::isOwner($user, $card)) {
            return true;
        }

        return match ($card->visibility) {
            self::FAMILY => true,
            self::ADULTS => self::isAdult($user, (int) $card->family_id),
            self::MEMBERS => $card->members()->where('user_id', $user->id)->exists(),
            default => false,
        };
    }

    public static function canManage(?User $user, WalletCard $card): bool
    {
        if (! self::isMember($user, (int) $card->family_id)) {
            return false;
        }
        if (self::isOwner($user, $card)) {
            return true;
        }
        if (! self::canView($user, $card)) {
            return false;
        }
        if (self::isTeen($user, (int) $card->family_id)) {
            return false;
        }

        return self::isAdmin($user, (int) $card->family_id)
            && in_array($card->visibility, [self::FAMILY, self::ADULTS], true);
    }

    public static function canRedeem(?User $user, WalletCard $card): bool
    {
        return self::canManage($user, $card);
    }

    public static function canChangeVisibility(?User $user, WalletCard $card): bool
    {
        return self::isOwner($user, $card) && self::isMember($user, (int) $card->family_id);
    }

    /** @param  Builder<WalletCard>  $query */
    public static function constrainVisible(Builder $query, ?User $user): Builder
    {
        $familyId = CurrentFamily::id() ? (int) CurrentFamily::id() : null;
        if (! self::isMember($user, $familyId)) {
            return $query->whereRaw('1 = 0');
        }

        $teen = self::isTeen($user, $familyId);

        return $query->where(function (Builder $inner) use ($user, $teen) {
            $inner->where('owner_user_id', $user->id)
                ->orWhere('visibility', self::FAMILY)
                ->orWhere(function (Builder $adults) use ($teen) {
                    if ($teen) {
                        $adults->whereRaw('1 = 0');

                        return;
                    }
                    $adults->where('visibility', self::ADULTS);
                })
                ->orWhere(function (Builder $selected) use ($user) {
                    $selected->where('visibility', self::MEMBERS)
                        ->whereExists(function ($exists) use ($user) {
                            $exists->selectRaw('1')
                                ->from('wallet_card_members')
                                ->whereColumn('wallet_card_members.wallet_card_id', 'wallet_cards.id')
                                ->where('wallet_card_members.user_id', $user->id);
                        });
                });
        });
    }

    public static function visibleQuery(?User $user): Builder
    {
        return self::constrainVisible(WalletCard::query(), $user);
    }
}
