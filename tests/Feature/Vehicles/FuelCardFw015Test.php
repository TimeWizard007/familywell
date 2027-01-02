<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Modules\Vehicles\FuelCard;
use Modules\Vehicles\FuelCardPeriods;
use Modules\Vehicles\FuelVolume;
use Modules\Vehicles\Vehicle;
use Modules\Vehicles\VehicleFuelEntry;
use Modules\Vehicles\VehicleMileageLog;

use function Pest\Laravel\actingAs;

function fw015FuelFamily(): array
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
    app(ModuleRegistry::class)->enable('vehicles', $family->id);

    return [$family, $users];
}

function fw015FuelCard(array $over = []): array
{
    return array_merge([
        'name' => 'Fleet',
        'icon' => 'fuel',
        'color' => '#B5623C',
        'currency' => 'RON',
        'volume_unit' => 'l',
        'funding_source' => 'employer',
        'billing_start_day' => 1,
        'money_limit' => '1000.00',
        'volume_limit' => '150',
        'visibility' => 'family',
    ], $over);
}

function fw015Vehicle(User $actor, string $make, string $model, int $mileage = 1000): Vehicle
{
    return Vehicle::createFor($actor, ['make' => $make, 'model' => $model, 'current_mileage' => $mileage]);
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function fw015Fill(array $over = []): array
{
    return array_merge([
        'filled_on' => '2026-12-12',
        'liters' => 20,
        'cost' => 80,
        'currency' => 'RON',
        'mileage' => 1100,
        'is_full_tank' => true,
        'station' => 'OMV',
    ], $over);
}

it('lists eligible family vehicles on fuel-card pages and keeps an optional default vehicle', function () {
    [, $users] = fw015FuelFamily();
    $dacia = fw015Vehicle($users[0], 'Dacia', 'Duster');
    fw015Vehicle($users[0], 'Toyota', 'Corolla');
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw015FuelCard(['name' => 'No default']))->assertRedirect();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw015FuelCard(['name' => 'Default Dacia', 'vehicle_id' => $dacia->id]))->assertRedirect();

    actingAs($users[1])->get('/m/vehicles/fuel-cards')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('vehicles', 2)
            ->where('cards.0.name', 'Default Dacia')
            ->where('cards.0.vehicleId', $dacia->id)
            ->where('cards.1.name', 'No default')
            ->where('cards.1.vehicleId', null));

    $plain = FuelCard::where('name', 'No default')->firstOrFail();
    actingAs($users[1])->get("/m/vehicles/fuel-cards/{$plain->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('vehicles', 2)->where('card.vehicleId', null));
});

