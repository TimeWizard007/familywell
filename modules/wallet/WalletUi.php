<?php

namespace Modules\Wallet;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Per-person Wallet overview layout. Null in the database means the default tile grid.
// A patch locks the user row and writes only the keys that were sent.
class WalletUi
{
    public const DISPLAY = ['list', 'tile'];

    public static function defaults(): array
    {
        return [
            'display' => 'tile',
        ];
    }

    public static function forUser(?User $user): array
    {
        $saved = is_array($user?->wallet_ui) ? $user->wallet_ui : [];
        $merged = array_merge(self::defaults(), array_intersect_key($saved, self::defaults()));

        return [
            'display' => in_array($merged['display'], self::DISPLAY, true) ? $merged['display'] : 'tile',
        ];
    }

    public static function merge(User $user, array $patch): array
    {
        $allowed = array_intersect_key($patch, self::defaults());
        if ($allowed === []) {
            throw ValidationException::withMessages(['wallet_ui' => 'wallet_ui']);
        }
        if (isset($allowed['display']) && ! in_array($allowed['display'], self::DISPLAY, true)) {
            throw ValidationException::withMessages(['display' => 'display']);
        }

        return DB::transaction(function () use ($user, $allowed) {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
            $current = is_array($locked->wallet_ui) ? $locked->wallet_ui : [];
            $locked->wallet_ui = array_merge($current, $allowed);
            $locked->save();

            return self::forUser($locked);
        });
    }
}
