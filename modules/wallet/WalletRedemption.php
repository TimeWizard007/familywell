<?php

namespace Modules\Wallet;

use App\Models\User;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WalletRedemption
{
    /**
     * @param  array{idempotency_key:string,amount?:?string,note?:?string}  $data
     */
    public static function redeem(WalletCard $card, User $user, array $data): WalletCardRedemption
    {
        return DB::transaction(function () use ($card, $user, $data) {
            $locked = WalletCard::query()->whereKey($card->id)->lockForUpdate()->firstOrFail();
            $existing = WalletCardRedemption::query()
                ->where('wallet_card_id', $locked->id)
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();
            if ($existing) {
                return $existing;
            }
            abort_unless(WalletCardAccess::canManage($user, $locked), 404);
            self::assertRedeemable($locked);

            $amount = null;
            $remainingAfter = $locked->remaining_value;
            if ($locked->kind === 'voucher') {
                $amount = WalletMoney::normalize($data['amount'] ?? null, 'amount');
                if ($amount === null || ! WalletMoney::isPositive($amount)) {
                    throw ValidationException::withMessages(['amount' => Translations::get('wallet.amount_invalid')]);
                }
                $remaining = WalletMoney::canon((string) $locked->remaining_value);
                if (WalletMoney::compare($amount, $remaining) > 0) {
                    throw ValidationException::withMessages(['amount' => Translations::get('wallet.balance_insufficient')]);
                }
                $remainingAfter = WalletMoney::sub($remaining, $amount);
                $locked->remaining_value = $remainingAfter;
                if (WalletMoney::compare($remainingAfter, '0.00') === 0) {
                    $locked->status = 'depleted';
                }
            } elseif ($locked->kind === 'coupon' && $locked->usage === 'single') {
                $locked->status = 'redeemed';
            }

            $locked->save();

            return WalletCardRedemption::create([
                'wallet_card_id' => $locked->id,
                'user_id' => $user->id,
                'action' => 'redeem',
                'amount' => $amount,
                'remaining_after' => $remainingAfter,
                'idempotency_key' => $data['idempotency_key'],
                'note' => $data['note'] ?? null,
            ]);
        });
    }

    /**
     * @param  array{idempotency_key:string,note?:?string}  $data
     */
    public static function correct(WalletCard $card, User $user, WalletCardRedemption $redemption, array $data): WalletCardRedemption
    {
        return DB::transaction(function () use ($card, $user, $redemption, $data) {
            $locked = WalletCard::query()->whereKey($card->id)->lockForUpdate()->firstOrFail();
            $existing = WalletCardRedemption::query()
                ->where('wallet_card_id', $locked->id)
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();
            if ($existing) {
                return $existing;
            }
            abort_unless(WalletCardAccess::canManage($user, $locked), 404);
            abort_unless((int) $redemption->wallet_card_id === (int) $locked->id && $redemption->action === 'redeem', 404);
            $already = WalletCardRedemption::query()
                ->where('wallet_card_id', $locked->id)
                ->where('corrects_id', $redemption->id)
                ->exists();
            if ($already) {
                throw ValidationException::withMessages(['redemption' => Translations::get('wallet.already_corrected')]);
            }

            $remainingAfter = $locked->remaining_value;
            if ($locked->kind === 'voucher' && $redemption->amount) {
                $remainingAfter = WalletMoney::add(WalletMoney::canon((string) $locked->remaining_value), WalletMoney::canon((string) $redemption->amount));
                $initial = WalletMoney::canon((string) $locked->initial_value);
                if (WalletMoney::compare($remainingAfter, $initial) > 0) {
                    $remainingAfter = $initial;
                }
                $locked->remaining_value = $remainingAfter;
                if ($locked->status === 'depleted' && WalletMoney::isPositive($remainingAfter)) {
                    $locked->status = 'active';
                }
            } elseif ($locked->kind === 'coupon' && $locked->usage === 'single' && $locked->status === 'redeemed') {
                $locked->status = 'active';
            }
            $locked->save();

            return WalletCardRedemption::create([
                'wallet_card_id' => $locked->id,
                'user_id' => $user->id,
                'action' => 'correct',
                'amount' => $redemption->amount,
                'remaining_after' => $remainingAfter,
                'idempotency_key' => $data['idempotency_key'],
                'corrects_id' => $redemption->id,
                'note' => $data['note'] ?? null,
            ]);
        });
    }

    public static function assertRedeemable(WalletCard $card): void
    {
        if (! in_array($card->kind, ['coupon', 'voucher'], true)) {
            throw ValidationException::withMessages(['kind' => Translations::get('wallet.not_redeemable')]);
        }
        if (in_array($card->status, ['redeemed', 'depleted'], true)) {
            throw ValidationException::withMessages(['status' => Translations::get('wallet.already_spent')]);
        }
        if ($card->expires_on && $card->expires_on->toDateString() < FamilyClock::today((int) $card->family_id)) {
            throw ValidationException::withMessages(['expires_on' => Translations::get('wallet.already_expired')]);
        }
    }
}
