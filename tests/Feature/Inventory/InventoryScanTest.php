<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Modules\Inventory\InventoryBarcodes;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryProductPackage;
use Modules\Inventory\InventoryQr;

use function Pest\Laravel\actingAs;

function scanFamily(int $members = 1): array
{
    $users = User::factory()->count($members)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id]);
    foreach ($users as $i => $u) {
        $family->members()->attach($u, ['role' => $i === 0 ? 'admin' : 'member']);
    }
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    InventoryLocation::ensureDefaults($family->id);

    return [$family, $users];
}

function scanProduct(string $name = 'Milk'): InventoryProduct
{
    $item = InventoryItem::create([
        'name' => $name,
        'quantity' => 2,
        'unit' => 'L',
        'category' => 'food',
        'location' => 'fridge',
        'min_quantity' => 0,
        'auto_replenish' => true,
    ]);

    return InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
}

it('resolves a known barcode without writing stock', function () {
    [, $users] = scanFamily();
    $product = scanProduct();
    InventoryBarcodes::register($product, '4006381333931', 'ean13');
    $before = InventoryMovement::query()->count();

    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => '4006381333931', 'format' => 'ean13'])
        ->assertOk()
        ->assertJsonPath('kind', 'product')
        ->assertJsonPath('product.name', 'Milk')
        ->assertJsonPath('stock.onHand', '2');

    expect(InventoryMovement::query()->count())->toBe($before);
});

it('resolves equivalent UPC-A and EAN-13 encodings to the same product', function () {
    [, $users] = scanFamily();
    $product = scanProduct('Soap');
    InventoryBarcodes::register($product, '036000291452', 'upca');

    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => '0036000291452', 'format' => 'ean13'])
        ->assertOk()
        ->assertJsonPath('product.publicId', $product->public_id)
        ->assertJsonPath('gtin14', '00036000291452');
});

it('resolves a package barcode with the package conversion', function () {
    [, $users] = scanFamily();
    $product = scanProduct('Yogurt');
    $package = InventoryProductPackage::query()->create([
        'product_id' => $product->id,
        'name' => '4-pack',
        'purchase_unit_id' => $product->stock_unit_id,
        'stock_quantity' => '4',
    ]);
    InventoryBarcodes::register($product, '5901234123457', 'ean13', $package->id);

    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => '5901234123457'])
        ->assertOk()
        ->assertJsonPath('package.name', '4-pack')
        ->assertJsonPath('package.stockQuantity', '4');
});

it('returns an unknown valid barcode without creating a product', function () {
    [, $users] = scanFamily();
    $before = InventoryProduct::query()->count();

    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => '4006381333931'])
        ->assertOk()
        ->assertJsonPath('kind', 'unknown')
        ->assertJsonPath('off', null);

    expect(InventoryProduct::query()->count())->toBe($before);
});

it('rejects invalid barcodes and ambiguous eight-digit manual input', function () {
    [, $users] = scanFamily();

    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => '4006381333932'])
        ->assertStatus(422);
    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => '96385074'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('code');
    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => '96385074', 'format' => 'ean8'])
        ->assertOk()
        ->assertJsonPath('kind', 'unknown');
});

it('creates and assigns barcodes only after explicit confirmation', function () {
    [, $users] = scanFamily();
    actingAs($users[0])->post('/m/inventory/scan/create', [
        'name' => 'Tea',
        'barcode' => '4006381333931',
        'format' => 'ean13',
        'stock_unit' => 'boxes',
    ])->assertSessionHasErrors('confirm');

    actingAs($users[0])->post('/m/inventory/scan/create', [
        'name' => 'Tea',
        'barcode' => '4006381333931',
        'format' => 'ean13',
        'stock_unit' => 'boxes',
        'confirm' => '1',
    ])->assertRedirect();

    $product = InventoryProduct::query()->where('name', 'Tea')->firstOrFail();
    expect($product->barcodes()->where('gtin14', '04006381333931')->exists())->toBeTrue();

    actingAs($users[0])->post('/m/inventory/scan/assign', [
        'product_id' => $product->id,
        'barcode' => '4006381333931',
        'format' => 'ean13',
        'confirm' => '1',
    ])->assertSessionHasErrors('barcode');
});

