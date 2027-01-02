<?php

namespace Modules\Spending;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Per-person spending list choices. Null means chronological, with categories A to Z.
// A patch locks the user and writes only the keys that were sent.
class SpendingUi
{
    public const DISPLAY = ['chronological', 'category'];

    public const ORDER = ['name', 'amount'];

    public static function defaults(): array
    {
        return [
            'display' => 'chronological',
            'category_order' => 'name',
        ];
    }

    public static function forUser(?User $user): array
    {
        $saved = is_array($user?->spending_ui) ? $user->spending_ui : [];
        $merged = array_merge(self::defaults(), array_intersect_key($saved, self::defaults()));

        return [
            'display' => in_array($merged['display'], self::DISPLAY, true) ? $merged['display'] : 'chronological',
            'categoryOrder' => in_array($merged['category_order'], self::ORDER, true) ? $merged['category_order'] : 'name',
        ];
    }

    public static function merge(User $user, array $patch): array
    {
        $allowed = array_intersect_key($patch, self::defaults());
        if ($allowed === []) {
            throw ValidationException::withMessages(['spending_ui' => 'spending_ui']);
        }
        if (isset($allowed['display']) && ! in_array($allowed['display'], self::DISPLAY, true)) {
            throw ValidationException::withMessages(['display' => 'display']);
        }
        if (isset($allowed['category_order']) && ! in_array($allowed['category_order'], self::ORDER, true)) {
            throw ValidationException::withMessages(['category_order' => 'category_order']);
        }

        return DB::transaction(function () use ($user, $allowed) {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
            $current = is_array($locked->spending_ui) ? $locked->spending_ui : [];
            $locked->spending_ui = array_merge($current, $allowed);
            $locked->save();

            return self::forUser($locked);
        });
    }

    public static function shoppingEventId(?User $user): ?int
    {
        $id = is_array($user?->spending_ui) ? ($user->spending_ui['shopping_event_id'] ?? null) : null;

        return is_numeric($id) ? (int) $id : null;
    }

    public static function rememberShoppingEvent(User $user, int $eventId): void
    {
        DB::transaction(function () use ($user, $eventId) {
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->first();
            $current = is_array($locked->spending_ui) ? $locked->spending_ui : [];
            $locked->spending_ui = [...$current, 'shopping_event_id' => $eventId];
            $locked->save();
        });
    }
}
