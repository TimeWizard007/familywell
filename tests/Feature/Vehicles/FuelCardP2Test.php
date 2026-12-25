<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Modules\Spending\EventBalances;
use Modules\Spending\MonthToDate;
use Modules\Spending\Spend;
use Modules\Spending\SpendEvent;
use Modules\Vehicles\FuelCard;
use Modules\Vehicles\FuelCardPeriod;
use Modules\Vehicles\FuelCardUsage;
use Modules\Vehicles\FuelConversion;
use Modules\Vehicles\FuelVolume;
use Modules\Vehicles\Vehicle;
use Modules\Vehicles\VehicleAnalytics;
use Modules\Vehicles\VehicleExpenseLink;
use Modules\Vehicles\VehicleExpenses;
use Modules\Vehicles\VehicleFuelEntry;
use Modules\Vehicles\VehiclesTrash;

use function Pest\Laravel\actingAs;

function fw007P2Family(): array
{
    $users = User::factory()->count(2)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id, 'timezone' => 'Europe/Bucharest']);
    foreach ($users as $i => $u) {
        $family->members()->attach($u, ['role' => $i === 0 ? 'admin' : 'member']);
    }
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    $registry = app(ModuleRegistry::class);
    $registry->enable('vehicles', $family->id);
    $registry->enable('spending', $family->id);

    return [$family, $users];
}

function fw007P2Card(array $over = []): array
{
    return array_merge([
        'name' => 'Fleet',
        'description' => null,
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

function fw007P2Vehicle(User $actor, array $attrs = []): Vehicle
{
    return Vehicle::createFor($actor, array_merge([
        'make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000,
    ], $attrs));
}

function fw007P2Fill(array $over = []): array
{
    return array_merge([
        'filled_on' => '2026-12-12',
        'liters' => 40,
        'cost' => 200,
        'mileage' => 1100,
        'is_full_tank' => true,
        'station' => 'OMV',
    ], $over);
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('keeps the no-card cash opt-in workflow and does not write allowance usage', function () {
    [, $users] = fw007P2Family();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'create_expense' => true,
    ]))->assertRedirect();

    expect(VehicleFuelEntry::first()->fuel_card_id)->toBeNull()
        ->and(Spend::count())->toBe(1)
        ->and(VehicleExpenseLink::count())->toBe(1);
});

it('records a personal payment-card fill as household spend when opted in', function () {
    [, $users] = fw007P2Family();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'funding_source' => 'personal_card',
        'create_expense' => true,
    ]))->assertRedirect();

    expect(Spend::count())->toBe(1)
        ->and(MonthToDate::total(MonthToDate::visibleEventCurrencies($users[0]->id), 'EUR'))->toBeGreaterThan(0);
});

it('defaults a personal fuel card fill into household spending and card usage', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'funding_source' => 'personal',
        'currency' => 'EUR',
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id,
        'cost' => 80,
    ]))->assertRedirect();

    $fill = VehicleFuelEntry::first();
    $period = FuelCardPeriod::first();
    $usage = FuelCardUsage::forPeriod($card, $period);

    expect($fill->funding_source)->toBe(VehicleFuelEntry::FUNDING_PERSONAL_FUEL_CARD)
        ->and($fill->volume_nl)->toBe(FuelVolume::toNanolitres('40', 'l'))
        ->and($fill->settled_money_minor)->toBe(8000)
        ->and($fill->fx_status)->toBe('same')
        ->and(Spend::count())->toBe(1)
        ->and($usage['moneyUsedMinor'])->toBe(8000)
        ->and($usage['volumeUsedNl'])->toBe(FuelVolume::toNanolitres('40', 'l'));
});

it('lets a personal fuel card opt out of household spending while still using the allowance', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'funding_source' => 'personal',
        'currency' => 'EUR',
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id,
        'cost' => 80,
        'create_expense' => false,
    ]))->assertRedirect();

    $analytics = VehicleAnalytics::forVehicle($vehicle, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
    expect(Spend::count())->toBe(0)
        ->and(FuelCardUsage::forPeriod($card, FuelCardPeriod::first())['moneyUsedMinor'])->toBe(8000)
        ->and($analytics['householdTotal'])->toBe(8000)
        ->and($analytics['employerFuelTotal'])->toBe(0)
        ->and($analytics['total'])->toBe(8000);
});

