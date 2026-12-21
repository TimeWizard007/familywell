<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssetCare;
use Modules\Inventory\InventoryAssetDocument;
use Modules\Inventory\InventoryAssetFiles;
use Modules\Inventory\InventoryAssetNotificationDelivery;
use Modules\Inventory\InventoryAssetNotifications;
use Modules\Inventory\InventoryAssetPlan;
use Modules\Inventory\InventoryAssetReminder;
use Modules\Inventory\InventoryAssetReminders;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryFileCleanup;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryQr;
use Modules\Inventory\InventoryReceipts;
use Modules\Inventory\InventoryScan;
use Modules\Inventory\InventorySetting;
use Modules\Inventory\InventoryShoppingOccurrence;
use Modules\Inventory\InventoryStock;
use Modules\Inventory\InventoryWarehouse;
use Modules\Shopping\Quantity;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

use function Pest\Laravel\actingAs;

function inventoryP5Family(): array
{
    $user = User::factory()->create(['locale' => 'en']);
    $family = Family::factory()->create(['owner_id' => $user->id, 'timezone' => 'Europe/Warsaw']);
    $family->members()->attach($user, ['role' => 'admin']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    InventoryLocation::ensureDefaults($family->id);

    return [$family, $user];
}

function inventoryP5AssetProduct(string $name = 'SSD'): InventoryProduct
{
    $row = InventoryItem::create(['name' => $name, 'quantity' => null, 'unit' => 'pieces', 'location' => 'office']);
    $product = InventoryProduct::query()->where('legacy_item_id', $row->id)->firstOrFail();
    $product->update(['tracking_mode' => 'asset', 'auto_replenish' => false, 'stock_unit_id' => $product->stock_unit_id]);

    return $product->fresh('stockUnit');
}

function inventoryP5Buy(InventoryProduct $product, User $user, string $qty = '3'): InventoryShoppingOccurrence
{
    $list = ShoppingList::create(['name' => 'Shop', 'created_by' => $user->id]);
    $shop = ShoppingItem::create([
        'shopping_list_id' => $list->id,
        'name' => $product->name,
        'created_by' => $user->id,
        'inventory_product_id' => $product->id,
        'quantity_mode' => Quantity::STRUCTURED,
        'quantity_amount' => $qty,
        'quantity_unit' => 'pcs',
        'quantity' => $qty.' pcs',
    ]);
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => true])->assertRedirect();

    return InventoryShoppingOccurrence::query()->where('shopping_item_id', $shop->id)->firstOrFail();
}

it('keeps an asset purchase pending until identified instances are registered', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $occurrence = inventoryP5Buy($product, $user, '3');
    expect($occurrence->status)->toBe('pending')
        ->and(InventoryReceipts::tryAutomatic($occurrence, $user->id))->toBeFalse()
        ->and(InventoryStock::onHand($product->fresh()) ?? '0')->toBe('0');
    expect(fn () => InventoryReceipts::receive($occurrence->fresh(), [
        'quantity' => '3',
        'location_id' => InventoryLocation::where('key', 'office')->value('id'),
        'idempotency_key' => 'no-assets',
    ], $user->id))->toThrow(ValidationException::class);
});

it('registers a single asset from a shopping occurrence', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct('Phone');
    $occurrence = inventoryP5Buy($product, $user, '1');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    $result = InventoryReceipts::receive($occurrence, [
        'count' => 1,
        'location_id' => $office->id,
        'serial_number' => 'SN-1',
        'idempotency_key' => 'one',
    ], $user->id);
    expect($result['occurrence']['status'])->toBe('complete')
        ->and(InventoryAsset::query()->count())->toBe(1)
        ->and(InventoryStock::onHand($product->fresh()))->toBe('1')
        ->and(InventoryAssets::invariant($product->fresh())['ok'])->toBeTrue();
});

it('receives identical assets into two locations without inventing extras', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $occurrence = inventoryP5Buy($product, $user, '3');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    $garage = InventoryLocation::where('key', 'garage')->first() ?? InventoryLocation::query()->where('key', '!=', 'office')->firstOrFail();
    InventoryReceipts::receive($occurrence, [
        'lines' => [
            ['location_id' => $office->id, 'count' => 2, 'quantity' => '2'],
            ['location_id' => $garage->id, 'count' => 1, 'quantity' => '1'],
        ],
        'idempotency_key' => 'split',
    ], $user->id);
    expect(InventoryAsset::query()->count())->toBe(3)
        ->and($occurrence->fresh()->status)->toBe('complete')
        ->and(InventoryAssets::invariant($product->fresh())['ok'])->toBeTrue();
});

