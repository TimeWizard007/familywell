<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\Barcode;
use Modules\Inventory\InventoryBarcodes;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryOff;
use Modules\Inventory\InventoryOffCache;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventorySetting;

use function Pest\Laravel\actingAs;

function offFamily(): array
{
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    InventoryLocation::ensureDefaults($family->id);

    return [$family, $user];
}

function offProduct(): InventoryProduct
{
    $item = InventoryItem::create(['name' => 'Milk', 'quantity' => 2, 'unit' => 'L', 'location' => 'fridge']);

    return InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
}

function offFound(string $code = '3017620422003'): array
{
    return [
        'status' => 'success',
        'result' => ['id' => 'product_found'],
        'product' => [
            'code' => $code,
            'product_name' => 'Hazelnut spread',
            'generic_name' => 'Sweet spread',
            'brands' => 'Example Brand',
            'quantity' => '400 g',
            'categories' => 'Spreads, Sweet spreads',
            'image_front_url' => 'https://images.openfoodfacts.org/images/products/301/762/042/2003/front_en.400.jpg',
        ],
    ];
}

it('makes zero Open Food Facts requests when lookup is disabled', function () {
    Http::fake();
    [, $user] = offFamily();
    actingAs($user)->postJson('/m/inventory/scan/resolve', ['code' => '3017620422003'])->assertOk()->assertJsonPath('kind', 'unknown');
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003'])->assertStatus(422);
    Http::assertNothingSent();
});

it('looks up an unknown barcode only after an explicit enabled request', function () {
    Http::fake([
        'world.openfoodfacts.org/*' => Http::response(offFound(), 200),
    ]);
    [$family, $user] = offFamily();
    InventorySetting::current($family->id)->update(['off_enabled' => true]);
    actingAs($user)->postJson('/m/inventory/scan/resolve', ['code' => '3017620422003'])->assertOk();
    Http::assertNothingSent();

    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003', 'format' => 'ean13'])
        ->assertOk()
        ->assertJsonPath('kind', 'suggestion')
        ->assertJsonPath('suggestion.name', 'Hazelnut spread')
        ->assertJsonPath('suggestion.packageResolved', true)
        ->assertJsonPath('suggestion.packageQuantity', '400');
    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v3/product/3017620422003')
        && $request->hasHeader('User-Agent', InventoryOff::USER_AGENT)
        && ! str_contains($request->url(), 'family'));
});

it('does not look up a barcode that the local catalog already owns', function () {
    Http::fake();
    [$family, $user] = offFamily();
    InventorySetting::current($family->id)->update(['off_enabled' => true]);
    $product = offProduct();
    InventoryBarcodes::register($product, '3017620422003', 'ean13');
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003', 'format' => 'ean13'])
        ->assertOk()
        ->assertJsonPath('kind', 'local');
    Http::assertNothingSent();
});

it('submits EAN-8, UPC-A and expanded UPC-E without GTIN-14 padding', function () {
    Http::fake(['world.openfoodfacts.org/*' => Http::response(['status' => 'failure', 'result' => ['id' => 'product_not_found']], 200)]);
    [$family, $user] = offFamily();
    InventorySetting::current($family->id)->update(['off_enabled' => true]);

    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '96385074', 'format' => 'ean8'])->assertOk();
    Http::assertSent(fn ($request) => str_contains($request->url(), '/product/96385074?'));

    Http::fake(['world.openfoodfacts.org/*' => Http::response(['status' => 'failure'], 200)]);
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '036000291452', 'format' => 'upca'])->assertOk();
    Http::assertSent(fn ($request) => str_contains($request->url(), '/product/036000291452?'));
    Http::assertSent(fn ($request) => str_contains($request->url(), '/product/0036000291452?'));

    $upce = '01234565';
    Http::fake(['world.openfoodfacts.org/*' => Http::response(['status' => 'failure'], 200)]);
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => $upce, 'format' => 'upce'])->assertOk();
    $expanded = Barcode::expandUpce($upce);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/product/'.$expanded.'?'));
    expect(InventoryOff::lookupCodes(Barcode::normalize('96385074', 'ean8')))->toBe(['96385074']);
});

