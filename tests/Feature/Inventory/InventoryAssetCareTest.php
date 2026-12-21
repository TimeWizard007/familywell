<?php

use App\Events\InventoryChanged;
use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssetCare;
use Modules\Inventory\InventoryAssetConversion;
use Modules\Inventory\InventoryAssetDocument;
use Modules\Inventory\InventoryAssetFinance;
use Modules\Inventory\InventoryAssetMaintenance;
use Modules\Inventory\InventoryAssetPlan;
use Modules\Inventory\InventoryAssetReminder;
use Modules\Inventory\InventoryAssetReminders;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMoney;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryStock;
use Modules\Inventory\InventoryWarranty;
use Modules\Spending\Spend;
use Modules\Spending\SpendEvent;

use function Pest\Laravel\actingAs;

function careFamily(bool $spending = false): array
{
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id, 'timezone' => 'Europe/Warsaw']);
    $family->members()->attach($user, ['role' => 'admin']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    if ($spending) {
        app(ModuleRegistry::class)->enable('spending', $family->id);
    }
    InventoryLocation::ensureDefaults($family->id);
    Storage::fake('r2');

    return [$family, $user];
}

function careProduct(): InventoryProduct
{
    $item = InventoryItem::create(['name' => 'Laptop', 'quantity' => null, 'unit' => 'pieces', 'location' => 'office']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $product->update(['tracking_mode' => 'asset', 'auto_replenish' => false, 'brand' => 'Lenovo', 'model' => 'T14']);

    return $product->fresh();
}

function careAsset(?InventoryProduct $product = null): InventoryAsset
{
    $product ??= careProduct();
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product, [
        'location_id' => $office->id,
        'serial_number' => 'CARE-'.bin2hex(random_bytes(3)),
        'idempotency_key' => 'care-'.bin2hex(random_bytes(4)),
    ], auth()->id());

    return InventoryAsset::query()->latest('id')->firstOrFail();
}

function pdfUpload(string $name = 'invoice.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
}

function pngUpload(string $name = 'photo.png'): UploadedFile
{
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');

    return UploadedFile::fake()->createWithContent($name, $png);
}

it('keeps purchase information optional and distinguishes unknown from zero', function () {
    [, $user] = careFamily();
    actingAs($user);
    $asset = careAsset();
    expect($asset->purchase_amount)->toBeNull()
        ->and($asset->purchased_on)->toBeNull();

    InventoryAssetCare::savePurchase($asset, [
        'purchased_on' => '2020-01-15',
        'purchase_amount' => '0',
        'purchase_currency' => 'PLN',
        'seller' => 'Shop',
    ], $user->id);
    $asset->refresh();
    expect($asset->purchase_amount)->toBe(0)
        ->and($asset->purchase_currency)->toBe('PLN')
        ->and(optional($asset->purchased_on)->toDateString())->toBe('2020-01-15');

    InventoryAssetCare::savePurchase($asset, [
        'purchase_amount' => '12.50',
        'purchase_currency' => 'EUR',
    ], $user->id);
    expect($asset->fresh()->purchase_amount)->toBe(1250);

    InventoryAssetCare::clearPurchase($asset->fresh(), $user->id);
    expect($asset->fresh()->purchase_amount)->toBeNull()
        ->and($asset->fresh()->purchased_on)->toBeNull();
});

it('parses money without floating-point arithmetic and rejects unsupported currencies', function () {
    expect(InventoryMoney::parse('12.50'))->toBe(1250)
        ->and(InventoryMoney::parse('0'))->toBe(0)
        ->and(InventoryMoney::parse(null))->toBeNull()
        ->and(InventoryMoney::major(1250))->toBe('12.50');
    expect(fn () => InventoryMoney::parse(12.5))->toThrow(ValidationException::class);
    expect(fn () => InventoryMoney::currency('ZZZ'))->toThrow(ValidationException::class);
});

it('computes warranty status on family-local dates and never changes stock', function () {
    [, $user] = careFamily();
    actingAs($user);
    $product = careProduct();
    $asset = careAsset($product);
    $before = InventoryStock::onHand($product->fresh());
    expect(InventoryWarranty::status(null, null, $asset->family_id))->toBe('unknown');

    $today = FamilyClock::today($asset->family_id);
    InventoryAssetCare::saveWarranty($asset, [
        'warranty_provider' => 'Lenovo',
        'warranty_starts_on' => $today,
        'warranty_expires_on' => $today,
    ], $user->id);
    expect(InventoryAssetCare::payload($asset->fresh())['warrantyStatus'])->toBe('expiring');

    $tomorrow = now($asset->family_id ? 'Europe/Warsaw' : 'UTC');
    $this->travelTo(CarbonImmutable::parse($today, 'Europe/Warsaw')->addDay()->utc());
    expect(InventoryWarranty::status($today, $today, $asset->family_id))->toBe('expired');
    $this->travelBack();

    expect(InventoryStock::onHand($product->fresh()))->toBe($before);
});