it('keeps a partial asset receipt pending for the remainder', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $occurrence = inventoryP5Buy($product, $user, '3');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryReceipts::receive($occurrence, [
        'count' => 2,
        'location_id' => $office->id,
        'idempotency_key' => 'partial',
    ], $user->id);
    expect($occurrence->fresh()->status)->toBe('partial')
        ->and(InventoryReceipts::remainingAssets($occurrence->fresh()))->toBe(1)
        ->and(InventoryAsset::query()->count())->toBe(2);
});

it('rejects a fractional asset receipt quantity', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $occurrence = inventoryP5Buy($product, $user, '1');
    $occurrence->forceFill(['purchased_stock_quantity' => '1.5', 'confirmed_stock_quantity' => '1.5'])->save();
    expect(fn () => InventoryReceipts::receive($occurrence->fresh(), [
        'count' => 1,
        'location_id' => InventoryLocation::where('key', 'office')->value('id'),
        'idempotency_key' => 'frac',
    ], $user->id))->toThrow(ValidationException::class);
    expect(InventoryAsset::query()->count())->toBe(0);
});

it('replays an asset receipt idempotency key and rejects incompatible reuse', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $occurrence = inventoryP5Buy($product, $user, '2');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    $first = InventoryReceipts::receive($occurrence, [
        'count' => 1,
        'location_id' => $office->id,
        'idempotency_key' => 'same',
    ], $user->id);
    $replay = InventoryReceipts::receive($occurrence->fresh(), [
        'count' => 1,
        'location_id' => $office->id,
        'idempotency_key' => 'same',
    ], $user->id);
    expect($replay['replayed'] ?? false)->toBeTrue()
        ->and(InventoryAsset::query()->count())->toBe(1);
    expect(fn () => InventoryReceipts::receive($occurrence->fresh(), [
        'count' => 2,
        'location_id' => $office->id,
        'idempotency_key' => 'same',
    ], $user->id))->toThrow(ValidationException::class);
    unset($first);
});

it('rolls back a receipt when a serial is already taken', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, [
        'location_id' => $office->id,
        'serial_number' => 'DUP',
        'idempotency_key' => 'seed',
    ], $user->id);
    $occurrence = inventoryP5Buy($product, $user, '1');
    expect(fn () => InventoryReceipts::receive($occurrence, [
        'assets' => [['serial_number' => 'DUP']],
        'location_id' => $office->id,
        'idempotency_key' => 'dup-serial',
    ], $user->id))->toThrow(ValidationException::class);
    expect($occurrence->fresh()->status)->toBe('pending')
        ->and(InventoryAsset::query()->count())->toBe(1);
});

it('preserves registered assets when a shopping item is restored', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $occurrence = inventoryP5Buy($product, $user, '2');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryReceipts::receive($occurrence, [
        'count' => 1,
        'location_id' => $office->id,
        'idempotency_key' => 'keep',
    ], $user->id);
    $shop = ShoppingItem::query()->findOrFail($occurrence->shopping_item_id);
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => false])->assertRedirect();
    expect($occurrence->fresh()->status)->toBe('cancelled')
        ->and(InventoryAsset::query()->whereNull('archived_at')->count())->toBe(1)
        ->and(InventoryStock::onHand($product->fresh()))->toBe('1');
});

it('rejects unsafe reversal after an asset transfer', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $occurrence = inventoryP5Buy($product, $user, '1');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    $other = InventoryLocation::query()->where('id', '!=', $office->id)->whereNull('archived_at')->firstOrFail();
    $result = InventoryReceipts::receive($occurrence, [
        'count' => 1,
        'location_id' => $office->id,
        'idempotency_key' => 'rev',
    ], $user->id);
    $asset = InventoryAsset::query()->firstOrFail();
    InventoryAssets::transfer($product->fresh(), [
        'asset_ids' => [$asset->id],
        'to_location_id' => $other->id,
        'idempotency_key' => 'moved',
    ], $user->id);
    expect(fn () => InventoryStock::operate($product->fresh(), 'reverse', [
        'movement_id' => $result['movementId'],
        'idempotency_key' => 'undo',
    ], $user->id))->toThrow(ValidationException::class);
});

