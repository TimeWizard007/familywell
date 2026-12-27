<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Carbon;
use Modules\Spending\Spend;
use Modules\Vehicles\FuelCard;
use Modules\Vehicles\FuelCardPeriod;
use Modules\Vehicles\FuelCardUsage;
use Modules\Vehicles\FuelCardUsageEntry;
use Modules\Vehicles\FuelStats;
use Modules\Vehicles\FuelVolume;
use Modules\Vehicles\Vehicle;
use Modules\Vehicles\VehicleExpenseLink;
use Modules\Vehicles\VehicleFuelEntry;

use function Pest\Laravel\actingAs;

function fw016P2Family(): array
{
    $users = User::factory()->count(4)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id, 'timezone' => 'Europe/Bucharest']);
    $family->members()->attach($users[0], ['role' => 'admin']);
    $family->members()->attach($users[1], ['role' => 'member']);
    $family->members()->attach($users[2], ['role' => 'member']);
    $family->members()->attach($users[3], ['role' => 'teen']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    $registry = app(ModuleRegistry::class);
    $registry->enable('vehicles', $family->id);
    $registry->enable('spending', $family->id);

    return [$family, $users];
}

function fw016P2Card(array $over = []): array
{
    return array_merge([
        'name' => 'Usage card',
        'icon' => 'fuel',
        'color' => '#B5623C',
        'currency' => 'RON',
        'volume_unit' => 'l',
        'funding_source' => 'personal',
        'billing_start_day' => 1,
        'visibility' => 'family',
    ], $over);
}

function fw016P2Vehicle(User $actor, array $attrs = []): Vehicle
{
    return Vehicle::createFor($actor, array_merge([
        'make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000,
    ], $attrs));
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('records monetary usage without a vehicle, volume or mileage and keeps omitted measures null', function () {
    [, $users] = fw016P2Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'name' => 'Money only',
        'money_limit' => '200.00',
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();

    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '40.50',
        'idempotency_key' => 'money-1',
    ])->assertRedirect();

    $usage = FuelCardUsageEntry::firstOrFail();
    expect($usage->cost_minor)->toBe(4050)
        ->and($usage->volume_nl)->toBeNull()
        ->and($usage->liters)->toBeNull()
        ->and($usage->vehicle_id)->toBeNull()
        ->and($usage->mileage)->toBeNull()
        ->and($usage->fuel_entry_id)->toBeNull()
        ->and(VehicleFuelEntry::count())->toBe(0);

    $period = FuelCardPeriod::firstOrFail();
    expect(FuelCardUsage::forPeriod($card, $period)['moneyUsedMinor'])->toBe(4050)
        ->and(FuelCardUsage::forPeriod($card, $period)['volumeUsedNl'])->toBe(0);
});

it('records volume usage in the card unit, stores litres, and leaves amount null', function () {
    [, $users] = fw016P2Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'name' => 'Volume only',
        'volume_unit' => 'us_gal',
        'volume_limit' => '40',
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();

    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'volume_quantity' => '10',
        'volume_unit' => 'us_gal',
    ])->assertRedirect();

    $usage = FuelCardUsageEntry::firstOrFail();
    expect($usage->volume_unit)->toBe('us_gal')
        ->and($usage->volume_quantity)->toBe('10')
        ->and($usage->volume_nl)->toBe(FuelVolume::toNanolitres('10', 'us_gal'))
        ->and($usage->liters)->not->toBeNull()
        ->and($usage->cost_minor)->toBeNull()
        ->and($usage->cost)->toBeNull()
        ->and($usage->currency)->toBeNull();
});

it('requires both amount and volume on a combined card and rejects missing required measures', function () {
    [, $users] = fw016P2Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'name' => 'Combined',
        'money_limit' => '100.00',
        'volume_limit' => '50',
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();

    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '20',
    ])->assertSessionHasErrors('volume_quantity');

    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'volume_quantity' => '12',
    ])->assertSessionHasErrors('cost');

    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '20',
        'volume_quantity' => '12',
    ])->assertRedirect();

    expect(FuelCardUsageEntry::count())->toBe(1);
});

