<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Modules\Notifications\NotificationCategories;
use Modules\Notifications\PushAlert;
use Modules\Spending\MonthToDate;
use Modules\Spending\Spend;
use Modules\Spending\SpendEvent;
use Modules\Vehicles\FuelCard;
use Modules\Vehicles\FuelCardAlert;
use Modules\Vehicles\FuelCardAlerts;
use Modules\Vehicles\FuelCardPeriod;
use Modules\Vehicles\FuelConversion;
use Modules\Vehicles\FuelStats;
use Modules\Vehicles\Vehicle;
use Modules\Vehicles\VehicleAnalytics;
use Modules\Vehicles\VehicleExpenses;
use Modules\Vehicles\VehicleFuelEntry;

use function Pest\Laravel\actingAs;

function fw007P3Family(): array
{
    $users = User::factory()->count(3)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id, 'timezone' => 'Europe/Bucharest']);
    $family->members()->attach($users[0], ['role' => 'admin']);
    $family->members()->attach($users[1], ['role' => 'member']);
    $family->members()->attach($users[2], ['role' => 'teen']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    $registry = app(ModuleRegistry::class);
    $registry->enable('vehicles', $family->id);
    $registry->enable('spending', $family->id);
    Http::fake([
        'https://api.frankfurter.dev/*' => Http::response(['rates' => []], 200),
        'https://open.er-api.com/*' => Http::response(['rates' => []], 200),
    ]);

    return [$family, $users];
}

function fw007P3Card(array $over = []): array
{
    return array_merge([
        'name' => 'Fleet',
        'icon' => 'fuel',
        'color' => '#B5623C',
        'currency' => 'RON',
        'volume_unit' => 'l',
        'funding_source' => 'personal',
        'billing_start_day' => 1,
        'money_limit' => '100.00',
        'volume_limit' => '50',
        'visibility' => 'family',
    ], $over);
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('keeps household excluded spends recoverable through trash, purge and conversion history', function () {
    [, $users] = fw007P3Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P3Card(['funding_source' => 'employer', 'currency' => 'EUR']))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = Vehicle::createFor($users[0], ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);
    $spend = VehicleExpenses::record($vehicle, $users[0], 40, 'Fuel station', '2026-12-12');

    actingAs($users[0])->postJson('/m/vehicles/fuel-conversions', [
        'spend_id' => $spend->id,
        'vehicle_id' => $vehicle->id,
        'fuel_card_id' => $card->id,
        'liters' => 20,
        'mileage' => 1200,
        'filled_on' => '2026-12-12',
    ])->assertOk();

    expect(Spend::query()->whereKey($spend->id)->exists())->toBeFalse()
        ->and(Spend::includingExcluded()->whereKey($spend->id)->first()->household_excluded)->toBeTrue()
        ->and(MonthToDate::total(MonthToDate::visibleEventCurrencies($users[0]->id), 'EUR'))->toBe(0);

    $conversion = FuelConversion::first();
    expect($conversion->spend->id)->toBe($spend->id);

    Spend::includingExcluded()->whereKey($spend->id)->first()->delete();
    expect(Spend::onlyTrashed()->whereKey($spend->id)->exists())->toBeFalse()
        ->and(Spend::includingExcluded()->onlyTrashed()->whereKey($spend->id)->exists())->toBeTrue();

    actingAs($users[0])->get('/settings/recently-deleted')->assertOk()
        ->assertInertia(fn ($p) => $p->has('items'));
    actingAs($users[0])->post("/settings/recently-deleted/spending/expense/{$spend->id}")->assertRedirect();
    expect(Spend::includingExcluded()->whereKey($spend->id)->exists())->toBeTrue();

    actingAs($users[0])->get('/m/vehicles/fuel-conversions')->assertOk()
        ->assertInertia(fn ($p) => $p->component('vehicles/fuel-conversions/index')->has('conversions', 1));
    actingAs($users[0])->get('/m/spending')->assertOk();
    expect(Spend::query()->whereKey($spend->id)->exists())->toBeFalse();

    Spend::includingExcluded()->whereKey($spend->id)->first()->delete();
    Spend::includingExcluded()->onlyTrashed()->whereKey($spend->id)->first()
        ->forceFill(['deleted_at' => now()->subDays(40)])->save();
    $this->artisan('trash:purge')->assertSuccessful();
    expect(Spend::includingExcluded()->withTrashed()->whereKey($spend->id)->exists())->toBeFalse();
});