it('keeps employer fuel out of household spending and still counts vehicle operating cost', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'currency' => 'EUR',
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id,
        'cost' => 80,
    ]))->assertRedirect();

    $analytics = VehicleAnalytics::forVehicle($vehicle, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
    expect(Spend::count())->toBe(0)
        ->and(MonthToDate::total(MonthToDate::visibleEventCurrencies($users[0]->id), 'EUR'))->toBe(0)
        ->and($analytics['total'])->toBe(8000)
        ->and($analytics['householdTotal'])->toBe(0)
        ->and($analytics['employerFuelTotal'])->toBe(8000)
        ->and(FuelCardUsage::forPeriod($card, FuelCardPeriod::first())['moneyUsedMinor'])->toBe(8000);
});

it('tracks money-only, volume-only, combined and unlimited cards', function () {
    foreach ([
        ['money_limit' => '200', 'volume_limit' => null],
        ['money_limit' => null, 'volume_limit' => '80'],
        ['money_limit' => '200', 'volume_limit' => '80'],
        ['money_limit' => null, 'volume_limit' => null],
    ] as $limits) {
        [, $users] = fw007P2Family();
        actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card($limits + ['currency' => 'EUR']))->assertRedirect();
        $card = FuelCard::first();
        $vehicle = fw007P2Vehicle($users[0]);

        actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
            'fuel_card_id' => $card->id,
            'cost' => 50,
            'liters' => 20,
        ]))->assertRedirect();

        $usage = FuelCardUsage::forPeriod($card, FuelCardPeriod::first());
        expect($usage['moneyUsedMinor'])->toBe(5000)
            ->and($usage['volumeUsedNl'])->toBe(FuelVolume::toNanolitres('20', 'l'));
    }
});

it('stores litres, US gallons and imperial gallons as nanolitres', function () {
    foreach ([['l', '40'], ['us_gal', '10'], ['imp_gal', '10']] as [$unit, $qty]) {
        [, $users] = fw007P2Family();
        actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
            'currency' => 'EUR',
            'volume_unit' => $unit,
            'money_limit' => null,
        ]))->assertRedirect();
        $card = FuelCard::first();
        $vehicle = fw007P2Vehicle($users[0]);

        actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
            'fuel_card_id' => $card->id,
            'volume_quantity' => $qty,
            'volume_unit' => $unit,
            'liters' => 10,
            'cost' => 40,
        ]))->assertRedirect();

        $fill = VehicleFuelEntry::first();
        expect($fill->volume_nl)->toBe(FuelVolume::toNanolitres($qty, $unit))
            ->and($fill->volume_unit)->toBe($unit)
            ->and($fill->volume_quantity)->toBe($qty);
    }
});

it('accepts a verified foreign-currency conversion and a manual settled amount', function () {
    Http::fake([
        'https://api.frankfurter.dev/v1/2026-12-12*' => Http::response(['rates' => ['RON' => 5]], 200),
        'https://api.frankfurter.dev/*' => Http::response(['rates' => []], 200),
        'https://open.er-api.com/*' => Http::response(['rates' => []], 200),
    ]);
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card(['currency' => 'RON']))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id,
        'cost' => 20,
        'currency' => 'EUR',
    ]))->assertRedirect();

    $verified = VehicleFuelEntry::first();
    expect($verified->fx_status)->toBe('verified')
        ->and($verified->fx_rate)->not->toBeNull()
        ->and($verified->settled_money_minor)->toBe(10000);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id,
        'filled_on' => '2026-12-13',
        'mileage' => 1200,
        'cost' => 20,
        'currency' => 'EUR',
        'settled_amount' => 99.5,
    ]))->assertRedirect();

    $manual = VehicleFuelEntry::latest('id')->first();
    expect($manual->fx_status)->toBe('manual')
        ->and($manual->settled_money_minor)->toBe(9950);
});