it('resolves product, asset, location and warehouse identities', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, ['location_id' => $office->id, 'idempotency_key' => 'scan'], $user->id);
    $asset = InventoryAsset::query()->firstOrFail();
    $warehouse = InventoryWarehouse::query()->firstOrFail();
    actingAs($user);
    expect(InventoryScan::resolve(InventoryQr::assetUrl($asset->public_id))['kind'])->toBe('asset')
        ->and(InventoryScan::resolve(InventoryQr::productUrl($product->public_id))['kind'])->toBe('product')
        ->and(InventoryScan::resolve(InventoryQr::locationUrl((string) $office->public_id))['kind'])->toBe('location')
        ->and(InventoryScan::resolve(InventoryQr::warehouseUrl((string) $warehouse->public_id))['kind'])->toBe('warehouse');
    expect(InventoryQr::parse(InventoryQr::assetUrl($asset->public_id))['publicId'])->toBe($asset->public_id);
    actingAs($user)->get('/m/inventory/a/'.$asset->public_id)->assertRedirect('/m/inventory/assets/'.$asset->public_id);
});

it('sends warranty and maintenance reminders once and suppresses closed assets', function () {
    Notification::fake();
    [$family, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, ['location_id' => $office->id, 'idempotency_key' => 'care'], $user->id);
    $asset = InventoryAsset::query()->firstOrFail();
    $today = FamilyClock::today($family->id);
    $asset->forceFill(['warranty_expires_on' => CarbonImmutable::parse($today)->addDays(7)->toDateString()])->save();
    InventoryAssetPlan::query()->create([
        'family_id' => $family->id,
        'asset_id' => $asset->id,
        'public_id' => str_repeat('a', 32),
        'due_on' => $today,
        'type' => 'cleaning',
        'title' => 'Clean',
    ]);
    InventoryAssetReminders::seedAsset($asset->fresh());
    InventoryAssetNotifications::resetStats();
    test()->artisan('inventory:check')->assertExitCode(0);
    $first = InventoryAssetNotificationDelivery::query()->where('status', 'sent')->count();
    expect($first)->toBeGreaterThan(0);
    test()->artisan('inventory:check')->assertExitCode(0);
    expect(InventoryAssetNotificationDelivery::query()->where('status', 'sent')->count())->toBe($first);

    $asset->forceFill(['status' => 'sold', 'location_id' => null])->save();
    InventoryAssetNotificationDelivery::query()->delete();
    Notification::fake();
    test()->artisan('inventory:check')->assertExitCode(0);
    expect(InventoryAssetNotificationDelivery::query()->where('status', 'sent')->count())->toBe(0);
    unset($user);
});

it('does not flood historical warranty reminders on first check', function () {
    Notification::fake();
    [$family, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, ['location_id' => $office->id, 'idempotency_key' => 'old'], $user->id);
    $asset = InventoryAsset::query()->firstOrFail();
    $asset->forceFill(['warranty_expires_on' => CarbonImmutable::parse(FamilyClock::today($family->id))->subDays(40)->toDateString()])->save();
    InventoryAssetReminders::seedFamily($family->id);
    expect(InventoryAssetReminder::query()->count())->toBe(0);
});

it('paginates more than 200 assets and searches the full set', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct('Bulk');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    for ($i = 0; $i < 201; $i++) {
        InventoryAssets::register($product, [
            'location_id' => $office->id,
            'name' => $i === 200 ? 'Needle SSD' : 'SSD '.$i,
            'idempotency_key' => 'bulk-'.$i,
        ], $user->id);
    }
    actingAs($user)->get('/m/inventory/assets?per_page=50&page=5')->assertOk()
        ->assertInertia(fn ($page) => $page->has('assets', 1)->where('page.total', 201)->where('page.hasMore', false));
    actingAs($user)->get('/m/inventory/assets?q=Needle')->assertOk()
        ->assertInertia(fn ($page) => $page->has('assets', 1)->where('assets.0.name', 'Needle SSD'));
});

it('isolates faked r2 storage per process', function () {
    Storage::fake('r2');
    $root = Storage::disk('r2')->path('');
    $token = $_SERVER['TEST_TOKEN'] ?? $_ENV['TEST_TOKEN'] ?? getenv('TEST_TOKEN') ?: (string) getmypid();
    expect($root)->toContain('framework/testing/disks/w')
        ->and($root)->toContain((string) $token);
});

