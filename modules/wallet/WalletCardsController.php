<?php

namespace Modules\Wallet;

use App\Http\Controllers\Controller;
use App\Models\Family;
use App\Support\Media\StoredImage;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Modules\Shopping\ShoppingShop;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WalletCardsController extends Controller
{
    public function index(Request $request): InertiaResponse
    {
        $user = $request->user();
        $user->refresh();
        abort_unless(WalletCardAccess::canCreate($user), 404);

        $favoriteIds = WalletCardFavorite::query()->where('user_id', $user->id)->pluck('wallet_card_id');
        $today = FamilyClock::today();
        $cards = WalletCardAccess::visibleQuery($user)
            ->with(['cardholder', 'owner'])
            ->orderBy('name')
            ->get()
            ->map(fn (WalletCard $card) => $this->tile($card, $favoriteIds->contains($card->id), $today))
            ->values();

        return Inertia::render('wallet/index', [
            'cards' => $cards,
            'canCreate' => true,
            'walletUi' => WalletUi::forUser($user),
            'notice' => $this->statusMessage($request->session()->get('status')),
        ]);
    }

    public function updateAppearance(Request $request): RedirectResponse
    {
        abort_unless(WalletCardAccess::canCreate($request->user()), 404);
        $data = $request->validate([
            'display' => ['sometimes', 'in:list,tile'],
        ]);
        WalletUi::merge($request->user(), $data);

        return back();
    }

    public function create(Request $request): InertiaResponse
    {
        abort_unless(WalletCardAccess::canCreate($request->user()), 404);

        return Inertia::render('wallet/form', $this->formProps($request, null));
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(WalletCardAccess::canCreate($request->user()), 404);
        $data = $this->validated($request, null);
        $card = WalletCard::create([
            ...$this->attributes($data, $request->user()->id),
            'owner_user_id' => $request->user()->id,
            'created_by' => $request->user()->id,
        ]);
        $this->syncMembers($card, $data);

        return to_route('wallet.show', $card)->with('status', 'created');
    }

    public function show(Request $request, int $card): Response
    {
        $model = $this->visibleCard($request, $card);
        $favorite = WalletCardFavorite::query()
            ->where('wallet_card_id', $model->id)
            ->where('user_id', $request->user()->id)
            ->exists();

        return $this->noStore(Inertia::render('wallet/show', [
            'card' => $this->detail($model, $favorite),
            'canManage' => WalletCardAccess::canManage($request->user(), $model),
            'canRedeem' => $this->canRedeemNow($request, $model),
            'status' => $this->statusMessage($request->session()->get('status')),
        ]), $request);
    }

    public function present(Request $request, int $card): Response
    {
        $model = $this->visibleCard($request, $card);

        return $this->noStore(Inertia::render('wallet/present', [
            'card' => [
                'id' => $model->id,
                'name' => $model->name,
                'codePayload' => $model->code_payload,
                'barcodeFormat' => $model->barcode_format,
            ],
        ]), $request);
    }

    public function redeem(Request $request, int $card): RedirectResponse
    {
        $model = $this->visibleCard($request, $card);
        abort_unless(WalletCardAccess::canRedeem($request->user(), $model), 404);
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:80'],
            'amount' => ['nullable', 'string', 'max:16'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        WalletRedemption::redeem($model, $request->user(), $data);

        return back()->with('status', 'redeemed');
    }

    public function correct(Request $request, int $card, int $redemption): RedirectResponse
    {
        $model = $this->visibleCard($request, $card);
        abort_unless(WalletCardAccess::canRedeem($request->user(), $model), 404);
        $row = WalletCardRedemption::query()->where('wallet_card_id', $model->id)->findOrFail($redemption);
        $data = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:80'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        WalletRedemption::correct($model, $request->user(), $row, $data);

        return back()->with('status', 'corrected');
    }

    public function uploadPhoto(Request $request, int $card, string $side): RedirectResponse
    {
        $model = $this->visibleCard($request, $card);
        abort_unless(WalletCardAccess::canManage($request->user(), $model), 404);
        abort_unless(in_array($side, ['front', 'back'], true), 404);
        $request->validate([
            'photo' => StoredImage::rasterRules(12288, required: true),
            'photo_thumb' => StoredImage::rasterRules(4096),
        ]);
        $column = $side === 'back' ? 'photo_back_path' : 'photo_path';
        StoredImage::delete($model->{$column});
        $model->update([
            $column => StoredImage::store($request->file('photo'), $request->file('photo_thumb'), 'wallet/'.CurrentFamily::id()),
        ]);

        return back()->with('status', 'updated');
    }

    public function photo(Request $request, int $card, string $side): StreamedResponse
    {
        $model = $this->visibleCard($request, $card);
        abort_unless(in_array($side, ['front', 'back'], true), 404);
        $path = $side === 'back' ? $model->photo_back_path : $model->photo_path;
        abort_unless($path, 404);

        $response = StoredImage::response($path, $request->query('v'));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function deletePhoto(Request $request, int $card, string $side): RedirectResponse
    {
        $model = $this->visibleCard($request, $card);
        abort_unless(WalletCardAccess::canManage($request->user(), $model), 404);
        abort_unless(in_array($side, ['front', 'back'], true), 404);
        $column = $side === 'back' ? 'photo_back_path' : 'photo_path';
        StoredImage::delete($model->{$column});
        $model->update([$column => null]);

        return back()->with('status', 'updated');
    }

    public function edit(Request $request, int $card): Response
    {
        $model = $this->visibleCard($request, $card);
        abort_unless(WalletCardAccess::canManage($request->user(), $model), 404);

        return $this->noStore(Inertia::render('wallet/form', $this->formProps($request, $model)), $request);
    }

    public function update(Request $request, int $card): RedirectResponse
    {
        $model = $this->visibleCard($request, $card);
        abort_unless(WalletCardAccess::canManage($request->user(), $model), 404);
        $data = $this->validated($request, $model);
        $model->fill($this->attributes($data, $model->owner_user_id, $model));
        if (! WalletCardAccess::canChangeVisibility($request->user(), $model)) {
            $model->visibility = $model->getOriginal('visibility');
        }
        $model->save();
        $this->syncMembers($model, $data, WalletCardAccess::canChangeVisibility($request->user(), $model));

        return to_route('wallet.show', $model)->with('status', 'updated');
    }

    public function destroy(Request $request, int $card): RedirectResponse
    {
        $model = $this->visibleCard($request, $card);
        abort_unless(WalletCardAccess::canManage($request->user(), $model), 404);
        $model->delete();

        return to_route('wallet.index')->with('status', 'deleted');
    }

    public function favorite(Request $request, int $card): RedirectResponse
    {
        $model = $this->visibleCard($request, $card);
        $existing = WalletCardFavorite::query()
            ->where('wallet_card_id', $model->id)
            ->where('user_id', $request->user()->id)
            ->first();
        if ($existing) {
            $existing->delete();
        } else {
            WalletCardFavorite::create([
                'wallet_card_id' => $model->id,
                'user_id' => $request->user()->id,
            ]);
        }

        return back();
    }

    private function statusMessage(mixed $status): ?string
    {
        return match ($status) {
            'created' => Translations::get('wallet.created'),
            'updated' => Translations::get('wallet.updated'),
            'deleted' => Translations::get('wallet.deleted'),
            'redeemed' => Translations::get('wallet.redeemed'),
            'corrected' => Translations::get('wallet.corrected'),
            default => is_string($status) && $status !== '' ? $status : null,
        };
    }

    private function visibleCard(Request $request, int $id): WalletCard
    {
        abort_unless(WalletCardAccess::canCreate($request->user()), 404);
        $card = WalletCard::query()->with(['members', 'cardholder', 'owner', 'redemptions.user'])->find($id);
        abort_unless($card && WalletCardAccess::canView($request->user(), $card), 404);

        return $card;
    }

    private function canRedeemNow(Request $request, WalletCard $card): bool
    {
        if (! WalletCardAccess::canRedeem($request->user(), $card)) {
            return false;
        }
        if (! in_array($card->kind ?: 'card', ['coupon', 'voucher'], true)) {
            return false;
        }
        if (in_array($card->status, ['redeemed', 'depleted'], true) || $card->isExpired()) {
            return false;
        }

        return true;
    }

    private function noStore(InertiaResponse $page, Request $request): Response
    {
        $response = $page->toResponse($request);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** @return array<string, mixed> */
    private function formProps(Request $request, ?WalletCard $card): array
    {
        $family = Family::query()->find(CurrentFamily::id());
        $members = $family?->members()->orderBy('name')->get(['users.id', 'users.name'])
            ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'role' => $m->pivot->role])
            ->values() ?? collect();

        return [
            'card' => $card ? $this->detail($card, false) : null,
            'members' => $members,
            'shops' => WalletShopping::shopsForForm(),
            'currentUserId' => $request->user()->id,
            'canChangeVisibility' => $card ? WalletCardAccess::canChangeVisibility($request->user(), $card) : true,
        ];
    }

    /** @return array<string, mixed> */
    private function tile(WalletCard $card, bool $favorite, ?string $today = null): array
    {
        return [
            'id' => $card->id,
            'name' => $card->name,
            'type' => $card->type,
            'kind' => $card->kind ?: 'card',
            'visibility' => $card->visibility,
            'color' => $card->color,
            'last4' => $card->last4,
            'favorite' => $favorite,
            'expiresOn' => $card->expires_on?->toDateString(),
            'status' => $card->displayStatus($today),
            'shelf' => $card->isHistory($today) ? 'history' : 'active',
            'cardholder' => $card->cardholder?->name ?: $card->cardholder_name,
            'owner' => $card->owner?->name,
            'providerName' => $card->provider_name,
            'shopId' => $card->shopping_shop_id,
            'shopName' => $card->shopping_shop_name,
            'photoFrontThumbUrl' => $card->photo_path ? StoredImage::url('wallet.photo.show', ['card' => $card->id, 'side' => 'front'], $card->photo_path, thumb: true) : null,
            'shopLinked' => $this->tileShop($card) !== null,
            'shopLogo' => $this->tileShop($card)?->logoUrl(),
            'shopAutomaticLogo' => $this->tileShop($card)?->automaticLogoUrl(),
            'offerType' => $card->offer_type,
            'discountPercent' => $card->discount_percent,
            'discountAmount' => $card->discount_amount,
            'currency' => $card->currency,
        ] + (($card->kind ?: 'card') === 'voucher' ? ['remainingValue' => $card->remaining_value] : []);
    }

    private function tileShop(WalletCard $card): ?ShoppingShop
    {
        if (! WalletShopping::shoppingEnabled()) {
            return null;
        }
        $shop = WalletShopping::resolveShop($card->shopping_shop_id, $card->shopping_shop_name);
        if (! $shop && $card->shopping_shop_name) {
            $shop = WalletShopping::resolveShop(null, $card->shopping_shop_name);
        }

        return $shop;
    }

    /** @return array<string, mixed> */
    private function detail(WalletCard $card, bool $favorite): array
    {
        $corrected = $card->redemptions->where('action', 'correct')->pluck('corrects_id')->filter()->all();

        return [
            ...$this->tile($card, $favorite),
            'number' => $card->card_number,
            'codePayload' => $card->code_payload,
            'redemptionCode' => $card->redemption_code,
            'barcodeFormat' => $card->barcode_format,
            'photoFrontUrl' => $card->photo_path ? StoredImage::url('wallet.photo.show', ['card' => $card->id, 'side' => 'front'], $card->photo_path) : null,
            'photoBackUrl' => $card->photo_back_path ? StoredImage::url('wallet.photo.show', ['card' => $card->id, 'side' => 'back'], $card->photo_back_path) : null,
            'notes' => $card->notes,
            'providerUrl' => $card->provider_url,
            'providerHost' => WalletProviderUrl::host($card->provider_url),
            'cardholderUserId' => $card->cardholder_user_id,
            'cardholderName' => $card->cardholder_name,
            'ownerUserId' => $card->owner_user_id,
            'memberIds' => $card->members->pluck('user_id')->map(fn ($id) => (int) $id)->values(),
            'offerType' => $card->offer_type,
            'usage' => $card->usage,
            'discountPercent' => $card->discount_percent,
            'discountAmount' => $card->discount_amount,
            'initialValue' => $card->initial_value,
            'remainingValue' => $card->remaining_value,
            'currency' => $card->currency,
            'remindExpiry' => (bool) ($card->remind_expiry ?? true),
            'redemptions' => $card->relationLoaded('redemptions')
                ? $card->redemptions->map(fn (WalletCardRedemption $row) => [
                    'id' => $row->id,
                    'action' => $row->action,
                    'amount' => $row->amount,
                    'remainingAfter' => $row->remaining_after,
                    'note' => $row->note,
                    'user' => $row->user?->name,
                    'at' => $row->created_at?->toIso8601String(),
                    'corrected' => in_array($row->id, $corrected, true),
                    'canCorrect' => $row->action === 'redeem' && ! in_array($row->id, $corrected, true),
                ])->values()
                : [],
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?WalletCard $card): array
    {
        foreach (['pin', 'cvv', 'cvc', 'otp', 'totp', 'security_code', 'password'] as $blocked) {
            if ($request->exists($blocked)) {
                throw ValidationException::withMessages([$blocked => Translations::get('wallet.payment_blocked')]);
            }
        }

        $familyId = CurrentFamily::id();
        if ($request->input('barcode_format') === '') {
            $request->merge(['barcode_format' => null]);
        }
        if ($request->input('provider_url') === '') {
            $request->merge(['provider_url' => null]);
        }
        if ($request->input('shopping_shop_id') === '' || $request->input('shopping_shop_id') === 0) {
            $request->merge(['shopping_shop_id' => null]);
        }
        if (! $request->filled('kind')) {
            $request->merge(['kind' => $card?->kind ?: 'card']);
        }
        if (! $request->filled('type')) {
            $request->merge(['type' => $card?->type ?: (($request->input('kind') === 'card') ? 'loyalty' : 'custom')]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'kind' => ['required', Rule::in(WalletCard::KINDS)],
            'type' => ['required', Rule::in(WalletCard::TYPES)],
            'offer_type' => ['nullable', Rule::in(WalletCard::OFFER_TYPES)],
            'usage' => ['nullable', Rule::in(WalletCard::USAGES)],
            'card_number' => ['nullable', 'string', 'max:64'],
            'code_payload' => ['nullable', 'string', 'max:512'],
            'redemption_code' => ['nullable', 'string', 'max:80'],
            'barcode_format' => ['nullable', 'string', 'max:32', Rule::in(WalletCode::FORMATS)],
            'cardholder_user_id' => ['nullable', 'integer', Rule::exists('family_user', 'user_id')->where('family_id', $familyId)],
            'cardholder_name' => ['nullable', 'string', 'max:80'],
            'expires_on' => ['nullable', 'date'],
            'remind_expiry' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'provider_url' => ['nullable', 'string', 'max:500'],
            'provider_name' => ['nullable', 'string', 'max:80'],
            'shopping_shop_id' => ['nullable', 'integer'],
            'discount_percent' => ['nullable', 'string', 'max:16'],
            'discount_amount' => ['nullable', 'string', 'max:16'],
            'initial_value' => ['nullable', 'string', 'max:16'],
            'remaining_value' => ['nullable', 'string', 'max:16'],
            'currency' => ['nullable', 'string', 'size:3'],
            'color' => ['nullable', Rule::in(WalletCard::COLORS)],
            'visibility' => ['nullable', Rule::in(WalletCardAccess::VISIBILITIES)],
            'member_ids' => ['nullable', 'array'],
            'member_ids.*' => ['integer', Rule::exists('family_user', 'user_id')->where('family_id', $familyId)],
        ]);

        $visibility = $data['visibility'] ?? $card?->visibility ?? WalletCardAccess::PRIVATE;
        if ($card && ! WalletCardAccess::canChangeVisibility($request->user(), $card)) {
            $visibility = $card->visibility;
        }
        $data['visibility'] = $visibility;
        if ($request->exists('shopping_shop_id') && ! WalletShopping::shopIsValid($data['shopping_shop_id'] ?? null, $card)) {
            throw ValidationException::withMessages(['shopping_shop_id' => Translations::get('wallet.shopping_store_invalid')]);
        }
        if ($visibility === WalletCardAccess::MEMBERS && empty($data['member_ids']) && ! $card) {
            throw ValidationException::withMessages(['member_ids' => Translations::get('wallet.members_required')]);
        }
        if ($data['kind'] === 'coupon') {
            $data['offer_type'] = $data['offer_type'] ?? 'promo';
            $data['usage'] = $data['usage'] ?? 'single';
            if ($data['offer_type'] === 'percent') {
                $percent = WalletMoney::normalize($data['discount_percent'] ?? null, 'discount_percent');
                if ($percent === null || WalletMoney::compare($percent, '0.00') <= 0 || WalletMoney::compare($percent, '100.00') > 0) {
                    throw ValidationException::withMessages(['discount_percent' => Translations::get('wallet.percent_invalid')]);
                }
                $data['discount_percent'] = $percent;
            }
            if ($data['offer_type'] === 'fixed') {
                $amount = WalletMoney::normalize($data['discount_amount'] ?? null, 'discount_amount');
                if ($amount === null || ! WalletMoney::isPositive($amount)) {
                    throw ValidationException::withMessages(['discount_amount' => Translations::get('wallet.amount_invalid')]);
                }
                $data['discount_amount'] = $amount;
                $data['currency'] = strtoupper((string) ($data['currency'] ?? ''));
                if (! preg_match('/^[A-Z]{3}$/', $data['currency'])) {
                    throw ValidationException::withMessages(['currency' => Translations::get('wallet.currency_invalid')]);
                }
            }
        }
        if ($data['kind'] === 'voucher') {
            $initial = WalletMoney::normalize($data['initial_value'] ?? $card?->initial_value, 'initial_value');
            if ($initial === null || ! WalletMoney::isPositive($initial)) {
                throw ValidationException::withMessages(['initial_value' => Translations::get('wallet.amount_invalid')]);
            }
            $remaining = WalletMoney::normalize($data['remaining_value'] ?? $card?->remaining_value ?? $initial, 'remaining_value') ?? $initial;
            if (WalletMoney::compare($remaining, '0.00') < 0 || WalletMoney::compare($remaining, $initial) > 0) {
                throw ValidationException::withMessages(['remaining_value' => Translations::get('wallet.balance_invalid')]);
            }
            $currency = strtoupper((string) ($data['currency'] ?? $card?->currency ?? ''));
            if (! preg_match('/^[A-Z]{3}$/', $currency)) {
                throw ValidationException::withMessages(['currency' => Translations::get('wallet.currency_invalid')]);
            }
            $data['initial_value'] = $initial;
            $data['remaining_value'] = $remaining;
            $data['currency'] = $currency;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, int $ownerId, ?WalletCard $existing = null): array
    {
        $number = array_key_exists('card_number', $data) ? trim((string) $data['card_number']) : $existing?->card_number;
        $code = array_key_exists('code_payload', $data) ? (string) $data['code_payload'] : $existing?->code_payload;
        $format = array_key_exists('barcode_format', $data) ? $data['barcode_format'] : $existing?->barcode_format;
        $normalized = WalletCode::normalize($code, $format);
        $kind = $data['kind'] ?? $existing?->kind ?? 'card';
        $status = $existing?->status ?? 'active';
        $remaining = $kind === 'voucher' ? ($data['remaining_value'] ?? $existing?->remaining_value) : null;
        if ($kind === 'voucher' && $remaining !== null) {
            $status = WalletMoney::compare(WalletMoney::canon((string) $remaining), '0.00') === 0 ? 'depleted' : 'active';
        }

        return [
            'type' => $data['type'],
            'kind' => $kind,
            'offer_type' => $kind === 'coupon' ? ($data['offer_type'] ?? 'promo') : null,
            'usage' => $kind === 'coupon' ? ($data['usage'] ?? 'single') : null,
            'status' => $kind === 'card' ? 'active' : $status,
            'name' => $data['name'],
            'card_number' => $number !== '' ? $number : null,
            'code_payload' => $normalized['payload'],
            'redemption_code' => array_key_exists('redemption_code', $data) ? (trim((string) $data['redemption_code']) ?: null) : $existing?->redemption_code,
            'last4' => WalletCard::last4($number !== '' ? $number : null),
            'barcode_format' => $normalized['format'],
            'cardholder_user_id' => $data['cardholder_user_id'] ?? null,
            'cardholder_name' => $data['cardholder_name'] ?? null,
            'expires_on' => $data['expires_on'] ?? null,
            'remind_expiry' => array_key_exists('remind_expiry', $data) ? (bool) $data['remind_expiry'] : ($existing?->remind_expiry ?? true),
            'notes' => $data['notes'] ?? null,
            'provider_url' => WalletProviderUrl::normalize(array_key_exists('provider_url', $data) ? $data['provider_url'] : $existing?->provider_url),
            'provider_name' => $data['provider_name'] ?? null,
            ...WalletShopping::associationFromInput(array_key_exists('shopping_shop_id', $data) ? $data['shopping_shop_id'] : $existing?->shopping_shop_id, $existing),
            'discount_percent' => $kind === 'coupon' && ($data['offer_type'] ?? null) === 'percent' ? ($data['discount_percent'] ?? null) : null,
            'discount_amount' => $kind === 'coupon' && ($data['offer_type'] ?? null) === 'fixed' ? ($data['discount_amount'] ?? null) : null,
            'initial_value' => $kind === 'voucher' ? ($data['initial_value'] ?? null) : null,
            'remaining_value' => $kind === 'voucher' ? $remaining : null,
            'currency' => in_array($kind, ['coupon', 'voucher'], true) ? ($data['currency'] ?? null) : null,
            'color' => $data['color'] ?? $existing?->color ?? 'slate',
            'visibility' => $data['visibility'] ?? WalletCardAccess::PRIVATE,
            'owner_user_id' => $ownerId,
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function syncMembers(WalletCard $card, array $data, bool $canChange = true): void
    {
        if (! $canChange) {
            return;
        }
        $card->members()->delete();
        if ($card->visibility !== WalletCardAccess::MEMBERS) {
            return;
        }
        $ids = collect($data['member_ids'] ?? [])->map(fn ($id) => (int) $id)->unique()->reject(fn ($id) => $id === (int) $card->owner_user_id);
        foreach ($ids as $userId) {
            WalletCardMember::create([
                'wallet_card_id' => $card->id,
                'user_id' => $userId,
            ]);
        }
    }
}
