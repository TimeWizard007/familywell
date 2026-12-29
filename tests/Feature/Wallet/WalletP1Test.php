<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Facades\DB;
use Modules\Wallet\WalletCard;
use Modules\Wallet\WalletCardFavorite;

use function Pest\Laravel\actingAs;

function walletFamily(int $members = 4): array
{
    test()->withoutVite();
    $users = User::factory()->count($members)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id]);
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

function walletPayload(array $over = []): array
{
    return array_merge([
        'name' => 'Library card',
        'type' => 'loyalty',
        'card_number' => 'LIB-204418',
        'code_payload' => 'LIB-204418',
    ], $over);
}

it('creates a private card by default and keeps owner separate from cardholder', function () {
    [, $users] = walletFamily();

    actingAs($users[1])->post('/m/wallet', walletPayload([
        'cardholder_user_id' => $users[0]->id,
        'cardholder_name' => null,
    ]))->assertRedirect();

    $card = WalletCard::query()->first();
    expect($card->visibility)->toBe('private')
        ->and($card->owner_user_id)->toBe($users[1]->id)
        ->and($card->cardholder_user_id)->toBe($users[0]->id)
        ->and($card->card_number)->toBe('LIB-204418')
        ->and($card->last4)->toBe('4418');
});

it('encrypts card numbers and code payloads at rest', function () {
    [, $users] = walletFamily();
    actingAs($users[0])->post('/m/wallet', walletPayload())->assertRedirect();

    $raw = DB::table('wallet_cards')->first();
    expect($raw->card_number)->not->toBe('LIB-204418')
        ->and($raw->code_payload)->not->toBe('LIB-204418')
        ->and($raw->card_number)->not->toContain('LIB-204418')
        ->and(WalletCard::query()->first()->card_number)->toBe('LIB-204418');
});

it('lets the owner view edit favorite and delete a card', function () {
    [, $users] = walletFamily();
    actingAs($users[0])->post('/m/wallet', walletPayload(['name' => 'Gym']))->assertRedirect();
    $card = WalletCard::query()->first();

    actingAs($users[0])->get('/m/wallet')->assertOk()
        ->assertInertia(fn ($page) => $page->component('wallet/index')->has('cards', 1)->where('cards.0.last4', '4418')->missing('cards.0.number'));
    actingAs($users[0])->get("/m/wallet/{$card->id}")->assertOk()
        ->assertInertia(fn ($page) => $page->component('wallet/show')->where('card.number', 'LIB-204418'));
    actingAs($users[0])->post("/m/wallet/{$card->id}/favorite")->assertRedirect();
    expect(WalletCardFavorite::query()->count())->toBe(1);
    actingAs($users[0])->patch("/m/wallet/{$card->id}", walletPayload(['name' => 'Gym pass', 'visibility' => 'family']))->assertRedirect();
    expect($card->fresh()->name)->toBe('Gym pass')->and($card->fresh()->visibility)->toBe('family');
    actingAs($users[0])->delete("/m/wallet/{$card->id}")->assertRedirect('/m/wallet');
    expect(WalletCard::query()->count())->toBe(0)
        ->and(WalletCard::onlyTrashed()->count())->toBe(1);
});

it('hides private cards from other adults including administrators', function () {
    [, $users] = walletFamily();
    actingAs($users[1])->post('/m/wallet', walletPayload(['name' => 'Member private']))->assertRedirect();
    $card = WalletCard::query()->first();

    actingAs($users[0])->get('/m/wallet')->assertInertia(fn ($page) => $page->has('cards', 0));
    actingAs($users[0])->get("/m/wallet/{$card->id}")->assertNotFound();
    actingAs($users[0])->get("/m/wallet/{$card->id}/edit")->assertNotFound();
    actingAs($users[0])->patch("/m/wallet/{$card->id}", walletPayload(['name' => 'Hijack']))->assertNotFound();
    actingAs($users[2])->get("/m/wallet/{$card->id}")->assertNotFound();
    actingAs($users[1])->get("/m/wallet/{$card->id}")->assertOk();
});

