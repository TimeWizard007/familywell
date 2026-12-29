<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Media\StoredImage;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Wallet\WalletCard;
use Modules\Wallet\WalletCode;

use function Pest\Laravel\actingAs;

function walletP2Family(int $members = 4): array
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
    Storage::fake(StoredImage::disk());

    return [$family, $users];
}

it('stores the original format and keeps leading zeros on a UPC-A payload', function () {
    [, $users] = walletP2Family();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Fuel loyalty',
        'type' => 'loyalty',
        'card_number' => '036000291452',
        'code_payload' => '036000291452',
        'barcode_format' => 'upca',
    ])->assertRedirect();

    $card = WalletCard::query()->first();
    expect($card->barcode_format)->toBe('upca')
        ->and($card->code_payload)->toBe('036000291452')
        ->and($card->last4)->toBe('1452');

    $raw = DB::table('wallet_cards')->first();
    expect($raw->code_payload)->not->toBe('036000291452')
        ->and($raw->code_payload)->not->toContain('036000291452');
});

it('rejects an invalid checksum and an unsupported format without converting to QR', function () {
    [, $users] = walletP2Family();
    actingAs($users[0])->from('/m/wallet/new')->post('/m/wallet', [
        'name' => 'Bad EAN',
        'type' => 'loyalty',
        'code_payload' => '4006381333932',
        'barcode_format' => 'ean13',
    ])->assertRedirect('/m/wallet/new')->assertSessionHasErrors('code_payload');

    actingAs($users[0])->from('/m/wallet/new')->post('/m/wallet', [
        'name' => 'ITF card',
        'type' => 'custom',
        'code_payload' => '12345670',
        'barcode_format' => 'itf',
    ])->assertSessionHasErrors('barcode_format');

    expect(WalletCard::query()->count())->toBe(0);
});

it('keeps a P1 payload without a format and does not invent QR', function () {
    [, $users] = walletP2Family();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Legacy card',
        'type' => 'loyalty',
        'code_payload' => 'LIB-204418',
    ])->assertRedirect();

    $card = WalletCard::query()->first();
    expect($card->code_payload)->toBe('LIB-204418')
        ->and($card->barcode_format)->toBeNull();
});

it('compresses a decoded UPC-E expansion back to the original eight digits', function () {
    expect(WalletCode::compressUpce('0012345000065'))->toBe('01234565')
        ->and(WalletCode::normalize('01234565', 'upce')['payload'])->toBe('01234565');
});

it('hides present, photo and edit routes from another adult on a private card', function () {
    [, $users] = walletP2Family();
    actingAs($users[1])->post('/m/wallet', [
        'name' => 'Private scan card',
        'type' => 'loyalty',
        'code_payload' => 'LIB-204418',
        'barcode_format' => 'code128',
    ])->assertRedirect();
    $card = WalletCard::query()->first();

    actingAs($users[1])->post("/m/wallet/{$card->id}/photos/front", [
        'photo' => UploadedFile::fake()->create('front.jpg', 40, 'image/jpeg'),
    ])->assertRedirect();
    $card->refresh();
    expect($card->photo_path)->not->toBeNull();

    actingAs($users[0])->get("/m/wallet/{$card->id}/present")->assertNotFound();
    actingAs($users[0])->get("/m/wallet/{$card->id}/photos/front")->assertNotFound();
    actingAs($users[2])->get("/m/wallet/{$card->id}/photos/front")->assertNotFound();
    actingAs($users[3])->get("/m/wallet/{$card->id}/present")->assertNotFound();
    actingAs($users[1])->get("/m/wallet/{$card->id}/present")->assertOk()
        ->assertInertia(fn ($page) => $page->component('wallet/present')
            ->where('card.codePayload', 'LIB-204418')
            ->where('card.barcodeFormat', 'code128')
            ->missing('card.number'));
    actingAs($users[1])->get("/m/wallet/{$card->id}/photos/front?k=abcd1234")->assertOk();
});