it('opens authenticated product and location QR links and keeps them stable after rename', function () {
    [, $users] = scanFamily();
    $product = scanProduct('Rice');
    $location = InventoryLocation::query()->where('key', 'pantry')->firstOrFail();
    $productUrl = InventoryQr::productUrl($product->public_id);
    $locationUrl = InventoryQr::locationUrl((string) $location->public_id);

    expect($productUrl)->toContain('/m/inventory/p/'.$product->public_id)
        ->and($productUrl)->not->toContain('familywell.org')
        ->and(InventoryQr::parse($productUrl)['publicId'])->toBe($product->public_id);

    actingAs($users[0])->get('/m/inventory/p/'.$product->public_id)->assertRedirect('/m/inventory/products/'.$product->public_id);
    actingAs($users[0])->get('/m/inventory/l/'.$location->public_id)->assertOk();

    $product->update(['name' => 'Basmati']);
    $location->update(['name' => 'Cupboard']);
    expect(InventoryQr::productUrl($product->fresh()->public_id))->toBe($productUrl)
        ->and(InventoryQr::locationUrl((string) $location->fresh()->public_id))->toBe($locationUrl);

    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => $productUrl])
        ->assertOk()
        ->assertJsonPath('product.name', 'Basmati');
});

it('rejects external QR URLs and hides foreign or teen inventory scans', function () {
    [$family, $users] = scanFamily(2);
    $product = scanProduct();
    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);

    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => 'https://evil.example/m/inventory/p/'.$product->public_id])
        ->assertStatus(422);

    $other = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $other->id]);
    $familyB->members()->attach($other, ['role' => 'admin']);
    app(ModuleRegistry::class)->enable('inventory', $familyB->id);
    actingAs($other)->withSession(['active_family_id' => $familyB->id])
        ->get('/m/inventory/p/'.$product->public_id)
        ->assertNotFound();

    actingAs($teen)->withSession(['active_family_id' => $family->id])->get('/m/inventory/scan')->assertNotFound();
    actingAs($teen)->withSession(['active_family_id' => $family->id])->postJson('/m/shopping/scan/resolve', ['code' => '4006381333931'])->assertNotFound();
});

it('sends guests through login and does not leak stock on a shopping barcode lookup', function () {
    [, $users] = scanFamily();
    $product = scanProduct();
    InventoryBarcodes::register($product, '4006381333931', 'ean13');

    $this->get('/m/inventory/p/'.$product->public_id)->assertRedirect('/login');
    expect(session('url.intended'))->toContain('/m/inventory/p/'.$product->public_id);

    actingAs($users[0])->postJson('/m/shopping/scan/resolve', ['code' => '4006381333931'])
        ->assertOk()
        ->assertJsonPath('kind', 'product')
        ->assertJsonMissingPath('stock')
        ->assertJsonMissingPath('locations');
});

it('identifies archived products and locations and refuses archived barcode reassignment', function () {
    [, $users] = scanFamily();
    $product = scanProduct('Old jam');
    InventoryBarcodes::register($product, '4006381333931', 'ean13');
    $product->update(['archived_at' => now()]);
    $location = InventoryLocation::query()->where('key', 'garage')->firstOrFail();
    $location->update(['archived_at' => now()]);

    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => '4006381333931'])
        ->assertOk()
        ->assertJsonPath('product.archived', true);

    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => InventoryQr::locationUrl((string) $location->public_id)])
        ->assertOk()
        ->assertJsonPath('location.archived', true);

    $other = scanProduct('New jam');
    actingAs($users[0])->post('/m/inventory/scan/assign', [
        'product_id' => $other->id,
        'barcode' => '4006381333931',
        'format' => 'ean13',
        'confirm' => '1',
    ])->assertSessionHasErrors('barcode');
});

it('translates scanner strings in every locale', function () {
    foreach (array_keys(Translations::LOCALES) as $locale) {
        foreach (['inventory.scan_title', 'inventory.scan_permission_denied', 'inventory.labels_print_hint', 'shopping.scan_product'] as $key) {
            expect(Translations::get($key, $locale))->not->toBe($key);
        }
    }
});

it('reports a deleted product QR without mutating stock', function () {
    [, $users] = scanFamily();
    $product = scanProduct('Gone');
    $url = InventoryQr::productUrl($product->public_id);
    $product->delete();
    $before = InventoryMovement::query()->count();

    actingAs($users[0])->postJson('/m/inventory/scan/resolve', ['code' => $url])
        ->assertOk()
        ->assertJsonPath('kind', 'missing');

    expect(InventoryMovement::query()->count())->toBe($before);
});

it('rejects unsafe scan return paths', function () {
    expect(InventoryQr::safeReturnPath('https://evil.example'))->toBe('/m/inventory/scan')
        ->and(InventoryQr::safeReturnPath('//evil.example'))->toBe('/m/inventory/scan')
        ->and(InventoryQr::safeReturnPath('/m/inventory/receive'))->toBe('/m/inventory/receive');
});
