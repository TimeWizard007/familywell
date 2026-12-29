<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Carbon;
use Modules\Shopping\ShoppingList;
use Modules\Shopping\ShoppingShop;
use Modules\Wallet\WalletCard;
use Modules\Wallet\WalletCardRedemption;

use function Pest\Laravel\actingAs;

function walletP4Family(int $members = 4): array
{
    test()->withoutVite();
    $users = User::factory()->count($members)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id, 'timezone' => 'UTC']);
    $family->members()->attach($users[0], ['role' => 'admin']);
    $family->members()->attach($users[1], ['role' => 'member']);
    if ($members > 2) {
        $family->members()->attach($users[2], ['role' => 'admin']);
    }
    if ($members > 3) {
        $family->members()->attach($users[3], ['role' => 'teen']);
    }
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    $registry = app(ModuleRegistry::class);
    $registry->enable('wallet', $family->id);
    $registry->enable('shopping', $family->id);

    return [$family, $users];
}

function p4Shop(string $name = 'Corner Bakery'): ShoppingShop
{
    return ShoppingShop::create(['name' => $name, 'icon' => 'store', 'color' => 'amber', 'position' => 1]);
}

it('associates a wallet item with an existing shopping store and keeps unassociated items', function () {
    [, $users] = walletP4Family();
    $shop = p4Shop();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Bakery 10%',
        'kind' => 'coupon',
        'offer_type' => 'percent',
        'usage' => 'single',
        'discount_percent' => '10',
        'redemption_code' => 'BAKE10',
        'provider_name' => 'Corner bakery stall',
        'provider_url' => 'https://bakery.example',
        'shopping_shop_id' => $shop->id,
        'visibility' => 'family',
    ])->assertRedirect();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Loose coupon',
        'kind' => 'coupon',
        'redemption_code' => 'LOOSE',
        'provider_name' => 'Pop-up stall',
        'visibility' => 'family',
    ])->assertRedirect();

    $linked = WalletCard::query()->where('name', 'Bakery 10%')->first();
    $loose = WalletCard::query()->where('name', 'Loose coupon')->first();
    expect($linked->shopping_shop_id)->toBe($shop->id)
        ->and($linked->shopping_shop_name)->toBe('Corner Bakery')
        ->and($linked->provider_name)->toBe('Corner bakery stall')
        ->and($linked->provider_url)->toBe('https://bakery.example')
        ->and($loose->shopping_shop_id)->toBeNull()
        ->and($loose->provider_name)->toBe('Pop-up stall');
});

it('keeps wallet items and history when a store is renamed, merged or removed', function () {
    [, $users] = walletP4Family();
    $shop = p4Shop('Old Bakery');
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Bakery card',
        'kind' => 'card',
        'type' => 'loyalty',
        'card_number' => 'BK-1',
        'shopping_shop_id' => $shop->id,
        'visibility' => 'family',
    ])->assertRedirect();
    $card = WalletCard::query()->where('name', 'Bakery card')->first();

    actingAs($users[0])->patch("/m/shopping/shops/{$shop->id}", ['name' => 'Corner Bakery'])->assertRedirect();
    expect($card->fresh()->shopping_shop_id)->toBe($shop->id)
        ->and($card->fresh()->shopping_shop_name)->toBe('Corner Bakery')
        ->and($card->fresh()->name)->toBe('Bakery card');

    $other = p4Shop('Corner Bakery Two');
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Gift card',
        'kind' => 'voucher',
        'initial_value' => '20.00',
        'remaining_value' => '20.00',
        'currency' => 'PLN',
        'shopping_shop_id' => $other->id,
        'visibility' => 'family',
    ])->assertRedirect();
    $gift = WalletCard::query()->where('name', 'Gift card')->first();
    actingAs($users[0])->post("/m/wallet/{$gift->id}/redeem", ['idempotency_key' => 'p4-hist', 'amount' => '5.00'])->assertRedirect();

    actingAs($users[0])->patch("/m/shopping/shops/{$other->id}", ['name' => 'Corner Bakery'])->assertRedirect();
    expect(ShoppingShop::query()->whereKey($other->id)->exists())->toBeFalse()
        ->and($gift->fresh()->shopping_shop_id)->toBe($shop->fresh()->id)
        ->and($gift->fresh()->shopping_shop_name)->toBe('Corner Bakery')
        ->and(WalletCardRedemption::query()->where('wallet_card_id', $gift->id)->count())->toBe(1);

    $shop->fresh()->delete();
    expect($card->fresh())->not->toBeNull()
        ->and($card->fresh()->shopping_shop_name)->toBe('Corner Bakery')
        ->and($gift->fresh()->remaining_value)->toBe('15.00')
        ->and(WalletCardRedemption::query()->where('wallet_card_id', $gift->id)->count())->toBe(1);
});