it('keeps an optional vehicle without creating a fill or moving mileage', function () {
    [, $users] = fw016P2Family();
    $vehicle = fw016P2Vehicle($users[1]);
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'money_limit' => '80.00',
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();

    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '15',
        'vehicle_id' => $vehicle->id,
    ])->assertRedirect();

    $usage = FuelCardUsageEntry::firstOrFail();
    expect($usage->vehicle_id)->toBe($vehicle->id)
        ->and($usage->mileage)->toBeNull()
        ->and($usage->fuel_entry_id)->toBeNull()
        ->and(VehicleFuelEntry::count())->toBe(0)
        ->and($vehicle->fresh()->current_mileage)->toBe(1000);
});

it('creates one linked fill only when vehicle, volume and mileage are all present and counts the pair once', function () {
    [, $users] = fw016P2Family();
    $vehicle = fw016P2Vehicle($users[1]);
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'money_limit' => '300.00',
        'volume_limit' => '80',
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();

    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '50',
        'volume_quantity' => '20',
        'vehicle_id' => $vehicle->id,
        'mileage' => 1200,
        'is_full_tank' => true,
    ])->assertRedirect();

    $usage = FuelCardUsageEntry::firstOrFail();
    $fill = VehicleFuelEntry::firstOrFail();
    expect($usage->fuel_entry_id)->toBe($fill->id)
        ->and(VehicleFuelEntry::count())->toBe(1)
        ->and($vehicle->fresh()->current_mileage)->toBe(1200)
        ->and($fill->is_full_tank)->toBeTrue();

    $period = FuelCardPeriod::firstOrFail();
    $totals = FuelCardUsage::forPeriod($card->fresh(), $period);
    expect($totals['moneyUsedMinor'])->toBe(5000)
        ->and($totals['volumeUsedNl'])->toBe(FuelVolume::toNanolitres('20', 'l'));
});

it('does not change vehicle consumption when standalone usage has no fill', function () {
    [, $users] = fw016P2Family();
    $vehicle = fw016P2Vehicle($users[1]);
    actingAs($users[1])->post("/m/vehicles/{$vehicle->id}/fuel", [
        'filled_on' => '2026-12-10',
        'liters' => 40,
        'mileage' => 1100,
        'is_full_tank' => true,
        'cost' => 80,
    ])->assertRedirect();
    actingAs($users[1])->post("/m/vehicles/{$vehicle->id}/fuel", [
        'filled_on' => '2026-12-18',
        'liters' => 30,
        'mileage' => 1400,
        'is_full_tank' => true,
        'cost' => 60,
    ])->assertRedirect();
    $before = FuelStats::forEntries($vehicle->fuelEntries()->get());

    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'money_limit' => '90.00',
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();
    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '25',
        'vehicle_id' => $vehicle->id,
        'volume_quantity' => '8',
    ])->assertRedirect();

    $after = FuelStats::forEntries($vehicle->fresh()->fuelEntries()->get());
    expect($after)->toEqual($before)
        ->and($vehicle->fresh()->current_mileage)->toBe(1400)
        ->and(VehicleFuelEntry::count())->toBe(2);
});

it('counts a tagged vehicle fill without a usage row and preserves historical fill measures', function () {
    [, $users] = fw016P2Family();
    $vehicle = fw016P2Vehicle($users[1]);
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'funding_source' => 'employer',
        'money_limit' => '400.00',
        'volume_limit' => '90',
        'currency' => 'EUR',
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();

    actingAs($users[1])->post("/m/vehicles/{$vehicle->id}/fuel", [
        'filled_on' => '2026-12-20',
        'liters' => 25,
        'volume_quantity' => 25,
        'volume_unit' => 'l',
        'cost' => 70,
        'currency' => 'EUR',
        'mileage' => 1300,
        'fuel_card_id' => $card->id,
        'is_full_tank' => true,
    ])->assertRedirect();

    $fill = VehicleFuelEntry::firstOrFail();
    expect($fill->liters)->toEqual(25)
        ->and($fill->mileage)->toBe(1300)
        ->and(FuelCardUsageEntry::count())->toBe(0);

    $totals = FuelCardUsage::forPeriod($card->fresh(), FuelCardPeriod::firstOrFail());
    expect($totals['moneyUsedMinor'])->toBe(7000)
        ->and($totals['volumeUsedNl'])->toBe(FuelVolume::toNanolitres('25', 'l'));
});

