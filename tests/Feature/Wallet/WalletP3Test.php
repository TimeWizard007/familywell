<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\PushAlert;
use Modules\Wallet\WalletCard;
use Modules\Wallet\WalletCardRedemption;
use Modules\Wallet\WalletCardReminder;
use Modules\Wallet\WalletMoney;

use function Pest\Laravel\actingAs;

function walletP3Family(int $members = 4): array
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
    app(ModuleRegistry::class)->enable('wallet', $family->id);

    return [$family, $users];
}

function couponPayload(array $over = []): array
{
    return array_merge([
        'name' => 'Bakery 10%',
        'kind' => 'coupon',
        'offer_type' => 'percent',
        'usage' => 'single',
        'discount_percent' => '10',
        'redemption_code' => 'BAKE10',
        'code_payload' => 'BAKE10',
        'barcode_format' => 'code128',
    ], $over);
}

function voucherPayload(array $over = []): array
{
    return array_merge([
        'name' => 'Bookstore gift card',
        'kind' => 'voucher',
        'initial_value' => '50.00',
        'currency' => 'PLN',
        'redemption_code' => 'GIFT-50',
    ], $over);
}

it('creates coupons and vouchers without changing card creation', function () {
    [, $users] = walletP3Family();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Library card',
        'type' => 'loyalty',
        'card_number' => 'LIB-204418',
        'code_payload' => 'LIB-204418',
        'barcode_format' => 'code128',
    ])->assertRedirect();
    actingAs($users[0])->post('/m/wallet', couponPayload())->assertRedirect();
    actingAs($users[0])->post('/m/wallet', voucherPayload())->assertRedirect();

    expect(WalletCard::query()->where('kind', 'card')->count())->toBe(1)
        ->and(WalletCard::query()->where('name', 'Bakery 10%')->first()->discount_percent)->toBe('10.00')
        ->and(WalletCard::query()->where('kind', 'voucher')->first()->remaining_value)->toBe('50.00');
});

it('encrypts redemption codes and keeps them off the overview and search', function () {
    [, $users] = walletP3Family();
    actingAs($users[0])->post('/m/wallet', couponPayload())->assertRedirect();
    $card = WalletCard::query()->first();
    $raw = DB::table('wallet_cards')->first();

    expect($raw->redemption_code)->not->toBe('BAKE10')
        ->and($card->redemption_code)->toBe('BAKE10');

    actingAs($users[0])->get('/m/wallet')
        ->assertInertia(fn ($page) => $page->missing('cards.0.redemptionCode')->missing('cards.0.remainingValue'));
    actingAs($users[0])->get('/search?q=BAKE10')->assertInertia(fn ($page) => $page->has('results', 0));
    actingAs($users[0])->get("/m/wallet/{$card->id}")
        ->assertInertia(fn ($page) => $page->where('card.redemptionCode', 'BAKE10'));
});

it('redeems a single-use coupon once and keeps it in history', function () {
    [, $users] = walletP3Family();
    actingAs($users[0])->post('/m/wallet', couponPayload())->assertRedirect();
    $card = WalletCard::query()->first();

    actingAs($users[0])->post("/m/wallet/{$card->id}/redeem", ['idempotency_key' => 'once'])->assertRedirect();
    expect($card->fresh()->status)->toBe('redeemed');
    actingAs($users[0])->from("/m/wallet/{$card->id}")->post("/m/wallet/{$card->id}/redeem", ['idempotency_key' => 'twice'])
        ->assertSessionHasErrors('status');
    actingAs($users[0])->get('/m/wallet')->assertInertia(fn ($page) => $page->has('cards', 1)->where('cards.0.status', 'redeemed')->where('cards.0.shelf', 'history'));
    expect(WalletCard::query()->count())->toBe(1);
});

it('lets a reusable coupon be redeemed more than once', function () {
    [, $users] = walletP3Family();
    actingAs($users[0])->post('/m/wallet', couponPayload(['usage' => 'reusable', 'name' => 'Cinema']))->assertRedirect();
    $card = WalletCard::query()->first();
    actingAs($users[0])->post("/m/wallet/{$card->id}/redeem", ['idempotency_key' => 'a'])->assertRedirect();
    actingAs($users[0])->post("/m/wallet/{$card->id}/redeem", ['idempotency_key' => 'b'])->assertRedirect();
    expect($card->fresh()->status)->toBe('active')
        ->and(WalletCardRedemption::query()->count())->toBe(2);
    actingAs($users[0])->get('/m/wallet')
        ->assertInertia(fn ($page) => $page->where('cards.0.shelf', 'active')->where('cards.0.status', 'active'));
});

