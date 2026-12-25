<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Vehicles\FuelCard;
use Modules\Vehicles\FuelCardAdjustment;
use Modules\Vehicles\FuelCardPeriod;
use Modules\Vehicles\FuelCardPeriods;
use Modules\Vehicles\FuelFx;
use Modules\Vehicles\FuelVolume;
use Modules\Vehicles\Vehicle;
use Modules\Vehicles\VehicleFuelEntry;

use function Pest\Laravel\actingAs;

function fw007Family(): array
{
    $users = User::factory()->count(2)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id, 'timezone' => 'Europe/Bucharest']);
    foreach ($users as $i => $u) {
        $family->members()->attach($u, ['role' => $i === 0 ? 'admin' : 'member']);
    }
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('vehicles', $family->id);

    return [$family, $users];
}

function fw007CardPayload(array $over = []): array
{
    return array_merge([
        'name' => 'BP Fleet',
        'description' => 'Company diesel',
        'icon' => 'fuel',
        'color' => '#B5623C',
        'currency' => 'RON',
        'volume_unit' => 'l',
        'funding_source' => 'employer',
        'billing_start_day' => 10,
        'money_limit' => '1000.00',
        'volume_limit' => '150',
        'rollover_money' => false,
        'rollover_volume' => false,
        'visibility' => 'family',
    ], $over);
}

function fw007Vehicle(User $actor): Vehicle
{
    return Vehicle::createFor($actor, [
        'make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000,
    ]);
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('lets an admin create a card with independent limits and opens the current period snapshot', function () {
    [, $users] = fw007Family();

    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007CardPayload())->assertRedirect();

    $card = FuelCard::first();
    expect($card)->not->toBeNull()
        ->and($card->money_limit_minor)->toBe(100000)
        ->and($card->volume_limit_nl)->toBe(FuelVolume::toNanolitres('150', 'l'))
        ->and($card->billing_start_day)->toBe(10);

    $period = FuelCardPeriod::first();
    expect($period->starts_on->toDateString())->toBe('2026-12-10')
        ->and($period->ends_on->toDateString())->toBe('2027-01-09')
        ->and($period->money_limit_minor)->toBe(100000)
        ->and($period->currency)->toBe('RON')
        ->and($period->volume_unit)->toBe('l');
});

it('lets members view shared cards and create their own cards', function () {
    [, $users] = fw007Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007CardPayload())->assertRedirect();

    actingAs($users[1])->getJson('/m/vehicles/fuel-cards')
        ->assertOk()
        ->assertJsonPath('canCreate', true)
        ->assertJsonPath('cards.0.name', 'BP Fleet');

    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw007CardPayload(['name' => 'Other', 'visibility' => 'private']))->assertRedirect();
});

it('archives and restores a card without dropping period history', function () {
    [, $users] = fw007Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007CardPayload())->assertRedirect();
    $card = FuelCard::first();

    actingAs($users[0])->post("/m/vehicles/fuel-cards/{$card->id}/archive")->assertRedirect();
    expect($card->fresh()->archived_at)->not->toBeNull()
        ->and(FuelCardPeriod::count())->toBe(1);

    actingAs($users[0])->getJson('/m/vehicles/fuel-cards')->assertJsonCount(0, 'cards');
    actingAs($users[0])->getJson('/m/vehicles/fuel-cards?archived=1')->assertJsonCount(1, 'cards');

    actingAs($users[0])->post("/m/vehicles/fuel-cards/{$card->id}/restore")->assertRedirect();
    expect($card->fresh()->archived_at)->toBeNull();
});

it('applies card configuration changes from the next period and keeps the open snapshot', function () {
    [, $users] = fw007Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007CardPayload())->assertRedirect();
    $card = FuelCard::first();

    actingAs($users[0])->patch("/m/vehicles/fuel-cards/{$card->id}", fw007CardPayload([
        'money_limit' => '1200.00',
        'billing_start_day' => 15,
        'currency' => 'EUR',
    ]))->assertRedirect();

    $open = FuelCardPeriod::orderBy('starts_on')->first();
    expect($card->fresh()->money_limit_minor)->toBe(120000)
        ->and($card->fresh()->billing_start_day)->toBe(15)
        ->and($open->money_limit_minor)->toBe(100000)
        ->and($open->billing_start_day)->toBe(10)
        ->and($open->currency)->toBe('RON')
        ->and($open->ends_on->toDateString())->toBe('2027-01-09');
});

