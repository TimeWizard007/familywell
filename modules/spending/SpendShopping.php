<?php

namespace Modules\Spending;

use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Facades\Schema;
use Modules\Shopping\ShoppingList;
use Modules\Shopping\ShoppingShop;

/**
 * Optional Spending ↔ Shopping associations. Lists stay independent. Historical
 * `store` text is never rewritten. Missing shops or lists keep the expense.
 */
final class SpendShopping
{
    public static function available(): bool
    {
        return Schema::hasTable('shopping_shops')
            && Schema::hasTable('shopping_lists')
            && Schema::hasColumn('spending_spends', 'shopping_list_id');
    }

    public static function shoppingEnabled(?int $familyId = null): bool
    {
        $familyId ??= CurrentFamily::id() ? (int) CurrentFamily::id() : null;
        if (! $familyId || ! self::available()) {
            return false;
        }

        return app(ModuleRegistry::class)->isEnabled('shopping', $familyId);
    }

    public static function spendingEnabled(?int $familyId = null): bool
    {
        $familyId ??= CurrentFamily::id() ? (int) CurrentFamily::id() : null;
        if (! $familyId) {
            return false;
        }

        return app(ModuleRegistry::class)->isEnabled('spending', $familyId);
    }

    /** @return list<array{id:int,name:string}> */
    public static function listsForForm(User $user): array
    {
        if (! self::shoppingEnabled()) {
            return [];
        }

        return ShoppingList::visibleTo($user->id)->whereNull('archived_at')->orderBy('name')->get(['id', 'name'])
            ->map(fn (ShoppingList $list) => ['id' => (int) $list->id, 'name' => $list->name])
            ->values()
            ->all();
    }

    /** @return list<array{id:int,name:string,currency:string}> */
    public static function spendingListsForForm(User $user): array
    {
        $access = app(ShareAccess::class);

        return SpendEvent::query()->whereNull('archived_at')->with(['shareSetting', 'shares'])->orderBy('name')->get()
            ->filter(fn (SpendEvent $event) => $access->canEdit($user, $event))
            ->map(fn (SpendEvent $event) => ['id' => (int) $event->id, 'name' => $event->name, 'currency' => $event->currency])
            ->values()
            ->all();
    }

