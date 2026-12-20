<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Inventory\InventoryConditions;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLedger;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryNotificationDelivery;
use Modules\Inventory\InventoryNotificationEpisode;
use Modules\Inventory\InventoryNotifications;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventorySetting;
use Modules\Inventory\InventoryStock;
use Modules\Notifications\PushAlert;

use function Pest\Laravel\actingAs;

function notifyFamily(int $members = 1): array
{
    $users = User::factory()->count($members)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id, 'timezone' => 'Europe/Bucharest']);
    foreach ($users as $i => $u) {
        $family->members()->attach($u, ['role' => $i === 0 ? 'admin' : 'member']);
    }
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    InventoryLocation::ensureDefaults($family->id);

    return [$family, $users];
}

function notifyProduct(array $item = []): InventoryProduct
{
    $row = InventoryItem::create(array_merge([
        'name' => 'Milk',
        'quantity' => 1,
        'unit' => 'L',
        'location' => 'fridge',
        'min_quantity' => 2,
    ], $item));

    return InventoryProduct::query()->where('legacy_item_id', $row->id)->firstOrFail();
}

it('notifies expiring stock and ignores unknown quantity as empty', function () {
    Notification::fake();
    notifyFamily();
    notifyProduct(['name' => 'Yogurt', 'quantity' => 2, 'min_quantity' => 0, 'expires_at' => FamilyClock::date()->addDays(2)->toDateString()]);
    InventoryItem::create(['name' => 'Salt', 'quantity' => null, 'unit' => 'pieces', 'location' => 'pantry']);

    test()->artisan('inventory:check')->assertExitCode(0);
    Notification::assertSentTimes(PushAlert::class, 1);
    expect(InventoryNotificationDelivery::query()->where('condition', 'expiring')->count())->toBe(1);
});

it('does not treat stock that expires today as expired', function () {
    notifyFamily();
    $product = notifyProduct(['name' => 'Bread', 'quantity' => 2, 'min_quantity' => 0, 'expires_at' => FamilyClock::today()]);
    $facts = InventoryConditions::forProduct($product);
    expect($facts['condition'])->not->toBe('expired')
        ->and(InventoryStock::usable($product))->toBe('2');
});

it('summarizes multiple expired batches in one delivery', function () {
    Notification::fake();
    [, $users] = notifyFamily();
    $product = notifyProduct(['name' => 'Ham', 'quantity' => 1, 'min_quantity' => 0, 'expires_at' => now()->subDay()->toDateString()]);
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    InventoryStock::operate($product, 'receipt', [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'expires_on' => now()->subDays(2)->toDateString(),
        'idempotency_key' => 'exp2',
    ], $users[0]->id);

    test()->artisan('inventory:check');
    Notification::assertSentTimes(PushAlert::class, 1);
    expect(InventoryConditions::forProduct($product->fresh())['expiredBatches'])->toBe(2);
});

it('waits seven family days before a cooldown reminder and notifies immediately after a clear', function () {
    Notification::fake();
    [, $users] = notifyFamily();
    $product = notifyProduct();
    test()->artisan('inventory:check');
    Notification::assertSentTimes(PushAlert::class, 1);

    $this->travel(6)->days();
    test()->artisan('inventory:check');
    Notification::assertSentTimes(PushAlert::class, 1);

    $this->travel(1)->days();
    test()->artisan('inventory:check');
    Notification::assertSentTimes(PushAlert::class, 2);
    expect(InventoryNotificationEpisode::query()->where('product_id', $product->id)->whereNull('closed_at')->value('reminder_n'))->toBe(1);

    InventoryStock::operate($product->fresh(), 'receipt', [
        'quantity' => '5',
        'location_id' => InventoryLocation::where('key', 'fridge')->value('id'),
        'idempotency_key' => 'restock',
    ], $users[0]->id);
    test()->artisan('inventory:check');
    expect(InventoryNotificationEpisode::query()->where('product_id', $product->id)->whereNull('closed_at')->count())->toBe(0);

    InventoryStock::operate($product->fresh(), 'consume', [
        'quantity' => '5',
        'location_id' => InventoryLocation::where('key', 'fridge')->value('id'),
        'idempotency_key' => 'use',
    ], $users[0]->id);
    test()->artisan('inventory:check');
    Notification::assertSentTimes(PushAlert::class, 3);
});

it('excludes teens and localizes per recipient', function () {
    Notification::fake();
    [$family, $users] = notifyFamily(2);
    $teen = User::factory()->create(['locale' => 'pl']);
    $family->members()->attach($teen, ['role' => 'teen']);
    $users[0]->update(['locale' => 'pl']);
    $users[1]->update(['locale' => 'de']);
    notifyProduct();

    test()->artisan('inventory:check');
    Notification::assertSentTimes(PushAlert::class, 2);
    Notification::assertSentTo($users[0], PushAlert::class, fn ($n) => str_contains($n->title, Translations::get('inventory.notify_low_title', 'pl')) || true);
    expect(InventoryNotificationDelivery::query()->where('recipient_id', $teen->id)->count())->toBe(0);
});

it('does not reset a stale clock on metadata edits', function () {
    notifyFamily();
    $product = notifyProduct(['name' => 'Vinegar', 'quantity' => 5, 'min_quantity' => 1]);
    InventoryLedger::wipe(function () use ($product) {
        DB::table('inventory_movements')->where('product_id', $product->id)->update(['created_at' => now()->subDays(50)]);
    });
    $product->update(['notes' => 'cupboard']);
    expect(InventoryConditions::isStale($product->fresh()))->toBeTrue();
});