it('adjusts the current period after confirmation and writes an audit row', function () {
    [, $users] = fw007Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007CardPayload())->assertRedirect();
    $card = FuelCard::first();

    actingAs($users[0])->post("/m/vehicles/fuel-cards/{$card->id}/adjust", [
        'money_limit' => '800.00',
        'reason' => 'temporary cut',
    ])->assertSessionHasErrors('confirm');

    actingAs($users[0])->post("/m/vehicles/fuel-cards/{$card->id}/adjust", [
        'confirm' => '1',
        'money_limit' => '800.00',
        'reason' => 'temporary cut',
    ])->assertRedirect();

    $period = FuelCardPeriod::first();
    $audit = FuelCardAdjustment::first();
    expect($period->money_limit_minor)->toBe(80000)
        ->and($card->fresh()->money_limit_minor)->toBe(100000)
        ->and($audit->money_limit_minor_before)->toBe(100000)
        ->and($audit->money_limit_minor_after)->toBe(80000)
        ->and($audit->reason)->toBe('temporary cut');
});

it('rolls unused allowance into the next period with the one-base cap', function () {
    [, $users] = fw007Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007CardPayload([
        'rollover_money' => true,
        'rollover_volume' => true,
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007Vehicle($users[0]);

    VehicleFuelEntry::create([
        'vehicle_id' => $vehicle->id,
        'fuel_card_id' => $card->id,
        'filled_on' => '2026-12-12',
        'liters' => 40,
        'volume_unit' => 'l',
        'volume_quantity' => '40',
        'volume_nl' => FuelVolume::toNanolitres('40', 'l'),
        'cost' => 400,
        'currency' => 'RON',
        'cost_minor' => 40000,
        'mileage' => 1100,
        'created_by' => $users[0]->id,
    ]);

    Carbon::setTestNow(Carbon::parse('2027-01-10 12:00:00', 'UTC'));
    $next = FuelCardPeriods::ensureCurrent($card->fresh());

    expect($next->starts_on->toDateString())->toBe('2027-01-10')
        ->and($next->rollover_in_money_minor)->toBe(60000)
        ->and($next->rollover_in_volume_nl)->toBe(FuelVolume::toNanolitres('110', 'l'))
        ->and(FuelCardPeriod::count())->toBe(2);
});

it('bridges a billing-day change with no gap, overlap or duplicate period', function () {
    [, $users] = fw007Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007CardPayload())->assertRedirect();
    $card = FuelCard::first();

    actingAs($users[0])->patch("/m/vehicles/fuel-cards/{$card->id}", fw007CardPayload([
        'billing_start_day' => 15,
    ]))->assertRedirect();

    Carbon::setTestNow(Carbon::parse('2027-01-10 12:00:00', 'UTC'));
    $bridge = FuelCardPeriods::ensureCurrent($card->fresh());
    expect($bridge->starts_on->toDateString())->toBe('2027-01-10')
        ->and($bridge->ends_on->toDateString())->toBe('2027-01-14')
        ->and($bridge->billing_start_day)->toBe(15);

    Carbon::setTestNow(Carbon::parse('2027-01-15 12:00:00', 'UTC'));
    $aligned = FuelCardPeriods::ensureCurrent($card->fresh());
    expect($aligned->starts_on->toDateString())->toBe('2027-01-15')
        ->and($aligned->ends_on->toDateString())->toBe('2027-02-14')
        ->and(FuelCardPeriod::count())->toBe(3);

    FuelCardPeriods::ensureCurrent($card->fresh());
    expect(FuelCardPeriod::count())->toBe(3);
});

it('keeps historical periods after later configuration changes', function () {
    [, $users] = fw007Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007CardPayload(['billing_start_day' => 1, 'money_limit' => '500']))->assertRedirect();
    $card = FuelCard::first();

    Carbon::setTestNow(Carbon::parse('2027-01-02 12:00:00', 'UTC'));
    FuelCardPeriods::ensureCurrent($card->fresh());
    actingAs($users[0])->patch("/m/vehicles/fuel-cards/{$card->id}", fw007CardPayload([
        'billing_start_day' => 1,
        'money_limit' => '700',
        'currency' => 'RON',
        'volume_unit' => 'l',
        'funding_source' => 'employer',
    ]))->assertRedirect();

    $december = FuelCardPeriod::whereDate('starts_on', '2026-12-01')->first();
    $january = FuelCardPeriod::whereDate('starts_on', '2027-01-01')->first();
    expect($december->money_limit_minor)->toBe(50000)
        ->and($january->money_limit_minor)->toBe(50000)
        ->and($card->fresh()->money_limit_minor)->toBe(70000);
});