it('queues cleanup when a private document file cannot be deleted', function () {
    Storage::fake('r2');
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, ['location_id' => $office->id, 'idempotency_key' => 'doc'], $user->id);
    $asset = InventoryAsset::query()->firstOrFail();
    $file = UploadedFile::fake()->createWithContent('manual.pdf', '%PDF-1.4 test');
    $doc = InventoryAssetCare::addDocument($asset, ['category' => 'manual', 'title' => 'Manual'], $file, $user->id);
    $row = InventoryAssetDocument::query()->firstOrFail();
    $disk = Storage::disk('r2');
    $path = InventoryAssetFiles::path((int) $asset->family_id, (int) $asset->id, 'documents', $row->storage_name);
    expect($disk->exists($path))->toBeTrue();
    $mock = Mockery::mock($disk)->makePartial();
    $mock->shouldReceive('delete')->andReturn(false);
    $mock->shouldReceive('exists')->andReturnUsing(fn ($p) => $disk->exists($p));
    Storage::set('r2', $mock);
    InventoryAssetCare::deleteDocument($row, $user->id);
    expect(InventoryAssetDocument::query()->count())->toBe(0)
        ->and(InventoryFileCleanup::query()->count())->toBe(1);
    unset($doc);
});

it('creates the next occurrence on repurchase and does not reregister old assets', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $occurrence = inventoryP5Buy($product, $user, '1');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryReceipts::receive($occurrence, [
        'count' => 1,
        'location_id' => $office->id,
        'idempotency_key' => 'first-buy',
    ], $user->id);
    $shop = ShoppingItem::query()->findOrFail($occurrence->shopping_item_id);
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => false])->assertRedirect();
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => true])->assertRedirect();
    $next = InventoryShoppingOccurrence::query()->where('shopping_item_id', $shop->id)->orderByDesc('occurrence_no')->firstOrFail();
    expect($next->id)->not->toBe($occurrence->id)
        ->and($next->occurrence_no)->toBe(2)
        ->and($next->status)->toBe('pending')
        ->and(InventoryAsset::query()->count())->toBe(1);
});

it('reverses an unmoved asset receipt and restores remaining quantity', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $occurrence = inventoryP5Buy($product, $user, '1');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    $result = InventoryReceipts::receive($occurrence, [
        'count' => 1,
        'location_id' => $office->id,
        'idempotency_key' => 'rev-ok',
    ], $user->id);
    InventoryStock::operate($product->fresh(), 'reverse', [
        'movement_id' => $result['movementId'],
        'idempotency_key' => 'undo-ok',
    ], $user->id);
    expect(InventoryStock::onHand($product->fresh()) ?? '0')->toBe('0')
        ->and($occurrence->fresh()->status)->toBe('pending')
        ->and(InventoryAssets::invariant($product->fresh())['ok'])->toBeTrue()
        ->and(InventoryStock::reconstruct($product->fresh())['match'])->toBeTrue();
});

it('keeps consumable automatic receipt while asset purchases stay pending', function () {
    [, $user] = inventoryP5Family();
    InventorySetting::current()->update(['auto_receive' => true]);
    $milk = InventoryItem::create(['name' => 'Milk', 'quantity' => 0, 'unit' => 'L', 'location' => 'fridge']);
    $consumable = InventoryProduct::query()->where('legacy_item_id', $milk->id)->firstOrFail();
    $list = ShoppingList::create(['name' => 'Auto', 'created_by' => $user->id]);
    $shop = ShoppingItem::create([
        'shopping_list_id' => $list->id,
        'name' => 'Milk',
        'created_by' => $user->id,
        'inventory_product_id' => $consumable->id,
        'quantity_mode' => Quantity::STRUCTURED,
        'quantity_amount' => '1',
        'quantity_unit' => 'L',
        'quantity' => '1 L',
    ]);
    actingAs($user)->patch("/m/shopping/items/{$shop->id}", ['bought' => true])->assertRedirect();
    InventoryReceipts::recoverAutomatic();
    expect(InventoryStock::onHand($consumable->fresh()))->toBe('1');

    $asset = inventoryP5AssetProduct();
    $occurrence = inventoryP5Buy($asset, $user, '1');
    expect(InventoryReceipts::tryAutomatic($occurrence->fresh(), $user->id))->toBeFalse()
        ->and($occurrence->fresh()->status)->toBe('pending')
        ->and(InventoryStock::onHand($asset->fresh()) ?? '0')->toBe('0');
});