it('rejects a monetary-limited fill when FX is unresolved', function () {
    Http::fake([
        'https://api.frankfurter.dev/*' => Http::response(['rates' => []], 200),
        'https://open.er-api.com/*' => Http::response(['rates' => []], 200),
    ]);
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card(['currency' => 'RON']))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->from("/m/vehicles/{$vehicle->id}/fuel")->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id,
        'cost' => 20,
        'currency' => 'EUR',
    ]))->assertSessionHasErrors('settled_amount');

    expect(VehicleFuelEntry::count())->toBe(0);
});

it('allows a volume-only card to save an unresolved foreign-currency fill', function () {
    Http::fake([
        'https://api.frankfurter.dev/*' => Http::response(['rates' => []], 200),
        'https://open.er-api.com/*' => Http::response(['rates' => []], 200),
    ]);
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'currency' => 'RON',
        'money_limit' => null,
        'volume_limit' => '80',
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id,
        'cost' => 20,
        'currency' => 'EUR',
    ]))->assertRedirect();

    expect(VehicleFuelEntry::first()->fx_status)->toBe('unresolved')
        ->and(FuelCardUsage::forPeriod($card, FuelCardPeriod::first())['unresolvedMoney'])->toBe(1);
});

it('assigns a backdated fill to the period that contains filled_on and allows over-allowance', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'currency' => 'EUR',
        'money_limit' => '50',
        'volume_limit' => '10',
        'billing_start_day' => 1,
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id,
        'filled_on' => '2026-12-12',
        'cost' => 80,
        'liters' => 40,
    ]))->assertRedirect();

    $period = FuelCardPeriod::whereDate('starts_on', '2026-12-01')->first();
    expect(VehicleFuelEntry::first()->period_starts_on->toDateString())->toBe('2026-12-01')
        ->and(FuelCardUsage::forPeriod($card, $period)['moneyUsedMinor'])->toBe(8000);
});

it('requires confirmation before opening a period earlier than the first known card period', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card(['currency' => 'EUR', 'billing_start_day' => 1]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->from("/m/vehicles/{$vehicle->id}/fuel")->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id,
        'filled_on' => '2026-10-05',
        'cost' => 40,
    ]))->assertSessionHasErrors('filled_on');

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id,
        'filled_on' => '2026-10-05',
        'cost' => 40,
        'confirm_historical' => true,
    ]))->assertRedirect();

    expect(FuelCardPeriod::count())->toBeGreaterThan(1)
        ->and(VehicleFuelEntry::first()->period_starts_on->toDateString())->toBe('2026-10-01');
});

