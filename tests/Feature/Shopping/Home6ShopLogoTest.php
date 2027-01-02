<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Media\StoredImage;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Shopping\ShoppingShop;
use Modules\Wallet\WalletCard;

function home6ShopFamily(int $members = 3): array
{
    test()->withoutVite();
    $users = User::factory()->count($members)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id, 'timezone' => 'Europe/Bucharest']);
    $family->members()->attach($users[0], ['role' => 'admin']);
    $family->members()->attach($users[1], ['role' => 'member']);
    if ($members > 2) {
        $family->members()->attach($users[2], ['role' => 'teen']);
    }
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    app(ModuleRegistry::class)->enable('wallet', $family->id);
    app(ModuleRegistry::class)->enable('spending', $family->id);
    Storage::fake(StoredImage::disk());

    return [$family, $users];
}

it('uploads, replaces and removes a custom shop logo without dropping automatic retrieval', function () {
    [, $users] = home6ShopFamily();
    $shop = ShoppingShop::create(['name' => 'Lidl']);
    expect($shop->logoUrl())->toBe('/brands/lidl.png');

    $this->actingAs($users[1])->post("/m/shopping/shops/{$shop->id}/logo", [
        'photo' => UploadedFile::fake()->create('logo.jpg', 40, 'image/jpeg'),
        'photo_thumb' => UploadedFile::fake()->create('logo-thumb.jpg', 10, 'image/jpeg'),
    ])->assertRedirect();

    $shop->refresh();
    expect($shop->hasCustomLogo())->toBeTrue()
        ->and($shop->logoUrl())->toContain('/m/shopping/shops/'.$shop->id.'/logo')
        ->and($shop->automaticLogoUrl())->toBe('/brands/lidl.png');
    Storage::disk(StoredImage::disk())->assertExists([$shop->logo_path, StoredImage::thumbPath($shop->logo_path)]);

    $first = $shop->logo_path;
    $this->actingAs($users[1])->post("/m/shopping/shops/{$shop->id}/logo", [
        'photo' => UploadedFile::fake()->create('logo2.png', 40, 'image/png'),
    ])->assertRedirect();
    $shop->refresh();
    expect($shop->logo_path)->not->toBe($first);
    Storage::disk(StoredImage::disk())->assertMissing($first);

    $logo = $this->actingAs($users[1])->get($shop->logoUrl())->assertOk();
    expect($logo->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=31536000');

    $this->actingAs($users[1])->delete("/m/shopping/shops/{$shop->id}/logo")->assertRedirect();
    $shop->refresh();
    expect($shop->logo_path)->toBeNull()->and($shop->logoUrl())->toBe('/brands/lidl.png');
});

it('keeps a custom logo across rename and does not let automatic matching overwrite it', function () {
    [, $users] = home6ShopFamily();
    $shop = ShoppingShop::create(['name' => 'Corner Bakery']);
    $this->actingAs($users[0])->post("/m/shopping/shops/{$shop->id}/logo", [
        'photo' => UploadedFile::fake()->create('bakery.jpg', 30, 'image/jpeg'),
    ])->assertRedirect();
    $path = $shop->fresh()->logo_path;

    $this->actingAs($users[0])->patch("/m/shopping/shops/{$shop->id}", ['name' => 'Lidl'])->assertRedirect();
    $shop->refresh();
    expect($shop->name)->toBe('Lidl')
        ->and($shop->brand)->toBe('lidl')
        ->and($shop->logo_path)->toBe($path)
        ->and($shop->logoUrl())->toContain('/logo');
});

it('keeps the survivor custom logo on merge and deletes the discarded file', function () {
    [, $users] = home6ShopFamily();
    $keep = ShoppingShop::create(['name' => 'Keep Shop']);
    $away = ShoppingShop::create(['name' => 'Away Shop']);
    $this->actingAs($users[0])->post("/m/shopping/shops/{$keep->id}/logo", [
        'photo' => UploadedFile::fake()->create('keep.jpg', 30, 'image/jpeg'),
    ])->assertRedirect();
    $this->actingAs($users[0])->post("/m/shopping/shops/{$away->id}/logo", [
        'photo' => UploadedFile::fake()->create('away.jpg', 30, 'image/jpeg'),
    ])->assertRedirect();
    $keepPath = $keep->fresh()->logo_path;
    $awayPath = $away->fresh()->logo_path;

    $this->actingAs($users[0])->patch("/m/shopping/shops/{$away->id}", ['name' => 'Keep Shop'])->assertRedirect();

    expect(ShoppingShop::query()->where('name', 'Keep Shop')->count())->toBe(1)
        ->and($keep->fresh()->logo_path)->toBe($keepPath);
    Storage::disk(StoredImage::disk())->assertExists($keepPath);
    Storage::disk(StoredImage::disk())->assertMissing($awayPath);
});

it('rejects svg logos and hides custom logos from guests and other families', function () {
    [$family, $users] = home6ShopFamily();
    $shop = ShoppingShop::create(['name' => 'Private Logo Shop']);
    $this->actingAs($users[0])->post("/m/shopping/shops/{$shop->id}/logo", [
        'photo' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml'),
    ])->assertSessionHasErrors('photo');

    $this->actingAs($users[0])->post("/m/shopping/shops/{$shop->id}/logo", [
        'photo' => UploadedFile::fake()->create('logo.jpg', 30, 'image/jpeg'),
    ])->assertRedirect();
    $url = $shop->fresh()->logoUrl();

    auth()->logout();
    $this->get($url)->assertRedirect('/login');

    $other = User::factory()->create();
    $otherFamily = Family::factory()->create(['owner_id' => $other->id]);
    $otherFamily->members()->attach($other, ['role' => 'admin']);
    app(ModuleRegistry::class)->enable('shopping', $otherFamily->id);
    session(['active_family_id' => $otherFamily->id]);
    CurrentFamily::set($otherFamily->id);
    $this->actingAs($other)->get("/m/shopping/shops/{$shop->id}/logo")->assertNotFound();
});

it('shows wallet overview front thumbs and shop logos without back photos or private leaks', function () {
    [, $users] = home6ShopFamily();
    $shop = ShoppingShop::create(['name' => 'Costco']);
    $this->actingAs($users[0])->post('/m/wallet', [
        'name' => 'Photo card',
        'type' => 'loyalty',
        'visibility' => 'family',
        'shopping_shop_id' => $shop->id,
        'code_payload' => 'PHOTO-1',
        'barcode_format' => 'code128',
    ])->assertRedirect();
    $photo = WalletCard::query()->where('name', 'Photo card')->first();
    $this->actingAs($users[0])->post("/m/wallet/{$photo->id}/photos/front", [
        'photo' => UploadedFile::fake()->create('front.jpg', 40, 'image/jpeg'),
        'photo_thumb' => UploadedFile::fake()->create('front-thumb.jpg', 10, 'image/jpeg'),
    ])->assertRedirect();
    $this->actingAs($users[0])->post("/m/wallet/{$photo->id}/photos/back", [
        'photo' => UploadedFile::fake()->create('back.jpg', 40, 'image/jpeg'),
    ])->assertRedirect();

    $this->actingAs($users[1])->post('/m/wallet', [
        'name' => 'Private photo',
        'type' => 'membership',
        'visibility' => 'private',
        'code_payload' => 'SECRET-1',
        'barcode_format' => 'code128',
    ])->assertRedirect();
    $private = WalletCard::query()->where('name', 'Private photo')->first();
    $this->actingAs($users[1])->post("/m/wallet/{$private->id}/photos/front", [
        'photo' => UploadedFile::fake()->create('secret.jpg', 30, 'image/jpeg'),
    ])->assertRedirect();

    $this->actingAs($users[0])->post('/m/wallet', [
        'name' => 'Adults card',
        'type' => 'named',
        'visibility' => 'adults',
        'shopping_shop_id' => $shop->id,
        'code_payload' => 'ADULT-1',
        'barcode_format' => 'code128',
    ])->assertRedirect();
    $adults = WalletCard::query()->where('name', 'Adults card')->first();

    $this->actingAs($users[0])->get('/m/wallet')->assertInertia(fn ($page) => $page
        ->component('wallet/index')
        ->has('cards')
        ->where('cards', fn ($cards) => collect($cards)->contains(fn ($card) => $card['name'] === 'Photo card'
            && filled($card['photoFrontThumbUrl'])
            && str_contains($card['photoFrontThumbUrl'], 'v=thumb')
            && ! array_key_exists('photoBackUrl', $card)
            && ! array_key_exists('number', $card))
            && collect($cards)->contains(fn ($card) => $card['name'] === 'Adults card' && $card['shopLinked'] === true)
            && collect($cards)->doesntContain(fn ($card) => $card['name'] === 'Private photo')));

    $thumb = $this->actingAs($users[0])->get("/m/wallet/{$photo->id}/photos/front?v=thumb")->assertOk();
    expect($thumb->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
    $this->actingAs($users[0])->get("/m/wallet/{$private->id}/photos/front")->assertNotFound();
    $this->actingAs($users[2])->get('/m/wallet')->assertInertia(fn ($page) => $page
        ->where('cards', fn ($cards) => collect($cards)->doesntContain(fn ($card) => in_array($card['name'], ['Private photo', 'Adults card'], true))));
    $this->actingAs($users[2])->get("/m/wallet/{$adults->id}/photos/front")->assertNotFound();
});

it('reuses exact shopping logos on spending without writing a shop foreign key', function () {
    [, $users] = home6ShopFamily();
    ShoppingShop::create(['name' => 'Costco']);
    $this->actingAs($users[0])->get('/m/spending')->assertInertia(fn ($page) => $page
        ->where('shopLogos.Costco', '/brands/costco.png')
        ->missing('shopLogos.Unknown Stall'));
});
