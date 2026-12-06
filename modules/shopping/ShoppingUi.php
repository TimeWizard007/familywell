<?php

namespace Modules\Shopping;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Per-person shopping display choices. Null in the database means the defaults.
// A patch locks the user row and writes only the keys that were sent, so two devices
// can change different fields without wiping each other.
class ShoppingUi
{
    public const DISPLAY = ['list', 'tile'];

    public const GROUPING = ['name', 'shop', 'department', 'shop_order'];

    public static function defaults(): array
    {
        return [
            'display' => 'list',
            'grouping' => 'shop_order',
            'confirm_purchase' => false,
            'confirm_restore' => false,
        ];
    }

    public static function forUser(?User $user): array
    {
        $saved = is_array($user?->shopping_ui) ? $user->shopping_ui : [];
        $merged = array_merge(self::defaults(), array_intersect_key($saved, self::defaults()));

        return [
            'display' => in_array($merged['display'], self::DISPLAY, true) ? $merged['display'] : 'list',
            'grouping' => in_array($merged['grouping'], self::GROUPING, true) ? $merged['grouping'] : 'shop_order',
            'confirmPurchase' => (bool) $merged['confirm_purchase'],
            'confirmRestore' => (bool) $merged['confirm_restore'],
        ];
    }

    public static function merge(User $user, array $patch): array
    {
        $allowed = array_intersect_key($patch, self::defaults());
        if ($allowed === []) {
            throw ValidationException::withMessages(['shopping_ui' => 'shopping_ui']);
        }
        if (isset($allowed['display']) && ! in_array($allowed['display'], self::DISPLAY, true)) {
            throw ValidationException::withMessages(['display' => 'display']);
        }
        if (isset($allowed['grouping']) && ! in_array($allowed['grouping'], self::GROUPING, true)) {
            throw ValidationException::withMessages(['grouping' => 'grouping']);
        }
        foreach (['confirm_purchase', 'confirm_restore'] as $flag) {
            if (array_key_exists($flag, $allowed) && ! is_bool($allowed[$flag])) {
                throw ValidationException::withMessages([$flag => $flag]);
            }
        }

        return DB::transaction(function () use ($user, $allowed) {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
            $current = is_array($locked->shopping_ui) ? $locked->shopping_ui : [];
            $locked->shopping_ui = array_merge($current, $allowed);
            $locked->save();

            return self::forUser($locked);
        });
    }
}