it('suggests only authorized available items for the selected store', function () {
    [, $users] = walletP4Family();
    $bakery = p4Shop('Corner Bakery');
    $books = p4Shop('Local Bookstore');
    Carbon::setTestNow('2026-12-28 09:00:00');

    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Family bakery card', 'kind' => 'card', 'type' => 'loyalty', 'card_number' => 'FB-1',
        'code_payload' => 'FB-1', 'barcode_format' => 'code128', 'shopping_shop_id' => $bakery->id, 'visibility' => 'family',
    ])->assertRedirect();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Bakery coupon', 'kind' => 'coupon', 'redemption_code' => 'BAKE', 'shopping_shop_id' => $bakery->id, 'visibility' => 'family',
    ])->assertRedirect();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Bakery gift', 'kind' => 'voucher', 'initial_value' => '30.00', 'remaining_value' => '12.50', 'currency' => 'PLN',
        'shopping_shop_id' => $bakery->id, 'visibility' => 'family',
    ])->assertRedirect();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Expired bakery', 'kind' => 'coupon', 'redemption_code' => 'OLD', 'shopping_shop_id' => $bakery->id,
        'expires_on' => '2026-12-01', 'visibility' => 'family',
    ])->assertRedirect();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Used bakery', 'kind' => 'coupon', 'usage' => 'single', 'redemption_code' => 'USED',
        'shopping_shop_id' => $bakery->id, 'visibility' => 'family',
    ])->assertRedirect();
    $used = WalletCard::query()->where('name', 'Used bakery')->first();
    actingAs($users[0])->post("/m/wallet/{$used->id}/redeem", ['idempotency_key' => 'used-1'])->assertRedirect();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Empty gift', 'kind' => 'voucher', 'initial_value' => '10.00', 'remaining_value' => '0.00', 'currency' => 'PLN',
        'shopping_shop_id' => $bakery->id, 'visibility' => 'family',
    ])->assertRedirect();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Bookstore coupon', 'kind' => 'coupon', 'redemption_code' => 'BOOK', 'shopping_shop_id' => $books->id, 'visibility' => 'family',
    ])->assertRedirect();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Private bakery', 'kind' => 'coupon', 'redemption_code' => 'PRIV', 'shopping_shop_id' => $bakery->id, 'visibility' => 'private',
    ])->assertRedirect();
    actingAs($users[1])->post('/m/wallet', [
        'name' => 'Adults bakery', 'kind' => 'coupon', 'redemption_code' => 'ADULT', 'shopping_shop_id' => $bakery->id, 'visibility' => 'adults',
    ])->assertRedirect();

    $names = collect(actingAs($users[0])->getJson('/m/wallet/shopping/suggestions?shop=Corner%20Bakery')->assertOk()->json('items'))->pluck('name');
    expect($names)->toContain('Family bakery card', 'Bakery coupon', 'Bakery gift', 'Private bakery', 'Adults bakery')
        ->and($names)->not->toContain('Expired bakery', 'Used bakery', 'Empty gift', 'Bookstore coupon');

    $member = collect(actingAs($users[1])->getJson('/m/wallet/shopping/suggestions?shop_id='.$bakery->id)->assertOk()->json('items'))->pluck('name');
    expect($member)->toContain('Family bakery card', 'Adults bakery')
        ->and($member)->not->toContain('Private bakery');

    $teen = collect(actingAs($users[3])->getJson('/m/wallet/shopping/suggestions?shop=Corner%20Bakery')->assertOk()->json('items'))->pluck('name');
    expect($teen)->toContain('Family bakery card')
        ->and($teen)->not->toContain('Private bakery', 'Adults bakery');

    $all = actingAs($users[0])->getJson('/m/wallet/shopping/suggestions')->assertOk();
    expect($all->json('storeSelected'))->toBeFalse()
        ->and(collect($all->json('items'))->pluck('name'))->toContain('Bookstore coupon');

    $card = WalletCard::query()->where('name', 'Family bakery card')->first();
    actingAs($users[1])->getJson("/m/wallet/shopping/items/{$card->id}")
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('item.codePayload', 'FB-1');
    actingAs($users[3])->getJson('/m/wallet/shopping/items/'.WalletCard::query()->where('name', 'Private bakery')->value('id'))
        ->assertNotFound();

    Carbon::setTestNow();
});