it('enforces family adults-only and selected-member visibility', function () {
    [, $users] = walletFamily();
    actingAs($users[1])->post('/m/wallet', walletPayload(['name' => 'Family gym', 'visibility' => 'family']))->assertRedirect();
    actingAs($users[1])->post('/m/wallet', walletPayload(['name' => 'Adults badge', 'visibility' => 'adults', 'card_number' => 'AD-1001']))->assertRedirect();
    actingAs($users[1])->post('/m/wallet', walletPayload([
        'name' => 'Shared with admin',
        'visibility' => 'members',
        'member_ids' => [$users[0]->id],
        'card_number' => 'SEL-2002',
    ]))->assertRedirect();

    $familyCard = WalletCard::query()->where('name', 'Family gym')->first();
    $adultsCard = WalletCard::query()->where('name', 'Adults badge')->first();
    $selected = WalletCard::query()->where('name', 'Shared with admin')->first();

    actingAs($users[0])->get("/m/wallet/{$familyCard->id}")->assertOk();
    actingAs($users[2])->get("/m/wallet/{$familyCard->id}")->assertOk();
    actingAs($users[0])->get("/m/wallet/{$adultsCard->id}")->assertOk();
    actingAs($users[0])->get("/m/wallet/{$selected->id}")->assertOk();
    actingAs($users[2])->get("/m/wallet/{$selected->id}")->assertNotFound();
    actingAs($users[3])->get('/m/wallet')->assertOk();
    actingAs($users[3])->get("/m/wallet/{$familyCard->id}")->assertOk();
    actingAs($users[3])->get("/m/wallet/{$adultsCard->id}")->assertNotFound();
    actingAs($users[3])->get("/m/wallet/{$selected->id}")->assertNotFound();
});

it('does not leak another family card or its search metadata', function () {
    [$familyA, $usersA] = walletFamily();
    actingAs($usersA[0])->post('/m/wallet', walletPayload(['name' => 'Alpha secret card']))->assertRedirect();
    $cardA = WalletCard::withoutGlobalScopes()->first();

    $usersB = User::factory()->count(1)->create();
    $familyB = Family::factory()->create(['owner_id' => $usersB[0]->id]);
    $familyB->members()->attach($usersB[0], ['role' => 'admin']);
    app(ModuleRegistry::class)->enable('wallet', $familyB->id);

    session(['active_family_id' => $familyB->id]);
    CurrentFamily::set($familyB->id);
    actingAs($usersB[0])->get('/m/wallet')->assertInertia(fn ($page) => $page->has('cards', 0));
    actingAs($usersB[0])->get("/m/wallet/{$cardA->id}")->assertNotFound();
    actingAs($usersB[0])->get('/search?q=Alpha')->assertInertia(fn ($page) => $page->has('results', 0));

    session(['active_family_id' => $familyA->id]);
    CurrentFamily::set($familyA->id);
    actingAs($usersA[1])->get('/search?q=Alpha')->assertInertia(fn ($page) => $page->has('results', 0));
    actingAs($usersA[0])->get('/search?q=Alpha')->assertInertia(fn ($page) => $page->has('results', 1));
});

it('rejects payment secrets and selected visibility without members', function () {
    [, $users] = walletFamily();
    actingAs($users[0])->from('/m/wallet/new')->post('/m/wallet', walletPayload(['pin' => '1234']))
        ->assertRedirect('/m/wallet/new')->assertSessionHasErrors('pin');
    actingAs($users[0])->from('/m/wallet/new')->post('/m/wallet', walletPayload(['cvv' => '999']))
        ->assertSessionHasErrors('cvv');
    actingAs($users[0])->from('/m/wallet/new')->post('/m/wallet', walletPayload(['visibility' => 'members']))
        ->assertSessionHasErrors('member_ids');
    expect(WalletCard::query()->count())->toBe(0);
});

it('lists only visible deleted cards in trash and restores them for the owner', function () {
    [, $users] = walletFamily();
    actingAs($users[1])->post('/m/wallet', walletPayload(['name' => 'Trash me']))->assertRedirect();
    $card = WalletCard::query()->first();
    actingAs($users[1])->delete("/m/wallet/{$card->id}")->assertRedirect();

    actingAs($users[0])->get('/settings/recently-deleted')
        ->assertInertia(fn ($page) => $page->has('items', 0));
    actingAs($users[1])->get('/settings/recently-deleted')
        ->assertInertia(fn ($page) => $page->has('items', 1)->where('items.0.title', 'Trash me'));
    actingAs($users[0])->post("/settings/recently-deleted/wallet/wallet_card/{$card->id}")->assertNotFound();
    actingAs($users[1])->post("/settings/recently-deleted/wallet/wallet_card/{$card->id}")->assertRedirect();
    expect(WalletCard::query()->count())->toBe(1);
});

it('shows Polish wallet copy and keeps last4 on the overview payload', function () {
    [, $users] = walletFamily();
    $users[0]->update(['locale' => 'pl']);
    actingAs($users[0])->post('/m/wallet', walletPayload())->assertRedirect();

    actingAs($users[0])->get('/m/wallet')
        ->assertInertia(fn ($page) => $page->where('translations.nav.wallet', 'Portfel')
            ->where('translations.wallet.visibility_private', 'Tylko ja')
            ->where('cards.0.last4', '4418'));
});