it('lets a regular adult fill a shared card on a chosen vehicle without requiring the default', function () {
    [, $users] = fw015FuelFamily();
    $dacia = fw015Vehicle($users[0], 'Dacia', 'Duster');
    $toyota = fw015Vehicle($users[0], 'Toyota', 'Corolla');
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw015FuelCard([
        'name' => 'Shared default',
        'vehicle_id' => $dacia->id,
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();

    actingAs($users[2])->post("/m/vehicles/{$toyota->id}/fuel", fw015Fill([
        'fuel_card_id' => $card->id,
        'idempotency_key' => 'member-toyota',
    ]))->assertRedirect();

    $entry = VehicleFuelEntry::firstOrFail();
    expect($entry->vehicle_id)->toBe($toyota->id)
        ->and($entry->fuel_card_id)->toBe($card->id)
        ->and(VehicleFuelEntry::count())->toBe(1)
        ->and($card->fresh()->vehicle_id)->toBe($dacia->id);

    $usage = FuelCardPeriods::ensureCurrent($card->fresh())->toPayload($card->fresh());
    expect($usage['volumeUsedNl'])->toBe(FuelVolume::toNanolitres('20', 'l'))
        ->and($usage['moneyUsedMinor'])->toBe(8000);
});

it('lets a shared card without a default vehicle fill any eligible vehicle', function () {
    [, $users] = fw015FuelFamily();
    fw015Vehicle($users[0], 'Dacia', 'Duster');
    $toyota = fw015Vehicle($users[0], 'Toyota', 'Corolla');
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw015FuelCard(['name' => 'Shared open']))->assertRedirect();
    $card = FuelCard::firstOrFail();

    actingAs($users[1])->post("/m/vehicles/{$toyota->id}/fuel", fw015Fill([
        'fuel_card_id' => $card->id,
        'idempotency_key' => 'open-toyota',
    ]))->assertRedirect();

    expect(VehicleFuelEntry::first()->vehicle_id)->toBe($toyota->id)
        ->and($card->fresh()->vehicle_id)->toBeNull();
});

it('lets the private-card owner fill and hides the card from another adult', function () {
    [, $users] = fw015FuelFamily();
    $vehicle = fw015Vehicle($users[1], 'Dacia', 'Duster');
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw015FuelCard([
        'name' => 'Mine private',
        'visibility' => 'private',
        'funding_source' => 'personal',
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();

    actingAs($users[1])->post("/m/vehicles/{$vehicle->id}/fuel", fw015Fill([
        'fuel_card_id' => $card->id,
        'idempotency_key' => 'owner-private',
    ]))->assertRedirect();
    expect(VehicleFuelEntry::count())->toBe(1);

    actingAs($users[2])->post("/m/vehicles/{$vehicle->id}/fuel", fw015Fill([
        'fuel_card_id' => $card->id,
        'mileage' => 1200,
        'idempotency_key' => 'other-private',
    ]))->assertSessionHasErrors('fuel_card_id');
    actingAs($users[0])->get("/m/vehicles/fuel-cards/{$card->id}")->assertNotFound();
    expect(VehicleFuelEntry::count())->toBe(1);
});

it('rejects archived, foreign-family and invalid-quantity fills', function () {
    [$family, $users] = fw015FuelFamily();
    $live = fw015Vehicle($users[0], 'Dacia', 'Duster');
    $trashed = fw015Vehicle($users[0], 'Ford', 'Focus');
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw015FuelCard(['name' => 'Shared']))->assertRedirect();
    $card = FuelCard::firstOrFail();
    $trashed->delete();

    actingAs($users[0])->get('/m/vehicles/fuel-cards')
        ->assertInertia(fn ($page) => $page->has('vehicles', 1)->where('vehicles.0.id', $live->id));
    actingAs($users[0])->post("/m/vehicles/{$trashed->id}/fuel", fw015Fill([
        'fuel_card_id' => $card->id,
        'idempotency_key' => 'trashed',
    ]))->assertNotFound();
    actingAs($users[0])->post("/m/vehicles/{$live->id}/fuel", fw015Fill([
        'fuel_card_id' => $card->id,
        'liters' => 0,
        'idempotency_key' => 'zero',
    ]))->assertSessionHasErrors('liters');

    [$otherFamily, $strangers] = fw015FuelFamily();
    $foreign = fw015Vehicle($strangers[0], 'VW', 'Golf');
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    actingAs($users[0])->post("/m/vehicles/{$foreign->id}/fuel", fw015Fill([
        'fuel_card_id' => $card->id,
        'idempotency_key' => 'foreign',
    ]))->assertNotFound();

    expect(VehicleFuelEntry::withoutGlobalScopes()->count())->toBe(0)
        ->and($otherFamily->id)->not->toBe($family->id);
});

it('replays the same fill key, allows a second intentional fill, and rejects a changed payload', function () {
    [, $users] = fw015FuelFamily();
    $vehicle = fw015Vehicle($users[0], 'Dacia', 'Duster');
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw015FuelCard(['name' => 'Replay']))->assertRedirect();
    $card = FuelCard::firstOrFail();
    $payload = fw015Fill(['fuel_card_id' => $card->id, 'idempotency_key' => 'same-fill']);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", $payload)->assertRedirect();
    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", $payload)->assertRedirect();
    expect(VehicleFuelEntry::count())->toBe(1)
        ->and(VehicleMileageLog::where('vehicle_id', $vehicle->id)->where('mileage', 1100)->count())->toBe(1);

    $usage = FuelCardPeriods::ensureCurrent($card->fresh())->toPayload($card->fresh());
    expect($usage['volumeUsedNl'])->toBe(FuelVolume::toNanolitres('20', 'l'));

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw015Fill([
        'fuel_card_id' => $card->id,
        'idempotency_key' => 'same-fill',
        'liters' => 21,
    ]))->assertSessionHasErrors('idempotency_key');
    expect(VehicleFuelEntry::count())->toBe(1);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw015Fill([
        'fuel_card_id' => $card->id,
        'mileage' => 1200,
        'idempotency_key' => 'second-fill',
    ]))->assertRedirect();
    expect(VehicleFuelEntry::count())->toBe(2);

    $usage = FuelCardPeriods::ensureCurrent($card->fresh())->toPayload($card->fresh());
    expect($usage['volumeUsedNl'])->toBe(FuelVolume::toNanolitres('40', 'l'));
});

it('keeps MCP fills compatible and honours an optional retry key', function () {
    [$family, $users] = fw015FuelFamily();
    $vehicle = fw015Vehicle($users[0], 'Dacia', 'Duster');
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw015FuelCard(['name' => 'MCP']))->assertRedirect();
    $card = FuelCard::firstOrFail();
    $token = mcpConnect($users[1], $family->id, ['vehicles' => 'write'])['access_token'];

    [$err] = mcpTool($token, 'vehicles_log_fuel', [
        'vehicle_id' => $vehicle->id,
        'liters' => 12,
        'mileage_km' => 1100,
        'fuel_card_id' => $card->id,
        'cost' => 50,
    ]);
    expect($err)->toBeFalse()->and(VehicleFuelEntry::count())->toBe(1);

    [$retryErr] = mcpTool($token, 'vehicles_log_fuel', [
        'vehicle_id' => $vehicle->id,
        'liters' => 12,
        'mileage_km' => 1100,
        'fuel_card_id' => $card->id,
        'cost' => 50,
        'idempotency_key' => 'mcp-fill',
    ]);
    [$retryAgain] = mcpTool($token, 'vehicles_log_fuel', [
        'vehicle_id' => $vehicle->id,
        'liters' => 12,
        'mileage_km' => 1100,
        'fuel_card_id' => $card->id,
        'cost' => 50,
        'idempotency_key' => 'mcp-fill',
    ]);
    expect($retryErr)->toBeFalse()->and($retryAgain)->toBeFalse()->and(VehicleFuelEntry::count())->toBe(2);
});