it('redeems selected shopping items exactly and ignores retries, skip and checkout presentation', function () {
    [, $users] = walletP4Family();
    $shop = p4Shop();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Till coupon', 'kind' => 'coupon', 'usage' => 'single', 'redemption_code' => 'TILL',
        'shopping_shop_id' => $shop->id, 'visibility' => 'family',
    ])->assertRedirect();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Till gift', 'kind' => 'voucher', 'initial_value' => '40.00', 'remaining_value' => '40.00', 'currency' => 'PLN',
        'shopping_shop_id' => $shop->id, 'visibility' => 'family',
    ])->assertRedirect();
    $coupon = WalletCard::query()->where('name', 'Till coupon')->first();
    $gift = WalletCard::query()->where('name', 'Till gift')->first();

    $review = actingAs($users[0])->getJson('/m/wallet/shopping/redeemable?shop_id='.$shop->id.'&session=sess-1')->assertOk();
    expect(collect($review->json('items'))->pluck('name'))->toContain('Till coupon', 'Till gift');

    actingAs($users[0])->getJson("/m/wallet/shopping/items/{$coupon->id}")->assertOk();
    actingAs($users[0])->get("/m/wallet/{$coupon->id}/present")->assertOk();
    expect($coupon->fresh()->status)->toBe('active')
        ->and($gift->fresh()->remaining_value)->toBe('40.00');

    actingAs($users[0])->postJson('/m/wallet/shopping/redeem', [
        'session' => 'sess-1',
        'items' => [
            ['id' => $coupon->id],
            ['id' => $gift->id, 'amount' => '12.50'],
        ],
    ])->assertOk()->assertJsonPath('ok', true);

    expect($coupon->fresh()->status)->toBe('redeemed')
        ->and($gift->fresh()->remaining_value)->toBe('27.50');

    actingAs($users[0])->postJson('/m/wallet/shopping/redeem', [
        'session' => 'sess-1',
        'items' => [
            ['id' => $coupon->id],
            ['id' => $gift->id, 'amount' => '12.50'],
        ],
    ])->assertOk();
    expect($gift->fresh()->remaining_value)->toBe('27.50')
        ->and(WalletCardRedemption::query()->where('wallet_card_id', $gift->id)->count())->toBe(1);

    $again = actingAs($users[0])->getJson('/m/wallet/shopping/redeemable?shop_id='.$shop->id.'&session=sess-1')->assertOk();
    expect($again->json('items'))->toBe([]);
});