it('replays usage after edit, delete, restore, period move and card reassignment', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'name' => 'A', 'currency' => 'EUR', 'billing_start_day' => 1, 'rollover_money' => true,
    ]))->assertRedirect();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'name' => 'B', 'currency' => 'EUR', 'billing_start_day' => 1,
    ]))->assertRedirect();
    $cardA = FuelCard::where('name', 'A')->first();
    $cardB = FuelCard::where('name', 'B')->first();
    $vehicle = fw007P2Vehicle($users[0]);
    $other = fw007P2Vehicle($users[0], ['model' => 'Logan']);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $cardA->id, 'cost' => 100, 'liters' => 20,
    ]))->assertRedirect();
    actingAs($users[0])->post("/m/vehicles/{$other->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $cardA->id, 'cost' => 50, 'liters' => 10, 'mileage' => 1200,
    ]))->assertRedirect();

    $fill = VehicleFuelEntry::where('vehicle_id', $vehicle->id)->first();
    $dec = FuelCardPeriod::where('fuel_card_id', $cardA->id)->whereDate('starts_on', '2026-12-01')->first();
    expect(FuelCardUsage::forPeriod($cardA, $dec)['moneyUsedMinor'])->toBe(15000);

    actingAs($users[0])->patch("/m/vehicles/{$vehicle->id}/fuel/{$fill->id}", fw007P2Fill([
        'fuel_card_id' => $cardA->id, 'cost' => 70, 'liters' => 20,
    ]))->assertRedirect();
    expect(FuelCardUsage::forPeriod($cardA->fresh(), $dec->fresh())['moneyUsedMinor'])->toBe(12000);

    actingAs($users[0])->patch("/m/vehicles/{$vehicle->id}/fuel/{$fill->id}", fw007P2Fill([
        'fuel_card_id' => $cardA->id, 'filled_on' => '2026-11-15', 'cost' => 70, 'liters' => 20,
        'confirm_historical' => true,
    ]))->assertRedirect();
    $nov = FuelCardPeriod::where('fuel_card_id', $cardA->id)->whereDate('starts_on', '2026-11-01')->first();
    expect(FuelCardUsage::forPeriod($cardA->fresh(), $nov)['moneyUsedMinor'])->toBe(7000)
        ->and(FuelCardUsage::forPeriod($cardA->fresh(), $dec->fresh())['moneyUsedMinor'])->toBe(5000);

    actingAs($users[0])->patch("/m/vehicles/{$vehicle->id}/fuel/{$fill->id}", fw007P2Fill([
        'fuel_card_id' => $cardB->id, 'filled_on' => '2026-12-12', 'cost' => 70, 'liters' => 20,
    ]))->assertRedirect();
    $bDec = FuelCardPeriod::where('fuel_card_id', $cardB->id)->whereDate('starts_on', '2026-12-01')->first();
    expect(FuelCardUsage::forPeriod($cardA->fresh(), $dec->fresh())['moneyUsedMinor'])->toBe(5000)
        ->and(FuelCardUsage::forPeriod($cardB->fresh(), $bDec)['moneyUsedMinor'])->toBe(7000);

    actingAs($users[0])->delete("/m/vehicles/{$vehicle->id}/fuel/{$fill->id}")->assertRedirect();
    expect(FuelCardUsage::forPeriod($cardB->fresh(), $bDec->fresh())['moneyUsedMinor'])->toBe(0);

    $fill->fresh(); // still trashed
    VehiclesTrash::restore($users[0], 'fuel', $fill->id);
    expect(FuelCardUsage::forPeriod($cardB->fresh(), $bDec->fresh())['moneyUsedMinor'])->toBe(7000);
});

it('syncs a personal card expense when the fill is edited, deleted or restored', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'funding_source' => 'personal', 'currency' => 'EUR',
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id, 'cost' => 80,
    ]))->assertRedirect();
    $fill = VehicleFuelEntry::first();
    expect(Spend::first()->amount)->toBe(8000);

    actingAs($users[0])->patch("/m/vehicles/{$vehicle->id}/fuel/{$fill->id}", fw007P2Fill([
        'fuel_card_id' => $card->id, 'cost' => 55,
    ]))->assertRedirect();
    expect(Spend::first()->amount)->toBe(5500);

    actingAs($users[0])->delete("/m/vehicles/{$vehicle->id}/fuel/{$fill->id}")->assertRedirect();
    expect(Spend::count())->toBe(0)->and(Spend::withTrashed()->count())->toBe(1);

    VehiclesTrash::restore($users[0], 'fuel', $fill->id);
    expect(Spend::count())->toBe(1)->and(Spend::first()->amount)->toBe(5500);
});

it('moves household spend off the books when a fill is reassigned to an employer card', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'name' => 'Personal', 'funding_source' => 'personal', 'currency' => 'EUR',
    ]))->assertRedirect();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'name' => 'Employer', 'funding_source' => 'employer', 'currency' => 'EUR',
    ]))->assertRedirect();
    $personal = FuelCard::where('name', 'Personal')->first();
    $employer = FuelCard::where('name', 'Employer')->first();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $personal->id, 'cost' => 80,
    ]))->assertRedirect();
    $fill = VehicleFuelEntry::first();
    expect(Spend::count())->toBe(1);

    actingAs($users[0])->patch("/m/vehicles/{$vehicle->id}/fuel/{$fill->id}", fw007P2Fill([
        'fuel_card_id' => $employer->id, 'cost' => 80,
    ]))->assertRedirect();

    expect(Spend::count())->toBe(0)
        ->and(VehicleFuelEntry::first()->funding_source)->toBe(VehicleFuelEntry::FUNDING_EMPLOYER_FUEL_CARD);
});