it('flags incomplete operating costs when FX is unresolved', function () {
    [, $users] = fw007P3Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P3Card([
        'currency' => 'EUR', 'money_limit' => null, 'volume_limit' => null, 'funding_source' => 'employer',
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = Vehicle::createFor($users[0], ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", [
        'filled_on' => '2026-12-12',
        'liters' => 10,
        'volume_quantity' => 10,
        'volume_unit' => 'l',
        'cost' => 20,
        'currency' => 'USD',
        'mileage' => 1100,
        'fuel_card_id' => $card->id,
    ])->assertRedirect();

    $fill = VehicleFuelEntry::first();
    $fill->forceFill(['operating_fx_status' => 'unresolved', 'operating_minor' => null])->save();

    $stats = FuelStats::forEntries($vehicle->fuelEntries()->get());
    $analytics = VehicleAnalytics::forVehicle($vehicle, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'));
    expect($stats['incomplete'])->toBeTrue()
        ->and($stats['incompleteCount'])->toBe(1)
        ->and($stats['costPerKm'])->toBeNull()
        ->and($analytics['incomplete'])->toBeTrue()
        ->and($analytics['costPerKm'])->toBeNull();
});

it('renders fuel card pages for members and lets adult members open the create form', function () {
    [, $users] = fw007P3Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P3Card())->assertRedirect();
    $card = FuelCard::first();

    actingAs($users[1])->get('/m/vehicles')->assertOk();
    actingAs($users[1])->get('/m/vehicles/fuel-cards')->assertOk();
    actingAs($users[1])->get("/m/vehicles/fuel-cards/{$card->id}")->assertOk();
    actingAs($users[1])->get('/m/vehicles/fuel-cards/new')->assertOk();
    actingAs($users[0])->get('/m/vehicles/fuel-cards/new')->assertOk();
    actingAs($users[0])->get("/m/vehicles/fuel-cards/{$card->id}/edit")->assertOk();
    actingAs($users[1])->get("/m/vehicles/fuel-cards/{$card->id}/edit")->assertForbidden();
    actingAs($users[0])->get('/m/vehicles/fuel-conversions')->assertOk();
    actingAs($users[0])->get('/m/vehicles/fuel-conversions/new')->assertOk();
});

it('notifies the highest crossed threshold once and consumes lower identities', function () {
    [, $users] = fw007P3Family();
    Notification::fake();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P3Card(['assigned_user_id' => $users[1]->id]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = Vehicle::createFor($users[0], ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);

    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", [
        'filled_on' => '2026-12-12',
        'liters' => 46,
        'volume_quantity' => 46,
        'volume_unit' => 'l',
        'cost' => 92,
        'currency' => 'RON',
        'mileage' => 1100,
        'fuel_card_id' => $card->id,
        'create_expense' => true,
    ])->assertRedirect();

    Notification::assertSentTo($users[1], PushAlert::class);
    Notification::assertNotSentTo($users[2], PushAlert::class);

    $period = FuelCardPeriod::first();
    $ids = FuelCardAlert::withoutGlobalScopes()->where('recipient_id', $users[1]->id)->pluck('identity')->sort()->values()->all();
    expect($ids)->toContain('money:80')->toContain('money:90')->toContain('volume:80')->toContain('volume:90')
        ->and(FuelCardAlert::withoutGlobalScopes()->where('identity', 'money:90')->where('status', 'sent')->count())->toBe(1);

    Notification::fake();
    FuelCardAlerts::afterUsageChange($card->fresh());
    Notification::assertNothingSent();
    expect(FuelCardAlert::withoutGlobalScopes()->where('period_id', $period->id)->count())->toBeGreaterThan(0);
});