it('hides another family asset qr and paginates label assets beyond 200', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    for ($i = 0; $i < 201; $i++) {
        InventoryAssets::register($product, [
            'location_id' => $office->id,
            'name' => 'Label '.$i,
            'idempotency_key' => 'lab-'.$i,
        ], $user->id);
    }
    $asset = InventoryAsset::query()->orderBy('id')->firstOrFail();
    actingAs($user)->get('/m/inventory/labels?per_page=50&asset_page=5')->assertOk()
        ->assertInertia(fn ($page) => $page->has('assets', 1)->where('assetPage.total', 201));

    [$otherFamily, $other] = inventoryP5Family();
    actingAs($other)->get('/m/inventory/a/'.$asset->public_id)->assertNotFound();
    unset($otherFamily);
});

it('paginates warranties and maintenance beyond 200 records', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct('Bulk care');
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    $today = FamilyClock::today();
    for ($i = 0; $i < 201; $i++) {
        InventoryAssets::register($product, [
            'location_id' => $office->id,
            'name' => $i === 200 ? 'Needle warranty' : 'Care '.$i,
            'idempotency_key' => 'care-'.$i,
        ], $user->id);
    }
    InventoryAsset::query()->update(['warranty_expires_on' => $today]);
    $asset = InventoryAsset::query()->where('name', 'Needle warranty')->firstOrFail();
    InventoryAssetPlan::query()->create([
        'family_id' => $asset->family_id,
        'asset_id' => $asset->id,
        'public_id' => str_repeat('b', 32),
        'due_on' => $today,
        'type' => 'inspection',
        'title' => 'Needle plan',
    ]);
    actingAs($user)->get('/m/inventory/assets/warranties?per_page=50&page=5')->assertOk()
        ->assertInertia(fn ($page) => $page->has('assets', 1)->where('page.total', 201)->where('page.hasMore', false));
    actingAs($user)->get('/m/inventory/assets/warranties?q=Needle')->assertOk()
        ->assertInertia(fn ($page) => $page->has('assets', 1)->where('assets.0.name', 'Needle warranty'));
    actingAs($user)->get('/m/inventory/assets/maintenance?q=Needle')->assertOk()
        ->assertInertia(fn ($page) => $page->has('overview.plans', 1)->where('overview.plans.0.title', 'Needle plan'));
});

it('paginates asset documents beyond 200 records', function () {
    [, $user] = inventoryP5Family();
    $product = inventoryP5AssetProduct();
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, ['location_id' => $office->id, 'idempotency_key' => 'docs'], $user->id);
    $asset = InventoryAsset::query()->firstOrFail();
    for ($i = 0; $i < 201; $i++) {
        InventoryAssetDocument::query()->create([
            'family_id' => $asset->family_id,
            'asset_id' => $asset->id,
            'public_id' => str_pad((string) $i, 32, 'c', STR_PAD_LEFT),
            'category' => 'manual',
            'title' => $i === 200 ? 'Needle manual' : 'Manual '.$i,
            'storage_name' => 'doc'.$i.'.pdf',
            'mime' => 'application/pdf',
            'byte_size' => 12,
            'sha256' => str_repeat('a', 64),
            'uploaded_by' => $user->id,
        ]);
    }
    actingAs($user)->get('/m/inventory/assets/'.$asset->public_id.'?per_page=50&doc_page=5')->assertOk()
        ->assertInertia(fn ($page) => $page->has('asset.documents', 1)->where('documentPage.total', 201)->where('documentPage.hasMore', false));
});

it('translates p5 strings in every locale', function () {
    foreach (array_keys(Translations::LOCALES) as $locale) {
        foreach (['asset_registration_required', 'remaining_assets_to_register', 'load_more', 'notify_warranty_title', 'scan_more_on_page'] as $key) {
            expect(Translations::get('inventory.'.$key, $locale))->not->toBe('inventory.'.$key);
        }
    }
    expect(Translations::get('inventory.asset_registration_required', 'pl'))->toBe('Trzeba zarejestrować poszczególne egzemplarze.');
});