it('uses the duration helper only after a start date and lets the user edit expiry', function () {
    [, $user] = careFamily();
    actingAs($user);
    $asset = careAsset();
    expect(fn () => InventoryAssetCare::saveWarranty($asset, ['warranty_months' => 24], $user->id))
        ->toThrow(ValidationException::class);
    InventoryAssetCare::saveWarranty($asset, [
        'warranty_starts_on' => '2026-01-31',
        'warranty_months' => 1,
    ], $user->id);
    expect(optional($asset->fresh()->warranty_expires_on)->toDateString())->toBe('2026-02-28');
    InventoryAssetCare::saveWarranty($asset->fresh(), [
        'warranty_starts_on' => '2026-01-31',
        'warranty_expires_on' => '2026-03-15',
    ], $user->id);
    expect(optional($asset->fresh()->warranty_expires_on)->toDateString())->toBe('2026-03-15');
});

it('uploads private documents and photos and rejects unsafe files', function () {
    [, $user] = careFamily();
    actingAs($user);
    $asset = careAsset();
    $doc = InventoryAssetCare::addDocument($asset, ['category' => 'invoice', 'title' => 'Invoice'], pdfUpload(), $user->id);
    expect($doc['mime'])->toBe('application/pdf')
        ->and(InventoryAssetDocument::query()->count())->toBe(1);
    actingAs($user)->get($doc['url'])->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Content-Disposition');

    InventoryAssetCare::addPhoto($asset, ['title' => 'Label'], pngUpload(), $user->id);

    expect(fn () => InventoryAssetCare::addDocument($asset, ['category' => 'other', 'title' => 'Bad'], UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'), $user->id))
        ->toThrow(ValidationException::class);
    expect(fn () => InventoryAssetCare::addDocument($asset, ['category' => 'other', 'title' => 'Html'], UploadedFile::fake()->createWithContent('x.html', '<html><body>hi</body></html>'), $user->id))
        ->toThrow(ValidationException::class);
    $huge = UploadedFile::fake()->create('big.pdf', 13000, 'application/pdf');
    actingAs($user)->post("/m/inventory/assets/{$asset->public_id}/documents", [
        'category' => 'invoice',
        'file' => $huge,
    ])->assertSessionHasErrors('file');
});

it('hides documents from other families and teens and keeps files after a sale', function () {
    [$family, $user] = careFamily();
    actingAs($user);
    $asset = careAsset();
    $doc = InventoryAssetCare::addDocument($asset, ['category' => 'receipt', 'title' => 'Receipt'], pdfUpload(), $user->id);

    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);
    actingAs($teen)->withSession(['active_family_id' => $family->id])->get($doc['url'])->assertNotFound();

    $other = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $other->id]);
    $familyB->members()->attach($other, ['role' => 'admin']);
    actingAs($other)->withSession(['active_family_id' => $familyB->id])->get($doc['url'])->assertNotFound();
    actingAs($other)->withSession(['active_family_id' => $familyB->id])
        ->get('/m/inventory/assets/'.$asset->public_id.'/documents/../../etc/passwd/file')
        ->assertNotFound();

    actingAs($user)->withSession(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    InventoryAssets::close($asset, ['status' => 'sold', 'reason' => 'sold to neighbour', 'idempotency_key' => 'sale-1'], $user->id);
    expect(InventoryAssetDocument::query()->where('asset_id', $asset->id)->count())->toBe(1);
    actingAs($user)->withSession(['active_family_id' => $family->id])->get($doc['url'])->assertOk();
});

