<?php

namespace Modules\Wallet;

use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Support\Facades\Schema;
use Modules\Shopping\ShoppingShop;

/**
 * Optional Wallet ↔ Shopping store association and in-store suggestions.
 * Reuses ShoppingShop. Provider names stay independent. Missing shops keep
 * Wallet items and history.
 */
final class WalletShopping
{
    public static function available(): bool
    {
        return Schema::hasTable('shopping_shops') && Schema::hasColumn('wallet_cards', 'shopping_shop_id');
    }

    public static function shoppingEnabled(?int $familyId = null): bool
    {
        $familyId ??= CurrentFamily::id() ? (int) CurrentFamily::id() : null;
        if (! $familyId || ! self::available()) {
            return false;
        }

        return app(ModuleRegistry::class)->isEnabled('shopping', $familyId);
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

    public static function resolveShop(?int $shopId, ?string $shopName): ?ShoppingShop
    {
        if (! self::available()) {
            return null;
        }
        if ($shopId) {
            return ShoppingShop::query()->find($shopId);
        }
        $name = trim((string) $shopName);
        if ($name === '') {
            return null;
        }

        return ShoppingShop::query()->where('name', $name)->first();
    }

    /**
     * @return array{shopping_shop_id:?int,shopping_shop_name:?string}
     */
    public static function associationFromInput(mixed $shopId, ?WalletCard $existing = null): array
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
        $shop = self::resolveShop((int) $shopId, null);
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

    public static function shopIsValid(mixed $shopId, ?WalletCard $existing = null): bool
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

        return self::resolveShop((int) $shopId, null) !== null;
    }

    public static function renameShop(ShoppingShop $shop): void
    {
        if (! self::available()) {
            return;
        }
        WalletCard::query()->where('shopping_shop_id', $shop->id)->update([
            'shopping_shop_name' => $shop->name,
        ]);
    }

    public static function reassignShop(int $fromId, ShoppingShop $to): void
    {
        if (! self::available()) {
            return;
        }
        WalletCard::withTrashed()->where('shopping_shop_id', $fromId)->update([
            'shopping_shop_id' => $to->id,
            'shopping_shop_name' => $to->name,
        ]);
    }

    public static function rememberDeletedShop(ShoppingShop $shop): void
    {
        if (! self::available()) {
            return;
        }
        WalletCard::withTrashed()->where('shopping_shop_id', $shop->id)->update([
            'shopping_shop_name' => $shop->name,
        ]);
    }

    public static function listen(): void
    {
        if (! class_exists(ShoppingShop::class)) {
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
    }

    public static function matchesShop(WalletCard $card, ShoppingShop $shop): bool
    {
        if ((int) $card->shopping_shop_id === (int) $shop->id) {
            return true;
        }
        if (! $card->shopping_shop_id || $card->shopping_shop_name !== $shop->name) {
            return false;
        }

        return ! ShoppingShop::query()->whereKey($card->shopping_shop_id)->exists();
    }

    public static function isAvailableSuggestion(WalletCard $card, ?string $today = null): bool
    {
        $today ??= FamilyClock::today((int) $card->family_id);
        if ($card->isHistory($today)) {
            return false;
        }
        $kind = $card->kind ?: 'card';
        if ($kind === 'voucher') {
            $remaining = WalletMoney::canon((string) ($card->remaining_value ?? '0'));

            return WalletMoney::isPositive($remaining);
        }

        return in_array($kind, ['card', 'coupon'], true);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function suggestions(User $user, ?ShoppingShop $shop): array
    {
        $today = FamilyClock::today();
        $query = WalletCardAccess::visibleQuery($user)->orderBy('name');
        if ($shop) {
            $query->where(function ($inner) use ($shop) {
                $inner->where('shopping_shop_id', $shop->id)
                    ->orWhere(function ($stale) use ($shop) {
                        $stale->whereNotNull('shopping_shop_id')
                            ->where('shopping_shop_name', $shop->name)
                            ->whereNotIn('shopping_shop_id', ShoppingShop::query()->select('id'));
                    });
            });
        }

        return $query->get()
            ->filter(fn (WalletCard $card) => self::isAvailableSuggestion($card, $today) && (! $shop || self::matchesShop($card, $shop)))
            ->map(fn (WalletCard $card) => self::tile($card, $user, $today))
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function redeemable(User $user, ShoppingShop $shop, ?string $session = null): array
    {
        $today = FamilyClock::today();

        return WalletCardAccess::visibleQuery($user)
            ->whereIn('kind', ['coupon', 'voucher'])
            ->orderBy('name')
            ->get()
            ->filter(function (WalletCard $card) use ($user, $shop, $today, $session) {
                if (! self::matchesShop($card, $shop) || ! self::isAvailableSuggestion($card, $today)) {
                    return false;
                }
                if (! WalletCardAccess::canRedeem($user, $card)) {
                    return false;
                }
                if ($session && self::sessionRecorded($card, $session)) {
                    return false;
                }

                return true;
            })
            ->map(fn (WalletCard $card) => self::tile($card, $user, $today))
            ->values()
            ->all();
    }

    public static function sessionKey(string $session, int $cardId): string
    {
        return 'shop:'.substr(preg_replace('/[^A-Za-z0-9._-]/', '', $session) ?: 'session', 0, 60).':'.$cardId;
    }

    public static function sessionRecorded(WalletCard $card, string $session): bool
    {
        $key = self::sessionKey($session, (int) $card->id);

        return WalletCardRedemption::query()
            ->where('wallet_card_id', $card->id)
            ->where('idempotency_key', $key)
            ->exists();
    }

    /** @return array<string, mixed> */
    public static function tile(WalletCard $card, User $user, ?string $today = null): array
    {
        $kind = $card->kind ?: 'card';

        return [
            'id' => $card->id,
            'name' => $card->name,
            'kind' => $kind,
            'last4' => $card->last4,
            'status' => $card->displayStatus($today),
            'providerName' => $card->provider_name,
            'shopName' => $card->shopping_shop_name,
            'offerType' => $card->offer_type,
            'discountPercent' => $card->discount_percent,
            'discountAmount' => $card->discount_amount,
            'remainingValue' => $kind === 'voucher' ? $card->remaining_value : null,
            'currency' => $card->currency,
            'expiresOn' => $card->expires_on?->toDateString(),
            'canRedeem' => WalletCardAccess::canRedeem($user, $card) && in_array($kind, ['coupon', 'voucher'], true),
            'hasCode' => filled($card->code_payload) || filled($card->card_number) || filled($card->redemption_code),
            'providerHost' => WalletProviderUrl::host($card->provider_url),
        ];
    }

    /** @return array<string, mixed> */
    public static function checkout(WalletCard $card, User $user): array
    {
        return [
            ...self::tile($card, $user),
            'number' => $card->card_number,
            'codePayload' => $card->code_payload,
            'redemptionCode' => $card->redemption_code,
            'barcodeFormat' => $card->barcode_format,
            'providerUrl' => $card->provider_url,
        ];
    }
}