it('uses exact voucher balances, rejects overspend and stays idempotent', function () {
    [, $users] = walletP3Family();
    actingAs($users[0])->post('/m/wallet', voucherPayload())->assertRedirect();
    $card = WalletCard::query()->first();

    actingAs($users[0])->post("/m/wallet/{$card->id}/redeem", ['idempotency_key' => 'p1', 'amount' => '12.50'])->assertRedirect();
    expect($card->fresh()->remaining_value)->toBe('37.50');
    actingAs($users[0])->get('/m/wallet')->assertInertia(fn ($page) => $page
        ->where('cards.0.shelf', 'active')
        ->where('cards.0.remainingValue', '37.50')
        ->where('cards.0.currency', 'PLN')
        ->missing('cards.0.redemptionCode'));
    actingAs($users[0])->post("/m/wallet/{$card->id}/redeem", ['idempotency_key' => 'p1', 'amount' => '12.50'])->assertRedirect();
    expect($card->fresh()->remaining_value)->toBe('37.50')
        ->and(WalletCardRedemption::query()->count())->toBe(1);

    actingAs($users[0])->from("/m/wallet/{$card->id}")->post("/m/wallet/{$card->id}/redeem", ['idempotency_key' => 'p2', 'amount' => '40.00'])
        ->assertSessionHasErrors('amount');
    expect($card->fresh()->remaining_value)->toBe('37.50');

    actingAs($users[0])->post("/m/wallet/{$card->id}/redeem", ['idempotency_key' => 'p3', 'amount' => '37.50'])->assertRedirect();
    expect($card->fresh()->remaining_value)->toBe('0.00')
        ->and($card->fresh()->status)->toBe('depleted');
    actingAs($users[0])->get('/m/wallet')->assertInertia(fn ($page) => $page->where('cards.0.shelf', 'history')->where('cards.0.status', 'depleted'));
    expect(WalletMoney::compare('0.10', '0.10'))->toBe(0);
});

it('corrects a mistaken redemption without deleting history', function () {
    [, $users] = walletP3Family();
    actingAs($users[0])->post('/m/wallet', voucherPayload())->assertRedirect();
    $card = WalletCard::query()->first();
    actingAs($users[0])->post("/m/wallet/{$card->id}/redeem", ['idempotency_key' => 'oops', 'amount' => '20.00'])->assertRedirect();
    $row = WalletCardRedemption::query()->first();

    actingAs($users[0])->post("/m/wallet/{$card->id}/redemptions/{$row->id}/correct", ['idempotency_key' => 'fix'])->assertRedirect();
    expect($card->fresh()->remaining_value)->toBe('50.00')
        ->and($card->fresh()->status)->toBe('active')
        ->and(WalletCardRedemption::query()->count())->toBe(2)
        ->and(WalletCardRedemption::query()->where('action', 'redeem')->count())->toBe(1);
    actingAs($users[0])->get('/m/wallet')->assertInertia(fn ($page) => $page
        ->where('cards.0.shelf', 'active')
        ->where('cards.0.remainingValue', '50.00'));
    actingAs($users[0])->get("/m/wallet/{$card->id}")
        ->assertInertia(fn ($page) => $page->has('card.redemptions', 2));
});

it('keeps expired items and refuses to redeem them', function () {
    [, $users] = walletP3Family();
    Carbon::setTestNow('2026-12-28 10:00:00');
    actingAs($users[0])->post('/m/wallet', couponPayload([
        'name' => 'Old coupon',
        'expires_on' => '2026-12-20',
    ]))->assertRedirect();
    $card = WalletCard::query()->first();

    actingAs($users[0])->get('/m/wallet')->assertInertia(fn ($page) => $page->where('cards.0.status', 'expired')->where('cards.0.shelf', 'history'));
    actingAs($users[0])->from("/m/wallet/{$card->id}")->post("/m/wallet/{$card->id}/redeem", ['idempotency_key' => 'late'])
        ->assertSessionHasErrors('expires_on');
    expect(WalletCard::query()->count())->toBe(1);
    Carbon::setTestNow();
});