it('does not leak another family card photo or payload', function () {
    [$familyA, $usersA] = walletP2Family();
    actingAs($usersA[0])->post('/m/wallet', [
        'name' => 'Alpha photo card',
        'type' => 'loyalty',
        'code_payload' => '4006381333931',
        'barcode_format' => 'ean13',
    ])->assertRedirect();
    $cardA = WalletCard::withoutGlobalScopes()->first();
    actingAs($usersA[0])->post("/m/wallet/{$cardA->id}/photos/back", [
        'photo' => UploadedFile::fake()->create('back.jpg', 40, 'image/jpeg'),
    ])->assertRedirect();

    $usersB = User::factory()->count(1)->create();
    $familyB = Family::factory()->create(['owner_id' => $usersB[0]->id]);
    $familyB->members()->attach($usersB[0], ['role' => 'admin']);
    app(ModuleRegistry::class)->enable('wallet', $familyB->id);
    session(['active_family_id' => $familyB->id]);
    CurrentFamily::set($familyB->id);

    actingAs($usersB[0])->get("/m/wallet/{$cardA->id}")->assertNotFound();
    actingAs($usersB[0])->get("/m/wallet/{$cardA->id}/present")->assertNotFound();
    actingAs($usersB[0])->get("/m/wallet/{$cardA->id}/photos/back")->assertNotFound();
    actingAs($usersB[0])->get('/search?q=Alpha')->assertInertia(fn ($page) => $page->has('results', 0));
});

it('keeps photos through trash restore and deletes them on purge', function () {
    [, $users] = walletP2Family();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Photo card',
        'type' => 'membership',
        'code_payload' => '96385074',
        'barcode_format' => 'ean8',
    ])->assertRedirect();
    $card = WalletCard::query()->first();
    actingAs($users[0])->post("/m/wallet/{$card->id}/photos/front", [
        'photo' => UploadedFile::fake()->create('front.jpg', 40, 'image/jpeg'),
    ])->assertRedirect();
    $path = $card->fresh()->photo_path;
    Storage::disk(StoredImage::disk())->assertExists($path);

    actingAs($users[0])->delete("/m/wallet/{$card->id}")->assertRedirect();
    Storage::disk(StoredImage::disk())->assertExists($path);
    actingAs($users[0])->post("/settings/recently-deleted/wallet/wallet_card/{$card->id}")->assertRedirect();
    expect(WalletCard::query()->first()->photo_path)->toBe($path);

    $card->fresh()->delete();
    WalletCard::onlyTrashed()->find($card->id)->forceDelete();
    Storage::disk(StoredImage::disk())->assertMissing($path);
});

it('shows Polish checkout copy', function () {
    [, $users] = walletP2Family();
    $users[0]->update(['locale' => 'pl']);
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Library card',
        'type' => 'loyalty',
        'code_payload' => 'LIB-204418',
        'barcode_format' => 'code128',
    ])->assertRedirect();
    $card = WalletCard::query()->first();

    actingAs($users[0])->get("/m/wallet/{$card->id}")
        ->assertInertia(fn ($page) => $page->where('translations.wallet.present', 'Pokaż przy kasie')
            ->where('card.barcodeFormat', 'code128'));
});

it('stores an HTTPS provider website and shows the hostname on the card', function () {
    [, $users] = walletP2Family();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Gym portal',
        'type' => 'membership',
        'provider_url' => 'https://gym.example/members',
    ])->assertRedirect();

    $card = WalletCard::query()->first();
    expect($card->provider_url)->toBe('https://gym.example/members')
        ->and($card->code_payload)->toBeNull();

    actingAs($users[0])->get("/m/wallet/{$card->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('wallet/show')
            ->where('card.providerUrl', 'https://gym.example/members')
            ->where('card.providerHost', 'gym.example')
            ->where('card.codePayload', null));
});