it('refuses archived cards for new fills and keeps their history', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card(['currency' => 'EUR']))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);
    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id, 'cost' => 40,
    ]))->assertRedirect();
    actingAs($users[0])->post("/m/vehicles/fuel-cards/{$card->id}/archive")->assertRedirect();

    actingAs($users[0])->from("/m/vehicles/{$vehicle->id}/fuel")->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id, 'cost' => 40, 'mileage' => 1200,
    ]))->assertSessionHasErrors('fuel_card_id');

    expect(VehicleFuelEntry::count())->toBe(1)
        ->and(FuelCardUsage::forPeriod($card->fresh(), FuelCardPeriod::first())['moneyUsedMinor'])->toBe(4000);
});

it('rejects a fuel card from another family', function () {
    [, $usersA] = fw007P2Family();
    actingAs($usersA[0])->post('/m/vehicles/fuel-cards', fw007P2Card(['currency' => 'EUR']))->assertRedirect();
    $cardA = FuelCard::first();

    [, $usersB] = fw007P2Family();
    $vehicleB = fw007P2Vehicle($usersB[0]);
    actingAs($usersB[0])->from("/m/vehicles/{$vehicleB->id}/fuel")->post("/m/vehicles/{$vehicleB->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $cardA->id, 'cost' => 40,
    ]))->assertSessionHasErrors('fuel_card_id');
});

it('does not double-count a linked personal fuel expense in vehicle operating costs', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'funding_source' => 'personal', 'currency' => 'EUR',
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);
    VehicleExpenses::record($vehicle, $users[0], 30, 'Wash', '2026-12-12');

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'fuel_card_id' => $card->id, 'cost' => 80,
    ]))->assertRedirect();

    $analytics = VehicleAnalytics::forVehicle($vehicle, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
    expect($analytics['total'])->toBe(11000)
        ->and($analytics['householdTotal'])->toBe(11000)
        ->and(collect($analytics['byType'])->firstWhere('key', 'fuel')['amount'])->toBe(8000);
});

it('previews, converts and reverses a standalone fuel expense without duplicating totals', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'funding_source' => 'personal', 'currency' => 'EUR',
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);
    $spend = VehicleExpenses::record($vehicle, $users[0], 90, 'Fuel station', '2026-12-12');

    actingAs($users[0])->postJson('/m/vehicles/fuel-conversions/preview', [
        'spend_id' => $spend->id,
        'vehicle_id' => $vehicle->id,
        'fuel_card_id' => $card->id,
        'liters' => 40,
        'mileage' => 1300,
    ])->assertOk()->assertJson(['createsFill' => true, 'alreadyConverted' => false]);

    actingAs($users[0])->postJson('/m/vehicles/fuel-conversions', [
        'spend_id' => $spend->id,
        'vehicle_id' => $vehicle->id,
        'fuel_card_id' => $card->id,
        'liters' => 40,
        'mileage' => 1300,
        'filled_on' => '2026-12-12',
    ])->assertOk();

    $spend->refresh();
    expect(VehicleFuelEntry::count())->toBe(1)
        ->and(Spend::count())->toBe(1)
        ->and($spend->amount)->toBe(9000)
        ->and($spend->note)->toBe('Fuel station')
        ->and(MonthToDate::total(MonthToDate::visibleEventCurrencies($users[0]->id), 'EUR'))->toBe(9000);

    actingAs($users[0])->postJson('/m/vehicles/fuel-conversions', [
        'spend_id' => $spend->id,
        'vehicle_id' => $vehicle->id,
        'fuel_card_id' => $card->id,
        'liters' => 40,
        'mileage' => 1300,
    ])->assertOk();
    expect(VehicleFuelEntry::count())->toBe(1)->and(FuelConversion::count())->toBe(1);

    $conversion = FuelConversion::first();
    actingAs($users[0])->postJson("/m/vehicles/fuel-conversions/{$conversion->id}/reverse")->assertOk();
    expect(FuelConversion::first()->status)->toBe('reversed')
        ->and(Spend::withoutGlobalScope('household')->find($spend->id)->amount)->toBe(9000)
        ->and(VehicleFuelEntry::count())->toBe(0);
});