it('lets a teen manage their own wallet items and see family or shared items', function () {
    [, $users] = walletP3Family();
    actingAs($users[1])->post('/m/wallet', couponPayload(['name' => 'Family coupon', 'visibility' => 'family']))->assertRedirect();
    actingAs($users[1])->post('/m/wallet', couponPayload(['name' => 'Adults coupon', 'visibility' => 'adults', 'redemption_code' => 'ADULT']))->assertRedirect();
    actingAs($users[1])->post('/m/wallet', couponPayload([
        'name' => 'Shared coupon',
        'visibility' => 'members',
        'member_ids' => [$users[3]->id],
        'redemption_code' => 'SHARE',
    ]))->assertRedirect();
    actingAs($users[1])->post('/m/wallet', couponPayload(['name' => 'Private adult', 'redemption_code' => 'PRIV']))->assertRedirect();

    $family = WalletCard::query()->where('name', 'Family coupon')->first();
    $adults = WalletCard::query()->where('name', 'Adults coupon')->first();
    $shared = WalletCard::query()->where('name', 'Shared coupon')->first();
    $private = WalletCard::query()->where('name', 'Private adult')->first();

    actingAs($users[3])->post('/m/wallet', couponPayload(['name' => 'Teen coupon', 'redemption_code' => 'TEEN']))->assertRedirect();
    $own = WalletCard::query()->where('name', 'Teen coupon')->first();

    actingAs($users[3])->get('/m/wallet')->assertOk();
    actingAs($users[3])->get("/m/wallet/{$own->id}")->assertOk();
    actingAs($users[3])->get("/m/wallet/{$family->id}")->assertOk();
    actingAs($users[3])->get("/m/wallet/{$shared->id}")->assertOk();
    actingAs($users[3])->get("/m/wallet/{$adults->id}")->assertNotFound();
    actingAs($users[3])->get("/m/wallet/{$private->id}")->assertNotFound();
    actingAs($users[3])->get("/m/wallet/{$shared->id}/present")->assertOk();
    actingAs($users[3])->patch("/m/wallet/{$shared->id}", couponPayload(['name' => 'Hijack', 'visibility' => 'members', 'member_ids' => [$users[3]->id]]))->assertNotFound();
    actingAs($users[3])->post("/m/wallet/{$shared->id}/redeem", ['idempotency_key' => 'teen-share'])->assertNotFound();
    actingAs($users[3])->delete("/m/wallet/{$family->id}")->assertNotFound();
    actingAs($users[3])->post("/m/wallet/{$own->id}/redeem", ['idempotency_key' => 'teen-own'])->assertRedirect();
    actingAs($users[3])->get('/m/spending')->assertNotFound();
    actingAs($users[3])->get('/search?q=Family')->assertInertia(fn ($page) => $page->has('results', 1));
    actingAs($users[3])->get('/search?q=Private')->assertInertia(fn ($page) => $page->has('results', 0));
});

it('sends expiry reminders once, skips obsolete items and hides secrets from the payload', function () {
    [$family, $users] = walletP3Family();
    Carbon::setTestNow('2026-12-28 09:00:00');
    Notification::fake();
    actingAs($users[0])->post('/m/wallet', couponPayload([
        'name' => 'Soon coupon',
        'visibility' => 'family',
        'expires_on' => '2027-01-04',
        'redemption_code' => 'SECRET99',
    ]))->assertRedirect();
    actingAs($users[0])->post('/m/wallet', couponPayload([
        'name' => 'Muted coupon',
        'expires_on' => '2027-01-04',
        'remind_expiry' => false,
        'redemption_code' => 'MUTED',
    ]))->assertRedirect();
    actingAs($users[0])->post('/m/wallet', couponPayload([
        'name' => 'Spent coupon',
        'expires_on' => '2027-01-04',
        'redemption_code' => 'SPENT',
    ]))->assertRedirect();
    $spent = WalletCard::query()->where('name', 'Spent coupon')->first();
    actingAs($users[0])->post("/m/wallet/{$spent->id}/redeem", ['idempotency_key' => 'spent'])->assertRedirect();

    test()->artisan('wallet:notify')->assertExitCode(0);
    Notification::assertSentTo($users[0], PushAlert::class, function (PushAlert $n) {
        $blob = $n->title.' '.$n->body.' '.$n->url.json_encode($n->data ?? []);

        return $n->category === 'wallet'
            && ! str_contains($blob, 'SECRET99')
            && ! str_contains($blob, '50.00')
            && str_contains($n->body, '7 days');
    });
    Notification::assertSentTimes(PushAlert::class, 4);
    test()->artisan('wallet:notify')->assertExitCode(0);
    Notification::assertSentTimes(PushAlert::class, 4);
    expect(WalletCardReminder::query()->count())->toBeGreaterThan(0);

    $family->members()->detach($users[1]->id);
    WalletCardReminder::query()->where('user_id', $users[1]->id)->update([
        'in_app_status' => 'persisted',
        'push_status' => 'temporary_failure',
        'next_retry_at' => now()->subMinute(),
        'last_push_error' => 'timeout',
    ]);
    test()->artisan('wallet:notify --retry')->assertExitCode(0);
    expect(WalletCardReminder::query()->where('user_id', $users[1]->id)->value('last_push_error'))->toBe('obsolete');
    Carbon::setTestNow();
});

it('does not notify a teen about an adults-only expiring item', function () {
    [, $users] = walletP3Family();
    Carbon::setTestNow('2026-12-28 09:00:00');
    Notification::fake();
    actingAs($users[0])->post('/m/wallet', couponPayload([
        'name' => 'Adults expiry',
        'visibility' => 'adults',
        'expires_on' => '2027-01-04',
    ]))->assertRedirect();

    test()->artisan('wallet:notify')->assertExitCode(0);
    Notification::assertNotSentTo($users[3], PushAlert::class);
    Notification::assertSentTo($users[0], PushAlert::class);
    Carbon::setTestNow();
});