it('creates one household expense for personal usage without a vehicle and excludes employer usage', function () {
    [, $users] = fw016P2Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'name' => 'Personal money',
        'money_limit' => '150.00',
        'funding_source' => 'personal',
        'currency' => 'EUR',
    ]))->assertRedirect();
    $personal = FuelCard::where('name', 'Personal money')->firstOrFail();

    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$personal->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '33.00',
    ])->assertRedirect();

    expect(Spend::count())->toBe(1)
        ->and(VehicleExpenseLink::count())->toBe(0)
        ->and(FuelCardUsageEntry::first()->spend_id)->not->toBeNull();

    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'name' => 'Employer money',
        'money_limit' => '150.00',
        'funding_source' => 'employer',
        'currency' => 'EUR',
    ]))->assertRedirect();
    $employer = FuelCard::where('name', 'Employer money')->firstOrFail();
    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$employer->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '22.00',
    ])->assertRedirect();

    expect(Spend::count())->toBe(1);
});

it('replays the same usage key and rejects a changed payload', function () {
    [, $users] = fw016P2Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'money_limit' => '100.00',
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();
    $payload = [
        'used_on' => '2026-12-20',
        'cost' => '10',
        'idempotency_key' => 'same-usage',
    ];

    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", $payload)->assertRedirect();
    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", $payload)->assertRedirect();
    expect(FuelCardUsageEntry::count())->toBe(1)
        ->and(Spend::count())->toBe(1);

    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '11',
        'idempotency_key' => 'same-usage',
    ])->assertSessionHasErrors('idempotency_key');
    expect(FuelCardUsageEntry::count())->toBe(1);
});

it('updates and deletes usage together with allowance, linked fill and household spend', function () {
    [, $users] = fw016P2Family();
    $vehicle = fw016P2Vehicle($users[1]);
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'money_limit' => '200.00',
        'volume_limit' => '80',
        'currency' => 'EUR',
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();

    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '40',
        'volume_quantity' => '16',
        'vehicle_id' => $vehicle->id,
        'mileage' => 1250,
    ])->assertRedirect();
    $usage = FuelCardUsageEntry::firstOrFail();

    actingAs($users[1])->patch("/m/vehicles/fuel-cards/{$card->id}/usages/{$usage->id}", [
        'used_on' => '2026-12-20',
        'cost' => '55',
        'volume_quantity' => '18',
        'vehicle_id' => $vehicle->id,
        'mileage' => 1280,
    ])->assertRedirect();

    $usage->refresh();
    expect($usage->cost_minor)->toBe(5500)
        ->and(VehicleFuelEntry::first()->mileage)->toBe(1280)
        ->and(FuelCardUsage::forPeriod($card->fresh(), FuelCardPeriod::firstOrFail())['moneyUsedMinor'])->toBe(5500)
        ->and((int) Spend::first()->amount)->toBe(5500);

    actingAs($users[1])->delete("/m/vehicles/fuel-cards/{$card->id}/usages/{$usage->id}")->assertRedirect();
    expect(FuelCardUsageEntry::count())->toBe(0)
        ->and(VehicleFuelEntry::count())->toBe(0)
        ->and(Spend::count())->toBe(0)
        ->and(FuelCardUsage::forPeriod($card->fresh(), FuelCardPeriod::firstOrFail())['moneyUsedMinor'])->toBe(0);
});

it('hides private card usage from other adults and blocks teens', function () {
    [, $users] = fw016P2Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'name' => 'Secret usage',
        'money_limit' => '50.00',
        'visibility' => 'private',
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();

    actingAs($users[2])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '10',
    ])->assertNotFound();
    actingAs($users[3])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '10',
    ])->assertNotFound();
    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/usages", [
        'used_on' => '2026-12-20',
        'cost' => '10',
    ])->assertRedirect();
    expect(FuelCardUsageEntry::count())->toBe(1);
});

it('keeps My Cars vehicles available for card usage without requiring a vehicle', function () {
    [, $users] = fw016P2Family();
    fw016P2Vehicle($users[1], ['make' => 'Toyota', 'model' => 'Corolla']);
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw016P2Card([
        'money_limit' => '70.00',
        'visibility' => 'family',
    ]))->assertRedirect();

    actingAs($users[1])->get('/m/vehicles')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('fuelCardVehicles', 1)
            ->where('fuelCardVehicles.0.name', 'Toyota Corolla'));
});