it('converts an already linked fuel expense without creating a second fill', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'funding_source' => 'personal', 'currency' => 'EUR',
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", fw007P2Fill([
        'create_expense' => true, 'cost' => 60,
    ]))->assertRedirect();
    $spend = Spend::first();

    actingAs($users[0])->postJson('/m/vehicles/fuel-conversions', [
        'spend_id' => $spend->id,
        'vehicle_id' => $vehicle->id,
        'fuel_card_id' => $card->id,
    ])->assertOk();

    expect(VehicleFuelEntry::count())->toBe(1)
        ->and(VehicleFuelEntry::first()->fuel_card_id)->toBe($card->id)
        ->and(Spend::count())->toBe(1);
});

it('excludes an employer-converted expense from monthly totals, list balances and analytics', function () {
    [, $users] = fw007P2Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P2Card([
        'funding_source' => 'employer', 'currency' => 'EUR',
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = fw007P2Vehicle($users[0]);
    VehicleExpenses::record($vehicle, $users[0], 25, 'Washer fluid', '2026-12-12');
    $fuelSpend = VehicleExpenses::record($vehicle, $users[0], 90, 'Employer fuel receipt', '2026-12-12');

    actingAs($users[0])->postJson('/m/vehicles/fuel-conversions', [
        'spend_id' => $fuelSpend->id,
        'vehicle_id' => $vehicle->id,
        'fuel_card_id' => $card->id,
        'liters' => 40,
        'mileage' => 1400,
        'filled_on' => '2026-12-12',
    ])->assertOk();

    $event = SpendEvent::where('name', 'Vehicles')->first();
    $visible = $event->spends()->get();
    $balances = EventBalances::of($event, $visible, $event->settlements()->get());
    $analytics = VehicleAnalytics::forVehicle($vehicle, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));

    $token = mcpConnect($users[0], (int) CurrentFamily::id(), ['spending' => 'read'])['access_token'];
    [$mcpErr, $mcp] = mcpTool($token, 'spending_get_summary', ['from' => '2026-12-01', 'to' => '2026-12-31']);

    expect(Spend::count())->toBe(1)
        ->and(Spend::withoutGlobalScope('household')->whereKey($fuelSpend->id)->first()->household_excluded)->toBeTrue()
        ->and(Spend::withoutGlobalScope('household')->whereKey($fuelSpend->id)->first()->amount)->toBe(9000)
        ->and(MonthToDate::total(MonthToDate::visibleEventCurrencies($users[0]->id), 'EUR'))->toBe(2500)
        ->and((int) $visible->sum('base_amount'))->toBe(2500)
        ->and($analytics['employerFuelTotal'])->toBe(9000)
        ->and($analytics['householdTotal'])->toBe(2500)
        ->and($analytics['total'])->toBe(11500)
        ->and($mcpErr)->toBeFalse()
        ->and($mcp['expense_count'])->toBe(1);

    actingAs($users[0])->postJson('/m/vehicles/fuel-conversions/'.FuelConversion::first()->id.'/reverse')->assertOk();
    expect(Spend::count())->toBe(2)
        ->and(MonthToDate::total(MonthToDate::visibleEventCurrencies($users[0]->id), 'EUR'))->toBe(11500);
});

it('keeps MCP no-card fuel logging compatible', function () {
    [$family, $users] = fw007P2Family();
    $vehicle = fw007P2Vehicle($users[0]);
    $token = mcpConnect($users[0], $family->id, ['vehicles' => 'write', 'spending' => 'write'])['access_token'];

    [$err, $payload] = mcpTool($token, 'vehicles_log_fuel', [
        'vehicle_id' => $vehicle->id,
        'liters' => 42.5,
        'mileage_km' => 1500,
        'cost' => 90,
        'add_expense' => true,
    ]);

    expect($err)->toBeFalse()
        ->and($payload['expense_recorded'])->toBeTrue()
        ->and(VehicleFuelEntry::first()->fuel_card_id)->toBeNull();
});