it('records maintenance without changing stock or status and completes a plan once', function () {
    [, $user] = careFamily();
    actingAs($user);
    $product = careProduct();
    $asset = careAsset($product);
    $before = InventoryStock::onHand($product->fresh());
    InventoryAssetCare::addMaintenance($asset, [
        'serviced_on' => '2024-05-01',
        'type' => 'repair',
        'title' => 'Battery',
        'cost_amount' => '0',
        'cost_currency' => 'EUR',
        'next_service_on' => FamilyClock::today(),
    ], $user->id);
    $asset->refresh();
    expect($asset->status)->toBe('active')
        ->and(InventoryStock::onHand($product->fresh()))->toBe($before)
        ->and(InventoryAssetMaintenance::query()->first()->cost_amount)->toBe(0);

    $plan = InventoryAssetPlan::query()->whereNull('completed_at')->firstOrFail();
    $first = InventoryAssetCare::completePlan($plan, [
        'serviced_on' => FamilyClock::today(),
        'title' => 'Inspection',
        'type' => 'inspection',
    ], $user->id);
    $second = InventoryAssetCare::completePlan($plan->fresh(), [
        'serviced_on' => FamilyClock::today(),
        'title' => 'Inspection again',
        'type' => 'inspection',
    ], $user->id);
    expect($first['replayed'])->toBeFalse()
        ->and($second['replayed'])->toBeTrue()
        ->and(InventoryAssetMaintenance::query()->count())->toBe(2);
});

it('keeps historical maintenance after ownership ends and lists upcoming work only for owned assets', function () {
    [, $user] = careFamily();
    actingAs($user);
    $asset = careAsset();
    InventoryAssetCare::addPlan($asset, [
        'due_on' => FamilyClock::today(),
        'type' => 'inspection',
        'title' => 'Yearly check',
    ], $user->id);
    InventoryAssets::close($asset, ['status' => 'disposed', 'reason' => 'broken', 'idempotency_key' => 'disp-1'], $user->id);
    $overview = InventoryAssetCare::upcomingMaintenance(null, null);
    expect(collect($overview['plans'])->pluck('title'))->not->toContain('Yearly check');
    expect(InventoryAssetPlan::query()->where('asset_id', $asset->id)->count())->toBe(1);
});

it('links spending without changing the expense and hides private spends', function () {
    [, $user] = careFamily(true);
    actingAs($user);
    $asset = careAsset();
    $event = SpendEvent::createFor($user, ['name' => 'Home', 'currency' => 'EUR']);
    $spend = $event->spends()->create([
        ...$event->spendColumns([
            'amount' => 100,
            'currency' => 'EUR',
            'category' => 'other',
            'payer_key' => 'u'.$user->id,
            'spent_at' => '2026-01-02',
            'note' => 'Two laptops',
        ]),
        'created_by' => $user->id,
    ]);
    $amount = $spend->amount;
    InventoryAssetFinance::link($asset, ['spend_id' => $spend->id], $user);
    expect($spend->fresh()->amount)->toBe($amount)
        ->and($spend->fresh()->currency)->toBe('EUR');

    $otherAsset = careAsset();
    InventoryAssetFinance::link($otherAsset, ['spend_id' => $spend->id], $user);
    $summaries = InventoryAssetCare::summaries();
    expect($summaries['acquisition'])->toBe([]);

    InventoryAssetFinance::unlink($asset, $spend->id, $user);
    expect(Spend::query()->whereKey($spend->id)->exists())->toBeTrue();

    InventoryAssetFinance::link($asset, ['spend_id' => $spend->id, 'allocated_amount' => '60.00'], $user);
    expect(fn () => InventoryAssetFinance::link($otherAsset, ['spend_id' => $spend->id, 'allocated_amount' => '50.00'], $user))
        ->toThrow(ValidationException::class);
    InventoryAssetFinance::link($otherAsset, ['spend_id' => $spend->id, 'allocated_amount' => '40.00'], $user);
    expect($spend->fresh()->amount)->toBe($amount);

    $event->shares()->where('user_id', '!=', $user->id)->delete();
    $event->update([]);
});

it('creates a spending record only after an explicit confirmed conversion and refuses a second one', function () {
    [, $user] = careFamily(true);
    actingAs($user);
    $asset = careAsset();
    InventoryAssetCare::savePurchase($asset, [
        'purchased_on' => '2026-02-02',
        'purchase_amount' => '50.00',
        'purchase_currency' => 'EUR',
        'seller' => 'Shop',
    ], $user->id);
    expect(Spend::query()->count())->toBe(0);

    $first = InventoryAssetFinance::convert($asset->fresh(), [
        'amount' => '50.00',
        'currency' => 'EUR',
        'spent_at' => '2026-02-02',
        'category' => 'other',
        'description' => 'Laptop',
        'idempotency_key' => 'conv-1',
    ], $user);
    $second = InventoryAssetFinance::convert($asset->fresh(), [
        'amount' => '50.00',
        'currency' => 'EUR',
        'spent_at' => '2026-02-02',
        'idempotency_key' => 'conv-2',
    ], $user);
    expect($first['replayed'])->toBeFalse()
        ->and($second['replayed'])->toBeTrue()
        ->and(Spend::query()->count())->toBe(1)
        ->and(InventoryAssetConversion::query()->count())->toBe(1);
});

