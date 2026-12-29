<?php

namespace Modules\Wallet\Mcp;

use App\Models\User;
use Modules\Wallet\WalletCard;
use Modules\Wallet\WalletCardAccess;

class CardData
{
    public static function card(User $user, mixed $id): ?WalletCard
    {
        $card = WalletCard::query()->with(['members', 'cardholder', 'owner'])->find((int) $id);

        return $card && WalletCardAccess::canView($user, $card) ? $card : null;
    }

    /** @return array<string, mixed> */
    public static function payload(WalletCard $card, bool $secrets = false): array
    {
        $out = [
            'id' => $card->id,
            'name' => $card->name,
            'type' => $card->type,
            'kind' => $card->kind ?: 'card',
            'visibility' => $card->visibility,
            'status' => $card->displayStatus(),
            'last4' => $card->last4,
            'cardholder' => $card->cardholder?->name ?: $card->cardholder_name,
            'owner' => $card->owner?->name,
            'expires_on' => $card->expires_on?->toDateString(),
            'url' => rtrim((string) config('app.url'), '/')."/m/wallet/{$card->id}",
        ];
        if ($secrets) {
            $out['number'] = $card->card_number;
            $out['code_payload'] = $card->code_payload;
            $out['redemption_code'] = $card->redemption_code;
            $out['barcode_format'] = $card->barcode_format;
            $out['notes'] = $card->notes;
            $out['provider_url'] = $card->provider_url;
            $out['provider_name'] = $card->provider_name;
            if (($card->kind ?: 'card') === 'voucher') {
                $out['remaining_value'] = $card->remaining_value;
                $out['currency'] = $card->currency;
            }
        }

        return $out;
    }
}