it('does not re-arm consumed thresholds after an edit or delete', function () {
    [, $users] = fw007P3Family();
    Notification::fake();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P3Card(['assigned_user_id' => $users[0]->id, 'money_limit' => '50.00']))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = Vehicle::createFor($users[0], ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);
    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", [
        'filled_on' => '2026-12-12', 'liters' => 10, 'volume_quantity' => 10, 'volume_unit' => 'l',
        'cost' => 45, 'currency' => 'RON', 'mileage' => 1100, 'fuel_card_id' => $card->id,
    ])->assertRedirect();
    $count = FuelCardAlert::withoutGlobalScopes()->count();
    $fill = VehicleFuelEntry::first();
    actingAs($users[0])->patch("/m/vehicles/{$vehicle->id}/fuel/{$fill->id}", [
        'filled_on' => '2026-12-12', 'liters' => 10, 'volume_quantity' => 10, 'volume_unit' => 'l',
        'cost' => 20, 'currency' => 'RON', 'mileage' => 1100, 'fuel_card_id' => $card->id,
    ])->assertRedirect();
    actingAs($users[0])->delete("/m/vehicles/{$vehicle->id}/fuel/{$fill->id}")->assertRedirect();
    expect(FuelCardAlert::withoutGlobalScopes()->count())->toBe($count);
});

it('sends renewal and pre-renewal reminders once per recipient', function () {
    [, $users] = fw007P3Family();
    Notification::fake();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P3Card(['billing_start_day' => 1, 'assigned_user_id' => $users[0]->id]))->assertRedirect();
    $period = FuelCardPeriod::first();
    expect($period->ends_on->toDateString())->toBe('2026-12-31');

    Carbon::setTestNow(Carbon::parse('2026-12-29 08:00:00', 'UTC'));
    FuelCardAlerts::tick('2026-12-29');
    expect(FuelCardAlert::withoutGlobalScopes()->where('identity', 'pre_renewal')->where('status', 'sent')->count())->toBe(1);
    FuelCardAlerts::tick('2026-12-29');
    expect(FuelCardAlert::withoutGlobalScopes()->where('identity', 'pre_renewal')->count())->toBe(1);

    Carbon::setTestNow(Carbon::parse('2027-01-01 08:00:00', 'UTC'));
    FuelCardAlerts::tick('2027-01-01');
    expect(FuelCardAlert::withoutGlobalScopes()->where('identity', 'renewal')->where('status', 'sent')->count())->toBe(1);
});

it('retries a failed ledger claim without creating a second identity', function () {
    [, $users] = fw007P3Family();
    $users[0]->forceFill(['locale' => 'pl'])->save();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P3Card(['assigned_user_id' => $users[0]->id, 'name' => 'Karta']))->assertRedirect();
    $card = FuelCard::first();
    $period = FuelCardPeriod::first();
    FuelCardAlert::withoutGlobalScopes()->create([
        'family_id' => $card->family_id,
        'fuel_card_id' => $card->id,
        'period_id' => $period->id,
        'recipient_id' => $users[0]->id,
        'identity' => 'renewal',
        'status' => FuelCardAlert::STATUS_FAILED,
        'attempts' => 1,
        'claimed_at' => now()->subMinutes(20),
        'last_error' => 'delivery_failed',
    ]);
    Notification::fake();
    FuelCardAlerts::tick('2026-12-20');
    expect(FuelCardAlert::withoutGlobalScopes()->where('identity', 'renewal')->count())->toBe(1)
        ->and(FuelCardAlert::withoutGlobalScopes()->where('identity', 'renewal')->first()->status)->toBe('sent');
    Notification::assertSentTo($users[0], PushAlert::class, function (PushAlert $n) use ($card) {
        return str_contains($n->title, 'Karta')
            && str_contains($n->body, 'odnowiona')
            && $n->url === '/m/vehicles/fuel-cards/'.$card->id
            && ! str_contains($n->body, 'ponawiany');
    });
});