it('blocks teen and shared redemption, concurrent overspend and expired finish items', function () {
    [, $users] = walletP4Family();
    $shop = p4Shop();
    Carbon::setTestNow('2026-12-28 09:00:00');
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Shared bakery', 'kind' => 'coupon', 'redemption_code' => 'SHARE',
        'shopping_shop_id' => $shop->id, 'visibility' => 'members', 'member_ids' => [$users[3]->id],
    ])->assertRedirect();
    actingAs($users[3])->post('/m/wallet', [
        'name' => 'Teen bakery', 'kind' => 'coupon', 'redemption_code' => 'TEEN',
        'shopping_shop_id' => $shop->id, 'visibility' => 'private',
    ])->assertRedirect();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Race gift', 'kind' => 'voucher', 'initial_value' => '10.00', 'remaining_value' => '10.00', 'currency' => 'PLN',
        'shopping_shop_id' => $shop->id, 'visibility' => 'family',
    ])->assertRedirect();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Soon expired', 'kind' => 'coupon', 'redemption_code' => 'SOON',
        'shopping_shop_id' => $shop->id, 'expires_on' => '2026-12-28', 'visibility' => 'family',
    ])->assertRedirect();

    $shared = WalletCard::query()->where('name', 'Shared bakery')->first();
    $teen = WalletCard::query()->where('name', 'Teen bakery')->first();
    $gift = WalletCard::query()->where('name', 'Race gift')->first();
    $soon = WalletCard::query()->where('name', 'Soon expired')->first();

    $teenReview = collect(actingAs($users[3])->getJson('/m/wallet/shopping/redeemable?shop_id='.$shop->id)->assertOk()->json('items'))->pluck('name');
    expect($teenReview)->toContain('Teen bakery')
        ->and($teenReview)->not->toContain('Shared bakery', 'Race gift');

    actingAs($users[3])->postJson('/m/wallet/shopping/redeem', [
        'session' => 'teen-1',
        'items' => [['id' => $shared->id]],
    ])->assertStatus(422);
    expect($shared->fresh()->status)->toBe('active');

    actingAs($users[3])->postJson('/m/wallet/shopping/redeem', [
        'session' => 'teen-1',
        'items' => [['id' => $teen->id]],
    ])->assertOk();
    expect($teen->fresh()->status)->toBe('redeemed');

    actingAs($users[0])->post("/m/wallet/{$gift->id}/redeem", ['idempotency_key' => 'first-spend', 'amount' => '7.00'])->assertRedirect();
    actingAs($users[0])->postJson('/m/wallet/shopping/redeem', [
        'session' => 'race-1',
        'items' => [['id' => $gift->id, 'amount' => '7.00']],
    ])->assertStatus(422);
    expect($gift->fresh()->remaining_value)->toBe('3.00');

    Carbon::setTestNow('2026-12-29 09:00:00');
    actingAs($users[0])->postJson('/m/wallet/shopping/redeem', [
        'session' => 'late-1',
        'items' => [['id' => $soon->id]],
    ])->assertStatus(422);
    expect($soon->fresh()->status)->toBe('active');
    Carbon::setTestNow();
});

it('does not change shopping completion or inventory receipt behaviour', function () {
    [, $users] = walletP4Family();
    $shop = p4Shop('Market');
    $list = ShoppingList::createFor($users[0], ['name' => 'Market run', 'store' => 'Market']);
    $item = $list->items()->create(['name' => 'Milk', 'created_by' => $users[0]->id, 'store' => 'Market']);
    actingAs($users[0])->patch("/m/shopping/items/{$item->id}", ['bought' => true])->assertRedirect();
    expect($item->fresh()->bought)->toBeTrue();

    actingAs($users[0])->get("/m/shopping/lists/{$list->id}")->assertOk();
    actingAs($users[0])->get("/m/shopping/shops/{$shop->id}")->assertOk();
});