it('seeds warranty reminders without delivering them', function () {
    [, $user] = careFamily();
    actingAs($user);
    $asset = careAsset();
    $expires = CarbonImmutable::parse(FamilyClock::today())->addDays(40)->toDateString();
    InventoryAssetCare::saveWarranty($asset, [
        'warranty_expires_on' => $expires,
        'warranty_starts_on' => FamilyClock::today(),
    ], $user->id);
    InventoryAssetReminders::seedAsset($asset->fresh());
    expect(InventoryAssetReminder::query()->count())->toBeGreaterThan(0)
        ->and(InventoryAssetReminder::query()->whereNotNull('delivered_at')->count())->toBe(0);
});

it('exposes care pages and keeps durable products usable without assets', function () {
    [, $user] = careFamily();
    actingAs($user);
    $durable = InventoryItem::create(['name' => 'Cord', 'quantity' => 2, 'unit' => 'pieces', 'location' => 'garage']);
    $product = InventoryProduct::query()->where('legacy_item_id', $durable->id)->firstOrFail();
    $product->update(['tracking_mode' => 'durable']);
    $this->withoutVite();
    actingAs($user)->get('/m/inventory/products/'.$product->public_id)->assertOk();
    actingAs($user)->get('/m/inventory/assets/warranties')->assertOk();
    actingAs($user)->get('/m/inventory/assets/maintenance')->assertOk();
    actingAs($user)->get('/m/inventory/assets/summaries')->assertOk();
});

it('broadcasts metadata changes after commit', function () {
    [, $user] = careFamily();
    actingAs($user);
    $asset = careAsset();
    Event::fake([InventoryChanged::class]);
    InventoryAssetCare::savePurchase($asset, ['seller' => 'Shop'], $user->id);
    Event::assertDispatched(InventoryChanged::class);
});

it('hides a private spending record from another adult on a shared asset', function () {
    [$family, $owner] = careFamily(true);
    $member = User::factory()->create();
    $family->members()->attach($member, ['role' => 'member']);
    actingAs($owner);
    $asset = careAsset();
    $event = SpendEvent::createFor($owner, ['name' => 'Private list', 'currency' => 'EUR']);
    $event->setVisibility('private');
    $spend = $event->spends()->create([
        'payer_id' => $owner->id,
        'family_id' => $family->id,
        'created_by' => $owner->id,
        ...$event->buildSpend(['amount' => '20.00', 'currency' => 'EUR', 'category' => 'other', 'spent_at' => '2026-03-03', 'note' => 'Secret laptop']),
    ]);
    InventoryAssetFinance::link($asset, ['spend_id' => $spend->id], $owner);
    $ownerView = InventoryAssetCare::payload($asset->fresh(['product', 'location']), $owner->id);
    $memberView = InventoryAssetCare::payload($asset->fresh(['product', 'location']), $member->id);
    expect(collect($ownerView['spends'])->first()['visible'] ?? false)->toBeTrue()
        ->and(collect($memberView['spends'])->first()['visible'] ?? true)->toBeFalse()
        ->and(json_encode($memberView))->not->toContain('Secret laptop');
});

it('lists document metadata over mcp without file contents or paths', function () {
    [, $user] = careFamily();
    actingAs($user);
    $asset = careAsset();
    InventoryAssetCare::addDocument($asset, ['category' => 'manual', 'title' => 'Manual'], pdfUpload('manual.pdf'), $user->id);
    $payload = InventoryAssetCare::payload($asset->fresh(), $user->id);
    $meta = collect($payload['documents'])->map(fn ($row) => collect($row)->except(['url'])->all())->all();
    expect(json_encode($meta))->not->toContain('storage_name')
        ->and(json_encode($meta))->not->toContain('%PDF')
        ->and($meta[0]['title'])->toBe('Manual');
});

it('translates care strings in every locale', function () {
    foreach (array_keys(Translations::LOCALES) as $locale) {
        foreach (['purchase_info', 'purchase_date', 'purchase_price', 'seller', 'invoice_number', 'warranty', 'warranty_until', 'documents', 'service_history', 'next_service', 'linked_spends'] as $key) {
            expect(Translations::get('inventory.'.$key, $locale))->not->toBe('inventory.'.$key);
        }
    }
    expect(Translations::get('inventory.purchase_info', 'pl'))->toBe('Informacje zakupowe')
        ->and(Translations::get('inventory.service_history', 'pl'))->toBe('Historia serwisowa');
});