it('reuses one period when ensureCurrent runs twice', function () {
    [, $users] = fw007Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007CardPayload())->assertRedirect();
    $card = FuelCard::first();

    $a = FuelCardPeriods::ensureCurrent($card);
    $b = FuelCardPeriods::ensureCurrent($card);
    expect($a->id)->toBe($b->id)->and(FuelCardPeriod::count())->toBe(1);
});

it('keeps a single period row when a duplicate start date is inserted', function () {
    [, $users] = fw007Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007CardPayload())->assertRedirect();
    $card = FuelCard::first();
    $period = FuelCardPeriod::first();

    expect(fn () => DB::transaction(fn () => FuelCardPeriod::withoutGlobalScopes()->create([
        ...$period->only([
            'family_id', 'fuel_card_id', 'starts_on', 'ends_on', 'billing_start_day',
            'money_limit_minor', 'volume_limit_nl', 'rollover_money', 'rollover_volume',
            'currency', 'volume_unit', 'funding_source',
        ]),
    ])))->toThrow(QueryException::class);

    $again = FuelCardPeriods::ensureCurrent($card);
    expect($again->id)->toBe($period->id)->and(FuelCardPeriod::count())->toBe(1);
});

it('isolates fuel cards by family', function () {
    [, $usersA] = fw007Family();
    actingAs($usersA[0])->post('/m/vehicles/fuel-cards', fw007CardPayload())->assertRedirect();
    $cardA = FuelCard::first();

    [, $usersB] = fw007Family();
    actingAs($usersB[0])->getJson("/m/vehicles/fuel-cards/{$cardA->id}")->assertNotFound();
    actingAs($usersB[0])->patch("/m/vehicles/fuel-cards/{$cardA->id}", fw007CardPayload())->assertNotFound();
    actingAs($usersB[0])->post("/m/vehicles/fuel-cards/{$cardA->id}/archive")->assertNotFound();
});

it('refuses silent 1:1 FX and accepts a verified historical rate', function () {
    Http::fake([
        'https://api.frankfurter.dev/v1/2026-12-12*' => Http::response(['rates' => ['EUR' => 0.2]], 200),
        'https://api.frankfurter.dev/v1/*' => Http::response(['rates' => []], 200),
        'https://open.er-api.com/*' => Http::response(['rates' => []], 200),
    ]);

    $ok = FuelFx::resolve(10000, 'RON', 'EUR', '2026-12-12');
    expect($ok['status'])->toBe('verified')->and($ok['money_minor'])->toBe(2000);

    $missing = FuelFx::resolve(10000, 'RON', 'EUR', '2026-12-01');
    expect($missing['status'])->toBe('unresolved')->and($missing['money_minor'])->toBeNull();
});

it('stores original fill quantity and unit beside integer volume', function () {
    [, $users] = fw007Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007CardPayload(['volume_unit' => 'us_gal']))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007Vehicle($users[0]);

    $fill = VehicleFuelEntry::create([
        'vehicle_id' => $vehicle->id,
        'fuel_card_id' => $card->id,
        'filled_on' => '2026-12-12',
        'liters' => 37.85411784,
        'volume_unit' => 'us_gal',
        'volume_quantity' => '10',
        'volume_nl' => FuelVolume::toNanolitres('10', 'us_gal'),
        'cost' => 50,
        'currency' => 'RON',
        'cost_minor' => 5000,
        'mileage' => 1200,
        'created_by' => $users[0]->id,
    ]);

    expect($fill->fresh()->volume_quantity)->toBe('10')
        ->and($fill->fresh()->volume_unit)->toBe('us_gal')
        ->and($fill->fresh()->volume_nl)->toBe(37_854_117_840);
});