it('retries combined money and volume claims as one localized notification', function () {
    [, $users] = fw007P3Family();
    $users[0]->forceFill(['locale' => 'pl'])->save();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P3Card(['assigned_user_id' => $users[0]->id, 'name' => 'Karta']))->assertRedirect();
    $card = FuelCard::first();
    $period = FuelCardPeriod::first();
    foreach (['money:90', 'volume:90'] as $identity) {
        FuelCardAlert::withoutGlobalScopes()->create([
            'family_id' => $card->family_id,
            'fuel_card_id' => $card->id,
            'period_id' => $period->id,
            'recipient_id' => $users[0]->id,
            'identity' => $identity,
            'status' => FuelCardAlert::STATUS_FAILED,
            'attempts' => 1,
            'claimed_at' => now()->subMinutes(20),
            'last_error' => 'delivery_failed',
        ]);
    }
    Notification::fake();
    FuelCardAlerts::tick('2026-12-20');
    expect(FuelCardAlert::withoutGlobalScopes()->whereIn('identity', ['money:90', 'volume:90'])->count())->toBe(2)
        ->and(FuelCardAlert::withoutGlobalScopes()->whereIn('identity', ['money:90', 'volume:90'])->where('status', 'sent')->count())->toBe(2);
    Notification::assertSentToTimes($users[0], PushAlert::class, 1);
    Notification::assertSentTo($users[0], PushAlert::class, function (PushAlert $n) {
        return str_contains($n->title, 'Limity karty') && str_contains($n->body, 'wykorzystano');
    });
});

it('does not retry a fuel-card alert to a recipient who is no longer authorized', function () {
    [$family, $users] = fw007P3Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P3Card(['assigned_user_id' => $users[1]->id]))->assertRedirect();
    $card = FuelCard::first();
    $period = FuelCardPeriod::first();
    FuelCardAlert::withoutGlobalScopes()->create([
        'family_id' => $card->family_id,
        'fuel_card_id' => $card->id,
        'period_id' => $period->id,
        'recipient_id' => $users[1]->id,
        'identity' => 'renewal',
        'status' => FuelCardAlert::STATUS_FAILED,
        'attempts' => 1,
        'claimed_at' => now()->subMinutes(20),
        'last_error' => 'delivery_failed',
    ]);
    $family->members()->detach($users[1]->id);
    Notification::fake();
    FuelCardAlerts::tick('2026-12-20');
    Notification::assertNothingSent();
    expect(FuelCardAlert::withoutGlobalScopes()->where('identity', 'renewal')->first()->status)->toBe('failed');
});

it('keeps conversion and excluded receipts behind spending-list authorization', function () {
    [, $users] = fw007P3Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P3Card(['funding_source' => 'employer', 'currency' => 'EUR']))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = Vehicle::createFor($users[0], ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);
    actingAs($users[0])->post('/m/spending/events', ['name' => 'Private fuel', 'currency' => 'EUR'])->assertRedirect();
    $event = SpendEvent::latest('id')->first();
    actingAs($users[0])->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '40.00', 'currency' => 'EUR', 'category' => 'transport', 'payer_key' => 'u'.$users[0]->id, 'spent_at' => '2026-12-12',
    ])->assertRedirect();
    $spend = Spend::latest('id')->first();
    $event->setVisibility('private');

    actingAs($users[1])->postJson('/m/vehicles/fuel-conversions/preview', [
        'spend_id' => $spend->id, 'vehicle_id' => $vehicle->id, 'fuel_card_id' => $card->id, 'liters' => 20, 'mileage' => 1200,
    ])->assertStatus(422);
    actingAs($users[1])->postJson('/m/vehicles/fuel-conversions', [
        'spend_id' => $spend->id, 'vehicle_id' => $vehicle->id, 'fuel_card_id' => $card->id, 'liters' => 20, 'mileage' => 1200, 'filled_on' => '2026-12-12',
    ])->assertStatus(422);

    actingAs($users[0])->postJson('/m/vehicles/fuel-conversions', [
        'spend_id' => $spend->id, 'vehicle_id' => $vehicle->id, 'fuel_card_id' => $card->id, 'liters' => 20, 'mileage' => 1200, 'filled_on' => '2026-12-12',
    ])->assertOk();
    actingAs($users[1])->get('/m/vehicles/fuel-conversions')->assertOk()
        ->assertInertia(fn ($p) => $p->component('vehicles/fuel-conversions/index')->has('conversions', 0));
    actingAs($users[0])->get('/m/vehicles/fuel-conversions')->assertOk()
        ->assertInertia(fn ($p) => $p->has('conversions', 1));
});

