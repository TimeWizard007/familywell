<?php

namespace Modules\Wallet;

use App\Http\Controllers\Controller;
use App\Support\Translations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WalletShoppingController extends Controller
{
    public function suggestions(Request $request): JsonResponse
    {
        abort_unless(WalletCardAccess::canCreate($request->user()), 404);
        abort_unless(WalletShopping::shoppingEnabled(), 404);
        $shop = WalletShopping::resolveShop(
            $request->integer('shop_id') ?: null,
            $request->query('shop')
        );
        $storeSelected = $shop !== null;

        return $this->json([
            'storeSelected' => $storeSelected,
            'shop' => $shop ? ['id' => $shop->id, 'name' => $shop->name] : null,
            'items' => WalletShopping::suggestions($request->user(), $shop),
            'walletUrl' => '/m/wallet',
        ]);
    }

    public function checkout(Request $request, int $card): JsonResponse
    {
        abort_unless(WalletCardAccess::canCreate($request->user()), 404);
        $model = WalletCard::query()->find($card);
        abort_unless($model && WalletCardAccess::canView($request->user(), $model), 404);

        return $this->json(['item' => WalletShopping::checkout($model, $request->user())]);
    }

    public function redeemable(Request $request): JsonResponse
    {
        abort_unless(WalletCardAccess::canCreate($request->user()), 404);
        abort_unless(WalletShopping::shoppingEnabled(), 404);
        $shop = WalletShopping::resolveShop(
            $request->integer('shop_id') ?: null,
            $request->query('shop')
        );
        if (! $shop) {
            return $this->json(['items' => []]);
        }
        $session = substr((string) $request->query('session', ''), 0, 80);

        return $this->json([
            'shop' => ['id' => $shop->id, 'name' => $shop->name],
            'items' => WalletShopping::redeemable($request->user(), $shop, $session !== '' ? $session : null),
        ]);
    }

    public function redeem(Request $request): JsonResponse
    {
        abort_unless(WalletCardAccess::canCreate($request->user()), 404);
        abort_unless(WalletShopping::shoppingEnabled(), 404);
        $data = $request->validate([
            'session' => ['required', 'string', 'max:80'],
            'items' => ['required', 'array', 'max:40'],
            'items.*.id' => ['required', 'integer'],
            'items.*.amount' => ['nullable', 'string', 'max:16'],
        ]);

        $results = [];
        $errors = [];
        foreach ($data['items'] as $index => $row) {
            $model = WalletCard::query()->find($row['id']);
            if (! $model || ! WalletCardAccess::canView($request->user(), $model) || ! WalletCardAccess::canRedeem($request->user(), $model)) {
                $errors["items.{$index}.id"] = [Translations::get('wallet.redeem_forbidden')];

                continue;
            }
            try {
                $redemption = WalletRedemption::redeem($model, $request->user(), [
                    'idempotency_key' => WalletShopping::sessionKey($data['session'], (int) $model->id),
                    'amount' => $row['amount'] ?? null,
                    'note' => null,
                ]);
                $fresh = $model->fresh();
                $results[] = [
                    'id' => $model->id,
                    'remainingValue' => $fresh?->remaining_value,
                    'status' => $fresh?->displayStatus(),
                    'redemptionId' => $redemption->id,
                ];
            } catch (ValidationException $e) {
                foreach ($e->errors() as $key => $messages) {
                    $errors["items.{$index}.{$key}"] = $messages;
                }
            }
        }

        return $this->json([
            'ok' => $errors === [],
            'results' => $results,
            'errors' => $errors,
        ], $errors === [] ? 200 : 422);
    }

    /** @param  array<string, mixed>  $payload */
    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status)->header('Cache-Control', 'no-store, private');
    }
}
