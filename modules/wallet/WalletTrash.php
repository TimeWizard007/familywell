<?php

namespace Modules\Wallet;

use App\Models\User;
use App\Support\Trash\Trash;
use App\Support\Trash\TrashSource;
use Illuminate\Support\Collection;

class WalletTrash implements TrashSource
{
    public static function list(User $user): Collection
    {
        return WalletCardAccess::constrainVisible(WalletCard::onlyTrashed(), $user)
            ->get()
            ->map(fn (WalletCard $card) => Trash::row($card, 'wallet_card', $card->name));
    }

    public static function restore(User $user, string $type, int $id): ?string
    {
        $card = $type === 'wallet_card' ? WalletCard::onlyTrashed()->find($id) : null;
        if (! $card || ! WalletCardAccess::canManage($user, $card)) {
            return null;
        }
        $card->restore();

        return "/m/wallet/{$card->id}";
    }
}