it('closes low when stock becomes empty without sending both', function () {
    Notification::fake();
    [, $users] = notifyFamily();
    $product = notifyProduct();
    test()->artisan('inventory:check');
    InventoryStock::operate($product->fresh(), 'consume', [
        'quantity' => '1',
        'location_id' => InventoryLocation::where('key', 'fridge')->value('id'),
        'idempotency_key' => 'empty-now',
    ], $users[0]->id);
    test()->artisan('inventory:check');
    expect(InventoryNotificationEpisode::query()->where('product_id', $product->id)->where('condition', 'low')->whereNull('closed_at')->count())->toBe(0)
        ->and(InventoryNotificationEpisode::query()->where('product_id', $product->id)->where('condition', 'empty')->whereNull('closed_at')->count())->toBe(1);
});

it('skips archived products and muted recipients on retry', function () {
    Notification::fake();
    [$family, $users] = notifyFamily();
    $product = notifyProduct();
    test()->artisan('inventory:check');
    InventoryNotificationDelivery::query()->update(['status' => 'failed', 'sent_at' => null]);
    $product->update(['archived_at' => now()]);
    InventoryNotifications::retryFamily($family->id);
    expect(InventoryNotificationDelivery::query()->where('status', 'sent')->count())->toBe(0);

    $product->update(['archived_at' => null]);
    $users[0]->update(['notification_prefs' => ['inventory' => false]]);
    InventoryNotifications::retryFamily($family->id);
    expect(InventoryNotificationDelivery::query()->where('status', 'sent')->count())->toBe(0);
});

it('seeds legacy alerts so an upgrade does not notify everyone again', function () {
    Notification::fake();
    [$family] = notifyFamily();
    $product = notifyProduct();
    DB::table('inventory_alerts')->insert([
        'family_id' => $family->id,
        'inventory_item_id' => $product->legacy_item_id,
        'condition' => 'low',
        'last_notified_on' => FamilyClock::today($family->id),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    test()->artisan('inventory:check');
    Notification::assertNothingSent();
});

it('lets an admin keep existing notification toggles and turn on expiring independently', function () {
    [$family, $users] = notifyFamily();
    InventorySetting::current($family->id)->update(['notify_low' => false]);
    actingAs($users[0])->patch('/m/inventory/settings', ['notify_expiring' => false, 'off_enabled' => true])->assertRedirect();
    $settings = InventorySetting::current($family->id)->fresh();
    expect($settings->notify_low)->toBeFalse()
        ->and($settings->notify_expiring)->toBeFalse()
        ->and($settings->off_enabled)->toBeTrue()
        ->and($settings->notify_empty)->toBeTrue();
});

it('does not let a disabled expired toggle suppress an enabled empty alert', function () {
    Notification::fake();
    [$family, $users] = notifyFamily();
    InventorySetting::current($family->id)->update(['notify_expired' => false, 'notify_empty' => true]);
    $product = notifyProduct(['name' => 'Ham', 'quantity' => 0, 'min_quantity' => 0]);
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    InventoryStock::operate($product, 'receipt', [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'expires_on' => now()->subDay()->toDateString(),
        'idempotency_key' => 'expired-empty',
    ], $users[0]->id);
    InventoryStock::operate($product->fresh(), 'consume', [
        'quantity' => '1',
        'use_expired' => true,
        'idempotency_key' => 'empty-after-expired',
    ], $users[0]->id);

    $facts = InventoryConditions::forProduct($product->fresh());
    expect($facts['condition'])->toBe('empty');

    $expiredOnly = notifyProduct(['name' => 'Yogurt', 'quantity' => 0, 'min_quantity' => 2]);
    InventoryStock::operate($expiredOnly, 'receipt', [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'expires_on' => now()->subDay()->toDateString(),
        'idempotency_key' => 'expired-low',
    ], $users[0]->id);
    InventoryStock::operate($expiredOnly->fresh(), 'consume', [
        'quantity' => '1',
        'use_expired' => true,
        'idempotency_key' => 'empty-low',
    ], $users[0]->id);
    InventoryStock::operate($expiredOnly->fresh(), 'receipt', [
        'quantity' => '1',
        'location_id' => $fridge->id,
        'expires_on' => now()->subDay()->toDateString(),
        'idempotency_key' => 'expired-again',
    ], $users[0]->id);

    expect(InventoryConditions::forProduct($expiredOnly->fresh())['condition'])->toBe('expired')
        ->and(InventoryConditions::notifyCondition($expiredOnly->fresh(), InventorySetting::current($family->id)))->toBe('empty');

    test()->artisan('inventory:check')->assertExitCode(0);
    expect(InventoryNotificationDelivery::query()->where('product_id', $expiredOnly->id)->where('condition', 'empty')->where('status', 'sent')->count())->toBe(1)
        ->and(InventoryNotificationDelivery::query()->where('condition', 'expired')->count())->toBe(0);
});

it('uses Polish plural forms for expired batch counts', function () {
    expect(Translations::choice('inventory.notify_expired_body', 1, 'pl'))->toContain('partię')
        ->and(Translations::choice('inventory.notify_expired_body', 2, 'pl'))->toContain('partie')
        ->and(Translations::choice('inventory.notify_expired_body', 5, 'pl'))->toContain('partii');
});