it('rejects a non-HTTPS provider website', function () {
    [, $users] = walletP2Family();
    actingAs($users[0])->from('/m/wallet/new')->post('/m/wallet', [
        'name' => 'Http card',
        'type' => 'custom',
        'provider_url' => 'http://gym.example/members',
    ])->assertRedirect('/m/wallet/new')->assertSessionHasErrors('provider_url');

    actingAs($users[0])->from('/m/wallet/new')->post('/m/wallet', [
        'name' => 'Script card',
        'type' => 'custom',
        'provider_url' => 'javascript:alert(1)',
    ])->assertSessionHasErrors('provider_url');

    expect(WalletCard::query()->count())->toBe(0);
});

it('hides a provider website from another adult on a private card', function () {
    [, $users] = walletP2Family();
    actingAs($users[1])->post('/m/wallet', [
        'name' => 'Private portal',
        'type' => 'custom',
        'provider_url' => 'https://private.example/account',
        'visibility' => 'private',
    ])->assertRedirect();
    $card = WalletCard::query()->first();

    actingAs($users[0])->get("/m/wallet/{$card->id}")->assertNotFound();
    actingAs($users[2])->get("/m/wallet/{$card->id}")->assertNotFound();
    actingAs($users[1])->get("/m/wallet/{$card->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('card.providerHost', 'private.example'));
});

it('does not put the provider website on the wallet list or search', function () {
    [, $users] = walletP2Family();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Named portal card',
        'type' => 'custom',
        'provider_url' => 'https://secret-host.example/login',
    ])->assertRedirect();

    actingAs($users[0])->get('/m/wallet')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('wallet/index')
            ->has('cards', 1)
            ->missing('cards.0.providerUrl')
            ->missing('cards.0.providerHost'));

    actingAs($users[0])->get('/search?q=secret-host.example')
        ->assertInertia(fn ($page) => $page->has('results', 0));
});

it('clears a provider website when the field is emptied', function () {
    [, $users] = walletP2Family();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Portal',
        'type' => 'custom',
        'provider_url' => 'https://provider.example/login',
    ])->assertRedirect();
    $card = WalletCard::query()->first();

    actingAs($users[0])->patch("/m/wallet/{$card->id}", [
        'name' => 'Portal',
        'type' => 'custom',
        'provider_url' => '',
    ])->assertRedirect();

    expect($card->fresh()->provider_url)->toBeNull();
});

it('keeps sensitive wallet detail, checkout and photo responses out of shared caches', function () {
    [, $users] = walletP2Family();
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Cache card',
        'type' => 'loyalty',
        'card_number' => 'LIB-204418',
        'code_payload' => 'LIB-204418',
        'barcode_format' => 'code128',
    ])->assertRedirect();
    $card = WalletCard::query()->first();
    actingAs($users[0])->post("/m/wallet/{$card->id}/photos/front", [
        'photo' => UploadedFile::fake()->create('front.jpg', 40, 'image/jpeg'),
    ])->assertRedirect();
    $card->refresh();
    $photo = '/m/wallet/'.$card->id.'/photos/front?k='.substr(md5((string) $card->photo_path), 0, 8);

    foreach (["/m/wallet/{$card->id}", "/m/wallet/{$card->id}/present", "/m/wallet/{$card->id}/edit", $photo] as $url) {
        $header = (string) actingAs($users[0])->get($url)->assertOk()->headers->get('Cache-Control');
        expect($header)->toContain('private')
            ->and($header)->toContain('no-store')
            ->and($header)->not->toContain('public');
    }

    $sw = (string) file_get_contents(public_path('sw.js'));
    expect($sw)->not->toContain("addEventListener('fetch'")
        ->and($sw)->not->toContain('caches.open')
        ->and($sw)->not->toContain('cache.put');
});

it('shows Polish provider website copy', function () {
    [, $users] = walletP2Family();
    $users[0]->update(['locale' => 'pl']);
    actingAs($users[0])->post('/m/wallet', [
        'name' => 'Portal',
        'type' => 'custom',
        'provider_url' => 'https://provider.example/login',
    ])->assertRedirect();
    $card = WalletCard::query()->first();

    actingAs($users[0])->get("/m/wallet/{$card->id}")
        ->assertInertia(fn ($page) => $page->where('translations.wallet.provider_open', 'Otwórz stronę dostawcy')
            ->where('card.providerHost', 'provider.example'));
});
