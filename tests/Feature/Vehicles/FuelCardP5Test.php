<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Carbon\Carbon;
use Modules\Shopping\ShoppingList;
use Modules\Spending\SpendSetting;
use Modules\Vehicles\FuelCard;
use Modules\Vehicles\FuelCardPeriod;
use Modules\Vehicles\Vehicle;
use Modules\Vehicles\VehicleFuelEntry;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-20 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function fw012P5Family(): array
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
    app(ModuleRegistry::class)->enable('notifications', $family->id);
    app(ModuleRegistry::class)->enable('spending', $family->id);
    app(ModuleRegistry::class)->enable('shopping', $family->id);

    return [$family, $users];
}

function fw012P5Card(array $over = []): array
{
    return array_merge([
        'name' => 'Member card',
        'icon' => 'fuel',
        'color' => '#B5623C',
        'currency' => 'RON',
        'volume_unit' => 'l',
        'funding_source' => 'personal',
        'billing_start_day' => 1,
        'money_limit' => '100.00',
        'volume_limit' => '50',
    ], $over);
}

it('uses a dedicated exceeded-allowance checkbox label in every locale', function () {
    foreach (['en', 'ro', 'de', 'fr', 'nl', 'sv', 'nb', 'pt', 'es', 'pl'] as $locale) {
        $vehicles = Translations::all($locale)['vehicles'];
        expect($vehicles['fuel_card_notify_exceeded_label'])->not->toBeEmpty()
            ->and($vehicles['fuel_card_notify_exceeded_label'])->not->toContain(':')
            ->and($vehicles['fuel_card_notify_exceeded'])->toContain(':axis')
            ->and($vehicles['fuel_card_private_notify'])->not->toBeEmpty();
    }
});

it('defaults a new fuel card to the family spending currency rather than the interface language', function () {
    [, $users] = fw012P5Family();
    $users[1]->forceFill(['locale' => 'pl'])->save();
    SpendSetting::current()->forceFill(['default_currency' => 'PLN'])->save();

    actingAs($users[1])->get('/m/vehicles/fuel-cards/new')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('defaultCurrency', 'PLN')->where('currentUserId', $users[1]->id));

    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P5Card(['name' => 'Zloty card', 'currency' => 'PLN']))->assertRedirect();
    expect(FuelCard::first()->currency)->toBe('PLN');

    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P5Card(['name' => 'Explicit euro', 'currency' => 'EUR']))->assertRedirect();
    expect(FuelCard::where('name', 'Explicit euro')->first()->currency)->toBe('EUR');
});

it('creates exactly one card for one successful submission', function () {
    [, $users] = fw012P5Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P5Card(['name' => 'Once']))->assertRedirect();
    expect(FuelCard::count())->toBe(1);
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P5Card(['name' => 'Once']))->assertRedirect();
    expect(FuelCard::count())->toBe(2);
});

it('keeps private-card notification assignment with the owner', function () {
    [, $users] = fw012P5Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P5Card([
        'name' => 'Private owner alerts',
        'assigned_user_id' => $users[2]->id,
    ]))->assertSessionHasErrors('assigned_user_id');

    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P5Card(['name' => 'Private owner alerts']))->assertRedirect();
    $card = FuelCard::first();
    expect($card->visibility)->toBe('private')->and($card->assigned_user_id)->toBe($users[1]->id);

    actingAs($users[1])->get("/m/vehicles/fuel-cards/{$card->id}/edit")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('card.visibility', 'private')->where('currentUserId', $users[1]->id));
});

it('preserves shared-card assignment and normalizes it when the owner makes the card private', function () {
    [, $users] = fw012P5Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P5Card([
        'name' => 'Shared alerts',
        'visibility' => 'family',
        'assigned_user_id' => $users[2]->id,
    ]))->assertRedirect();
    $card = FuelCard::first();
    expect($card->assigned_user_id)->toBe($users[2]->id);

    actingAs($users[1])->patch("/m/vehicles/fuel-cards/{$card->id}", fw012P5Card([
        'name' => 'Shared alerts',
        'visibility' => 'private',
        'assigned_user_id' => $users[2]->id,
    ]))->assertSessionHasErrors('assigned_user_id');

    actingAs($users[1])->patch("/m/vehicles/fuel-cards/{$card->id}", fw012P5Card([
        'name' => 'Shared alerts',
        'visibility' => 'private',
    ]))->assertRedirect();
    expect($card->fresh()->visibility)->toBe('private')
        ->and($card->fresh()->assigned_user_id)->toBe($users[1]->id);
});

it('lets another adult edit or delete a shared vehicle fill without exposing a private card or corrupting its period', function () {
    [, $users] = fw012P5Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P5Card(['name' => 'Hidden pump']))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = Vehicle::createFor($users[0], ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);
    actingAs($users[1])->post("/m/vehicles/{$vehicle->id}/fuel", [
        'filled_on' => '2026-12-12', 'liters' => 18, 'mileage' => 1080, 'fuel_card_id' => $card->id, 'cost' => 30, 'currency' => 'RON',
    ])->assertRedirect();
    $entry = VehicleFuelEntry::first();
    $period = FuelCardPeriod::first();
    expect($period->toPayload($card)['moneyUsedMinor'])->toBe(3000);

    actingAs($users[2])->patch("/m/vehicles/{$vehicle->id}/fuel/{$entry->id}", [
        'filled_on' => '2026-12-12', 'liters' => 20, 'mileage' => 1080, 'fuel_card_id' => $card->id, 'cost' => 40, 'currency' => 'RON',
    ])->assertRedirect();
    expect($entry->fresh()->fuel_card_id)->toBe($card->id)
        ->and($entry->fresh()->liters)->toEqual(20)
        ->and(FuelCardPeriod::first()->toPayload($card->fresh())['moneyUsedMinor'])->toBe(4000);

    actingAs($users[2])->get("/m/vehicles/{$vehicle->id}/fuel")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('entries.0.fuelCardId', null));

    actingAs($users[2])->delete("/m/vehicles/{$vehicle->id}/fuel/{$entry->id}")->assertRedirect();
    expect(VehicleFuelEntry::count())->toBe(0)
        ->and(FuelCardPeriod::first()->toPayload($card->fresh())['moneyUsedMinor'])->toBe(0)
        ->and(FuelCard::count())->toBe(1);
    actingAs($users[2])->get("/m/vehicles/fuel-cards/{$card->id}")->assertNotFound();
    actingAs($users[1])->get("/m/vehicles/fuel-cards/{$card->id}")->assertOk();
});

it('keeps MCP shopping quantity fields canonical while widgets can localize display', function () {
    [, $users] = fw012P5Family();
    actingAs($users[1])->post('/m/shopping/lists', ['name' => 'Week'])->assertRedirect();
    $listId = (int) ShoppingList::withoutGlobalScopes()->value('id');
    actingAs($users[1])->post("/m/shopping/lists/{$listId}/items", [
        'name' => 'Milk', 'quantity_mode' => 'structured', 'quantity_amount' => '2', 'quantity_unit' => 'pcs',
    ])->assertRedirect();

    [$family] = [Family::first()];
    mcpKeys();
    $token = mcpConnect($users[1], $family->id, ['shopping' => 'write'])['access_token'];
    [, $got] = mcpTool($token, 'shopping_get_list', ['list_id' => $listId]);
    $item = collect($got['items'])->firstWhere('name', 'Milk');
    expect($item['quantity'])->toBe('2 pcs')
        ->and($item['quantity_mode'])->toBe('structured')
        ->and($item['quantity_amount'])->toBe('2')
        ->and($item['quantity_unit'])->toBe('pcs');
});