    /** @return list<array{id:int,name:string}> */
    public static function shopsForForm(): array
    {
        if (! self::shoppingEnabled()) {
            return [];
        }

        return ShoppingShop::query()->orderBy('position')->orderBy('name')->get(['id', 'name'])
            ->map(fn (ShoppingShop $shop) => ['id' => (int) $shop->id, 'name' => $shop->name])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function columnsFromInput(array $data, ?Spend $existing = null): array
    {
        $attrs = [];
        if (array_key_exists('shopping_list_id', $data)) {
            $attrs += self::listAssociation($data['shopping_list_id'], $existing);
        }
        if (array_key_exists('shopping_shop_id', $data)) {
            $attrs += self::shopAssociation($data['shopping_shop_id'], $existing);
        } elseif (array_key_exists('store', $data) && self::shoppingEnabled()) {
            $name = trim((string) $data['store']);
            $shop = $name !== '' ? ShoppingShop::query()->where('name', $name)->first() : null;
            $attrs += $shop
                ? ['shopping_shop_id' => (int) $shop->id, 'shopping_shop_name' => $shop->name]
                : ['shopping_shop_id' => null, 'shopping_shop_name' => null];
        }

        return $attrs;
    }

    public static function listIsValid(mixed $listId, ?User $user, ?Spend $existing = null): bool
    {
        if ($listId === null || $listId === '' || (int) $listId === 0) {
            return true;
        }
        if ($existing && (int) $existing->shopping_list_id === (int) $listId) {
            return true;
        }
        if (! self::shoppingEnabled() || ! $user) {
            return false;
        }

        return ShoppingList::withTrashed()->visibleTo($user->id)->whereKey((int) $listId)->exists();
    }

    public static function shopIsValid(mixed $shopId, ?Spend $existing = null): bool
    {
        if ($shopId === null || $shopId === '' || (int) $shopId === 0) {
            return true;
        }
        if ($existing && (int) $existing->shopping_shop_id === (int) $shopId) {
            return true;
        }
        if (! self::shoppingEnabled()) {
            return false;
        }

        return ShoppingShop::query()->whereKey((int) $shopId)->exists();
    }

    public static function rememberedEventId(User $user): ?int
    {
        $id = SpendingUi::shoppingEventId($user);
        if (! $id) {
            return null;
        }
        $event = SpendEvent::query()->whereNull('archived_at')->find($id);
        if (! $event || ! app(ShareAccess::class)->canEdit($user, $event)) {
            return null;
        }

        return (int) $event->id;
    }

    public static function renameShop(ShoppingShop $shop): void
    {
        if (! self::available()) {
            return;
        }
        Spend::includingExcluded()->where('shopping_shop_id', $shop->id)->update([
            'shopping_shop_name' => $shop->name,
        ]);
    }

    public static function reassignShop(int $fromId, ShoppingShop $to): void
    {
        if (! self::available()) {
            return;
        }
        Spend::includingExcluded()->withTrashed()->where('shopping_shop_id', $fromId)->update([
            'shopping_shop_id' => $to->id,
            'shopping_shop_name' => $to->name,
        ]);
    }

    public static function rememberDeletedShop(ShoppingShop $shop): void
    {
        if (! self::available()) {
            return;
        }
        Spend::includingExcluded()->withTrashed()->where('shopping_shop_id', $shop->id)->update([
            'shopping_shop_name' => $shop->name,
        ]);
    }

    public static function renameList(ShoppingList $list): void
    {
        if (! self::available()) {
            return;
        }
        Spend::includingExcluded()->where('shopping_list_id', $list->id)->update([
            'shopping_list_name' => $list->name,
        ]);
    }

    public static function rememberDeletedList(ShoppingList $list): void
    {
        if (! self::available()) {
            return;
        }
        Spend::includingExcluded()->withTrashed()->where('shopping_list_id', $list->id)->update([
            'shopping_list_name' => $list->name,
        ]);
    }

    public static function listen(): void
    {
        if (! class_exists(ShoppingShop::class) || ! class_exists(ShoppingList::class)) {
            return;
        }
        ShoppingShop::saved(function (ShoppingShop $shop) {
            if ($shop->wasChanged('name')) {
                self::renameShop($shop);
            }
        });
        ShoppingShop::deleted(function (ShoppingShop $shop) {
            self::rememberDeletedShop($shop);
        });
        ShoppingList::saved(function (ShoppingList $list) {
            if ($list->wasChanged('name')) {
                self::renameList($list);
            }
        });
        ShoppingList::deleted(function (ShoppingList $list) {
            self::rememberDeletedList($list);
        });
    }

    /** @return array{shopping_list_id:?int,shopping_list_name:?string} */
    private static function listAssociation(mixed $listId, ?Spend $existing): array
    {
        if ($listId === null || $listId === '' || (int) $listId === 0) {
            return ['shopping_list_id' => null, 'shopping_list_name' => null];
        }
        if (! self::available()) {
            return [
                'shopping_list_id' => $existing?->shopping_list_id,
                'shopping_list_name' => $existing?->shopping_list_name,
            ];
        }
        $list = ShoppingList::withTrashed()->find((int) $listId);
        if ($list) {
            return [
                'shopping_list_id' => (int) $list->id,
                'shopping_list_name' => $list->name,
            ];
        }
        if ($existing && (int) $existing->shopping_list_id === (int) $listId) {
            return [
                'shopping_list_id' => (int) $existing->shopping_list_id,
                'shopping_list_name' => $existing->shopping_list_name,
            ];
        }

        return ['shopping_list_id' => null, 'shopping_list_name' => null];
    }

    /** @return array{shopping_shop_id:?int,shopping_shop_name:?string} */
    private static function shopAssociation(mixed $shopId, ?Spend $existing): array
    {
        if ($shopId === null || $shopId === '' || (int) $shopId === 0) {
            return ['shopping_shop_id' => null, 'shopping_shop_name' => null];
        }
        if (! self::available()) {
            return [
                'shopping_shop_id' => $existing?->shopping_shop_id,
                'shopping_shop_name' => $existing?->shopping_shop_name,
            ];
        }
        $shop = ShoppingShop::query()->find((int) $shopId);
        if ($shop) {
            return [
                'shopping_shop_id' => (int) $shop->id,
                'shopping_shop_name' => $shop->name,
            ];
        }
        if ($existing && (int) $existing->shopping_shop_id === (int) $shopId) {
            return [
                'shopping_shop_id' => (int) $existing->shopping_shop_id,
                'shopping_shop_name' => $existing->shopping_shop_name,
            ];
        }

        return ['shopping_shop_id' => null, 'shopping_shop_name' => null];
    }
}