it('localizes notification text in the recipient language', function () {
    [, $users] = fw007P3Family();
    $users[1]->forceFill(['locale' => 'pl'])->save();
    Notification::fake();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P3Card(['assigned_user_id' => $users[1]->id, 'name' => 'Karta']))->assertRedirect();
    $vehicle = Vehicle::createFor($users[0], ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);
    actingAs($users[0])->post("/m/vehicles/{$vehicle->id}/fuel", [
        'filled_on' => '2026-12-12', 'liters' => 46, 'volume_quantity' => 46, 'volume_unit' => 'l',
        'cost' => 92, 'currency' => 'RON', 'mileage' => 1100, 'fuel_card_id' => FuelCard::first()->id,
    ])->assertRedirect();

    Notification::assertSentTo($users[1], PushAlert::class, function (PushAlert $n) {
        return str_contains($n->title, 'Karta') && (str_contains($n->body, 'Wykorzystano') || str_contains($n->body, 'wykorzystano') || str_contains($n->title, 'Limit'));
    });
});

it('registers the fuel_cards notification category while vehicles is enabled', function () {
    [$family] = fw007P3Family();
    expect(NotificationCategories::forFamily($family->id))->toHaveKey('fuel_cards');
});

it('lists fuel cards over MCP and keeps spending summaries free of excluded expenses', function () {
    [$family, $users] = fw007P3Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw007P3Card(['funding_source' => 'employer', 'currency' => 'EUR']))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = Vehicle::createFor($users[0], ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);
    $spend = VehicleExpenses::record($vehicle, $users[0], 40, 'Fuel', '2026-12-12');
    actingAs($users[0])->postJson('/m/vehicles/fuel-conversions', [
        'spend_id' => $spend->id, 'vehicle_id' => $vehicle->id, 'fuel_card_id' => $card->id,
        'liters' => 20, 'mileage' => 1200, 'filled_on' => '2026-12-12',
    ])->assertOk();

    $token = mcpConnect($users[0], $family->id, ['vehicles' => 'read', 'spending' => 'read'])['access_token'];
    [, $list] = mcpTool($token, 'vehicles_list_fuel_cards');
    expect($list['cards'][0]['name'])->toBe('Fleet');
    [, $got] = mcpTool($token, 'vehicles_get_fuel_card', ['fuel_card_id' => $card->id]);
    expect($got['card']['id'])->toBe($card->id)->and($got['periods'])->not->toBeEmpty();
    [, $summary] = mcpTool($token, 'spending_get_summary', ['from' => '2026-12-01', 'to' => '2026-12-31']);
    expect($summary['expense_count'])->toBe(0);
    [, $listed] = mcpTool($token, 'spending_list_expenses', ['from' => '2026-12-01', 'to' => '2026-12-31']);
    expect(collect($listed['expenses'] ?? $listed['items'] ?? [])->pluck('id')->all())->not->toContain($spend->id);
});

it('keeps fuel-card translation placeholders aligned in every locale', function () {
    $en = Translations::all('en')['vehicles'];
    $keys = array_filter(array_keys($en), fn ($k) => str_starts_with($k, 'fuel_card') || str_starts_with($k, 'fuel_conversion') || str_starts_with($k, 'operating_incomplete') || in_array($k, ['fuel_cards', 'fuel_cards_subtitle', 'fuel_cards_all', 'fuel_cards_empty', 'fuel_conversions', 'fuel_conversions_subtitle', 'fuel_conversions_empty', 'fuel_settled_amount', 'fuel_original_currency', 'fuel_fx_unresolved', 'fuel_fx_status', 'fuel_preview_allowance', 'fuel_projected_volume', 'fuel_confirm_historical'], true));
    foreach (array_keys(Translations::LOCALES) as $locale) {
        $map = Translations::all($locale)['vehicles'];
        foreach ($keys as $key) {
            expect($map[$key] ?? null)->not->toBeNull();
            preg_match_all('/:[a-z_]+/', $en[$key], $a);
            preg_match_all('/:[a-z_]+/', $map[$key], $b);
            expect($b[0])->toBe($a[0]);
        }
    }
    expect(Arr::dot(Translations::all('pl'))['vehicles.fuel_cards'])->toBe('Karty paliwowe');
});