it('keeps a durable fill key after cache flush and refuses a deleted fill replay', function () {
    [, $users] = fw015FuelFamily();
    $vehicle = fw015Vehicle($users[0], 'Dacia', 'Duster');
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw015FuelCard(['name' => 'Durable']))->assertRedirect();
    $card = FuelCard::firstOrFail();
    $payload = fw015Fill(['fuel_card_id' => $card->id, 'idempotency_key' => 'durable-fill']);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", $payload)->assertRedirect();
    Cache::flush();
    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", $payload)->assertRedirect();
    expect(VehicleFuelEntry::count())->toBe(1)
        ->and(VehicleFuelEntry::first()->idempotency_key)->toBe('durable-fill')
        ->and(VehicleFuelEntry::first()->payload_hash)->not->toBeNull();

    $entry = VehicleFuelEntry::firstOrFail();
    actingAs($users[0])->delete("/m/vehicles/{$vehicle->id}/fuel/{$entry->id}")->assertRedirect();
    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", $payload)->assertSessionHasErrors('idempotency_key');
    expect(VehicleFuelEntry::count())->toBe(0)
        ->and(VehicleFuelEntry::withTrashed()->count())->toBe(1);
});

it('does not consume a fill key when create rolls back, and leaves historical null-key rows alone', function () {
    [, $users] = fw015FuelFamily();
    $vehicle = fw015Vehicle($users[0], 'Dacia', 'Duster');
    VehicleFuelEntry::query()->create([
        'vehicle_id' => $vehicle->id,
        'filled_on' => '2026-12-01',
        'liters' => 10,
        'mileage' => 1000,
        'is_full_tank' => true,
        'created_by' => $users[0]->id,
    ]);
    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw015Fill([
        'liters' => 0,
        'idempotency_key' => 'rollback-fill',
    ]))->assertSessionHasErrors('liters');
    expect(VehicleFuelEntry::where('idempotency_key', 'rollback-fill')->count())->toBe(0);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw015Fill([
        'idempotency_key' => 'rollback-fill',
        'mileage' => 1200,
    ]))->assertRedirect();
    expect(VehicleFuelEntry::count())->toBe(2)
        ->and(VehicleFuelEntry::whereNull('idempotency_key')->count())->toBe(1);
});

it('fails closed when a private card is no longer visible or membership is revoked', function () {
    [$family, $users] = fw015FuelFamily();
    $vehicle = fw015Vehicle($users[1], 'Dacia', 'Duster');
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw015FuelCard([
        'name' => 'Owner only',
        'visibility' => 'private',
        'funding_source' => 'personal',
    ]))->assertRedirect();
    $card = FuelCard::firstOrFail();
    $payload = fw015Fill(['fuel_card_id' => $card->id, 'idempotency_key' => 'private-replay']);
    actingAs($users[1])->post("/m/vehicles/{$vehicle->id}/fuel", $payload)->assertRedirect();

    actingAs($users[2])->post("/m/vehicles/{$vehicle->id}/fuel", $payload)->assertNotFound();
    expect(VehicleFuelEntry::count())->toBe(1);

    $family->members()->detach($users[1]->id);
    actingAs($users[1])->post("/m/vehicles/{$vehicle->id}/fuel", $payload)->assertRedirect();
    expect(VehicleFuelEntry::withoutGlobalScopes()->count())->toBe(1);
});

it('keeps the same fill key isolated per family', function () {
    [$family, $users] = fw015FuelFamily();
    $vehicle = fw015Vehicle($users[0], 'Dacia', 'Duster');
    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw015Fill([
        'idempotency_key' => 'shared-key',
    ]))->assertRedirect();

    [$other, $strangers] = fw015FuelFamily();
    $foreign = fw015Vehicle($strangers[0], 'VW', 'Golf');
    actingAs($strangers[0])->post("/m/vehicles/{$foreign->id}/fuel", fw015Fill([
        'idempotency_key' => 'shared-key',
        'mileage' => 1300,
    ]))->assertRedirect();

    expect(VehicleFuelEntry::withoutGlobalScopes()->where('idempotency_key', 'shared-key')->count())->toBe(2)
        ->and($other->id)->not->toBe($family->id);
});

it('translates the new fuel-card refuel strings in every locale', function () {
    $keys = [
        'vehicles.fuel_card_refuel_vehicle',
        'vehicles.fuel_card_choose_vehicle_hint',
        'vehicles.fuel_card_continue_refuel',
        'vehicles.fuel_card_no_vehicles',
        'vehicles.fuel_idempotency_conflict',
        'vehicles.fuel_idempotency_busy',
    ];
    foreach (array_keys(Translations::LOCALES) as $locale) {
        foreach ($keys as $key) {
            expect(Translations::get($key, $locale))->not->toBe($key);
        }
    }
});