it('handles missing products, timeouts, rate limits and invalid JSON', function () {
    [$family, $user] = offFamily();
    InventorySetting::current($family->id)->update(['off_enabled' => true]);

    Http::fake(function ($request) {
        $url = $request->url();
        if (str_contains($url, '3017620422003')) {
            return Http::response(['status' => 'failure', 'result' => ['id' => 'product_not_found']], 200);
        }
        if (str_contains($url, '4006381333931')) {
            return Http::response('nope', 429);
        }
        if (str_contains($url, '5901234123457')) {
            return Http::response('not-json', 200);
        }

        throw new ConnectionException('timeout');
    });
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003'])->assertOk()->assertJsonPath('kind', 'not_found');
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '4006381333931'])->assertOk()->assertJsonPath('kind', 'unavailable');
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '5901234123457'])->assertOk()->assertJsonPath('kind', 'unavailable');
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '96385074', 'format' => 'ean8'])->assertOk()->assertJsonPath('kind', 'unavailable');
});

it('reuses a cache hit and fetches again after expiry', function () {
    Http::fake(['world.openfoodfacts.org/*' => Http::response(offFound(), 200)]);
    [$family, $user] = offFamily();
    InventorySetting::current($family->id)->update(['off_enabled' => true]);
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003'])->assertOk();
    Http::assertSentCount(1);
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003'])->assertOk()->assertJsonPath('cached', true);
    Http::assertSentCount(1);

    InventoryOffCache::query()->where('gtin14', '03017620422003')->update(['expires_at' => now()->subMinute()]);
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003'])->assertOk()->assertJsonPath('cached', false);
    Http::assertSentCount(2);
});

it('accepts edited metadata without overwriting later catalog edits or changing stock', function () {
    Http::fake(['world.openfoodfacts.org/*' => Http::response(offFound(), 200)]);
    [$family, $user] = offFamily();
    InventorySetting::current($family->id)->update(['off_enabled' => true]);
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003'])->assertOk();
    $before = InventoryMovement::query()->count();

    actingAs($user)->post('/m/inventory/scan/create', [
        'name' => 'Family spread',
        'barcode' => '3017620422003',
        'format' => 'ean13',
        'stock_unit' => 'g',
        'confirm' => true,
        'brand' => 'Our brand',
        'accept_off' => true,
        'confirm_package' => true,
        'package_quantity' => '400',
        'package_unit' => 'g',
    ])->assertRedirect();

    $product = InventoryProduct::query()->where('name', 'Family spread')->firstOrFail();
    expect($product->brand)->toBe('Our brand')
        ->and($product->off_attribution)->toBe('Open Food Facts')
        ->and($product->image_path)->toBeNull()
        ->and(InventoryMovement::query()->count())->toBe($before)
        ->and($product->packages()->count())->toBe(1);

    $product->update(['brand' => 'Edited']);
    expect($product->fresh()->brand)->toBe('Edited');
});

it('stores an accepted image with attribution and rejects unsafe images', function () {
    config(['inventory.off_accept_images' => true]);
    Storage::fake('r2');
    $jpeg = file_get_contents(base_path('tests/fixtures/off-front.jpg'));
    $before = glob(sys_get_temp_dir().'/off*') ?: [];
    Http::fake([
        'world.openfoodfacts.org/*' => Http::response(offFound(), 200),
        'images.openfoodfacts.org/*' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']),
    ]);
    [$family, $user] = offFamily();
    InventorySetting::current($family->id)->update(['off_enabled' => true]);
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003'])->assertOk();
    actingAs($user)->post('/m/inventory/scan/create', [
        'name' => 'Spread',
        'barcode' => '3017620422003',
        'format' => 'ean13',
        'stock_unit' => 'g',
        'confirm' => true,
        'accept_off' => true,
        'accept_image' => true,
    ])->assertRedirect();
    $product = InventoryProduct::query()->where('name', 'Spread')->firstOrFail();
    $after = glob(sys_get_temp_dir().'/off*') ?: [];
    expect($product->image_path)->not->toBeNull()
        ->and($product->image_license)->toBe('CC-BY-SA')
        ->and($product->image_attribution)->toContain('Open Food Facts')
        ->and(array_diff($after, $before))->toBe([]);

    expect(InventoryOff::safeImageUrl('https://127.0.0.1/secret.jpg'))->toBeNull()
        ->and(InventoryOff::safeImageUrl('https://evil.example/x.jpg'))->toBeNull()
        ->and(InventoryOff::safeImageUrl('http://images.openfoodfacts.org/x.jpg'))->toBeNull();

    InventoryOffCache::query()->where('gtin14', '03017620422003')->update(['image_url' => 'https://evil.example/x.svg']);
    expect(fn () => InventoryOff::attachAcceptedImage($product, '03017620422003'))->toThrow(ValidationException::class);
});

it('rejects Open Food Facts image redirects and private destinations', function () {
    config(['inventory.off_accept_images' => true]);
    Storage::fake('r2');
    Http::fake([
        'world.openfoodfacts.org/*' => Http::response(offFound(), 200),
        'images.openfoodfacts.org/*' => Http::response('', 302, ['Location' => 'https://127.0.0.1/secret.jpg']),
    ]);
    [$family, $user] = offFamily();
    InventorySetting::current($family->id)->update(['off_enabled' => true]);
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003'])->assertOk();
    actingAs($user)->post('/m/inventory/scan/create', [
        'name' => 'Redirect spread',
        'barcode' => '3017620422003',
        'format' => 'ean13',
        'stock_unit' => 'g',
        'confirm' => true,
        'accept_off' => true,
        'accept_image' => true,
    ])->assertSessionHasErrors('accept_image');
    $product = InventoryProduct::query()->where('name', 'Redirect spread')->first();
    expect($product?->image_path)->toBeNull();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '127.0.0.1'));

    expect(fn () => InventoryOff::publicIps('localhost'))->toThrow(ValidationException::class)
        ->and(fn () => InventoryOff::publicIps('127.0.0.1'))->toThrow(ValidationException::class);
    try {
        InventoryOff::publicIps('::1');
        expect(false)->toBeTrue();
    } catch (ValidationException) {
        expect(true)->toBeTrue();
    }

    $resolved = InventoryOff::curlResolve('images.openfoodfacts.org', 443);
    expect($resolved)->not->toBeEmpty();
    foreach ($resolved as $entry) {
        expect($entry)->toStartWith('images.openfoodfacts.org:443:');
        $ip = preg_replace('/^images\\.openfoodfacts\\.org:443:/', '', $entry);
        $ip = trim((string) $ip, '[]');
        expect(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))->not->toBeFalse();
    }
});

it('lets a family create a product while Open Food Facts is failing', function () {
    Http::fake(['world.openfoodfacts.org/*' => Http::response('down', 503)]);
    [$family, $user] = offFamily();
    InventorySetting::current($family->id)->update(['off_enabled' => true]);
    actingAs($user)->postJson('/m/inventory/scan/off', ['code' => '3017620422003'])->assertOk()->assertJsonPath('kind', 'unavailable');
    actingAs($user)->post('/m/inventory/scan/create', [
        'name' => 'Manual spread',
        'barcode' => '3017620422003',
        'format' => 'ean13',
        'stock_unit' => 'g',
        'confirm' => true,
    ])->assertRedirect();
    expect(InventoryProduct::query()->where('name', 'Manual spread')->exists())->toBeTrue();
});
