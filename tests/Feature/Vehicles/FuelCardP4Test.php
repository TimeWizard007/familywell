<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Modules\Notifications\PushAlert;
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

function fw012P4Family(): array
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

    return [$family, $users];
}

function fw012P4Card(array $over = []): array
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

it('lets adults create private and shared cards and defaults omitted visibility to private', function () {
    [, $users] = fw012P4Family();

    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Admin private']))->assertRedirect();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Admin shared', 'visibility' => 'family']))->assertRedirect();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Member private', 'visibility' => 'private']))->assertRedirect();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Member shared', 'visibility' => 'family']))->assertRedirect();

    $cards = FuelCard::query()->orderBy('id')->get()->keyBy('name');
    expect($cards['Admin private']->visibility)->toBe('private')
        ->and($cards['Admin private']->created_by)->toBe($users[0]->id)
        ->and($cards['Admin shared']->visibility)->toBe('family')
        ->and($cards['Member private']->created_by)->toBe($users[1]->id)
        ->and($cards['Member shared']->visibility)->toBe('family');
});

it('rejects invalid visibility and unauthorized ownership overrides', function () {
    [, $users] = fw012P4Family();

    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['visibility' => 'household']))
        ->assertSessionHasErrors('visibility');
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['created_by' => $users[0]->id]))
        ->assertSessionHasErrors('created_by');
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['family_id' => 999]))
        ->assertSessionHasErrors('family_id');
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['owner_id' => $users[0]->id]))
        ->assertSessionHasErrors('owner_id');

    expect(FuelCard::count())->toBe(0);
});

it('denies teen fuel-card access and creation', function () {
    [, $users] = fw012P4Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw012P4Card(['visibility' => 'family']))->assertRedirect();

    actingAs($users[3])->get('/m/vehicles/fuel-cards')->assertNotFound();
    actingAs($users[3])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Teen card']))->assertNotFound();
});

it('keeps private cards visible only to the owner, including against another administrator', function () {
    [$family, $users] = fw012P4Family();
    $otherAdmin = User::factory()->create();
    $family->members()->attach($otherAdmin, ['role' => 'admin']);

    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Secret card']))->assertRedirect();
    $card = FuelCard::first();

    actingAs($users[1])->getJson("/m/vehicles/fuel-cards/{$card->id}")
        ->assertOk()
        ->assertJsonPath('card.name', 'Secret card')
        ->assertJsonPath('card.visibility', 'private');

    actingAs($users[2])->get("/m/vehicles/fuel-cards/{$card->id}")->assertNotFound();
    actingAs($otherAdmin)->get("/m/vehicles/fuel-cards/{$card->id}")->assertNotFound();
    actingAs($users[2])->getJson('/m/vehicles/fuel-cards')->assertOk()->assertJsonMissing(['name' => 'Secret card']);
    actingAs($otherAdmin)->getJson('/m/vehicles')->assertOk();
    actingAs($otherAdmin)->get('/m/vehicles')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('fuelCards', fn ($cards) => collect($cards)->pluck('name')->doesntContain('Secret card')));
});

it('shows shared cards to adult members and hides them from unrelated families', function () {
    [, $users] = fw012P4Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Shared card', 'visibility' => 'family']))->assertRedirect();
    $card = FuelCard::first();

    actingAs($users[2])->get("/m/vehicles/fuel-cards/{$card->id}")->assertOk();
    actingAs($users[0])->get("/m/vehicles/fuel-cards/{$card->id}")->assertOk();

    [, $strangers] = fw012P4Family();
    actingAs($strangers[0])->get("/m/vehicles/fuel-cards/{$card->id}")->assertNotFound();
    actingAs($strangers[0])->patch("/m/vehicles/fuel-cards/{$card->id}", fw012P4Card(['name' => 'Hijack']))->assertNotFound();
});

it('lets owners manage their cards and administrators manage another member shared card', function () {
    [, $users] = fw012P4Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Mine private']))->assertRedirect();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Mine shared', 'visibility' => 'family']))->assertRedirect();
    $private = FuelCard::where('name', 'Mine private')->first();
    $shared = FuelCard::where('name', 'Mine shared')->first();

    actingAs($users[1])->patch("/m/vehicles/fuel-cards/{$private->id}", fw012P4Card(['name' => 'Mine private edited']))->assertRedirect();
    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$private->id}/archive")->assertRedirect();
    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$private->id}/restore")->assertRedirect();
    actingAs($users[1])->patch("/m/vehicles/fuel-cards/{$shared->id}", fw012P4Card(['name' => 'Mine shared edited', 'visibility' => 'family']))->assertRedirect();

    actingAs($users[0])->patch("/m/vehicles/fuel-cards/{$shared->id}", fw012P4Card(['name' => 'Admin edited shared', 'visibility' => 'family']))->assertRedirect();
    actingAs($users[0])->get("/m/vehicles/fuel-cards/{$shared->id}/edit")->assertOk();
    actingAs($users[2])->patch("/m/vehicles/fuel-cards/{$shared->id}", fw012P4Card(['name' => 'Nope']))->assertForbidden();
    actingAs($users[2])->post("/m/vehicles/fuel-cards/{$shared->id}/archive")->assertForbidden();

    actingAs($users[0])->get("/m/vehicles/fuel-cards/{$private->id}")->assertNotFound();
    actingAs($users[0])->patch("/m/vehicles/fuel-cards/{$private->id}", fw012P4Card(['name' => 'Stolen']))->assertNotFound();
    actingAs($users[0])->post("/m/vehicles/fuel-cards/{$private->id}/archive")->assertNotFound();
    actingAs($users[2])->post("/m/vehicles/fuel-cards/{$private->id}/restore")->assertNotFound();

    expect($private->fresh()->name)->toBe('Mine private edited')
        ->and($shared->fresh()->name)->toBe('Admin edited shared')
        ->and($shared->fresh()->created_by)->toBe($users[1]->id);
});

it('lets only the owner change visibility and refuses administrator takeover', function () {
    [, $users] = fw012P4Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Toggle', 'visibility' => 'family']))->assertRedirect();
    $card = FuelCard::first();

    actingAs($users[0])->patch("/m/vehicles/fuel-cards/{$card->id}", fw012P4Card(['name' => 'Toggle', 'visibility' => 'private']))
        ->assertForbidden();
    actingAs($users[2])->patch("/m/vehicles/fuel-cards/{$card->id}", fw012P4Card(['name' => 'Toggle', 'visibility' => 'private']))
        ->assertForbidden();
    expect($card->fresh()->visibility)->toBe('family');

    actingAs($users[1])->patch("/m/vehicles/fuel-cards/{$card->id}", fw012P4Card(['name' => 'Toggle', 'visibility' => 'private']))
        ->assertRedirect();
    expect($card->fresh()->visibility)->toBe('private');

    actingAs($users[0])->get("/m/vehicles/fuel-cards/{$card->id}")->assertNotFound();
    actingAs($users[1])->patch("/m/vehicles/fuel-cards/{$card->id}", fw012P4Card(['name' => 'Toggle', 'visibility' => 'family']))
        ->assertRedirect();
    expect($card->fresh()->visibility)->toBe('family')
        ->and(FuelCardPeriod::where('fuel_card_id', $card->id)->count())->toBe(1);
});

it('keeps archived private cards protected', function () {
    [, $users] = fw012P4Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Archived secret']))->assertRedirect();
    $card = FuelCard::first();
    actingAs($users[1])->post("/m/vehicles/fuel-cards/{$card->id}/archive")->assertRedirect();

    actingAs($users[1])->getJson('/m/vehicles/fuel-cards?archived=1')->assertJsonPath('cards.0.name', 'Archived secret');
    actingAs($users[0])->getJson('/m/vehicles/fuel-cards?archived=1')->assertJsonCount(0, 'cards');
    actingAs($users[0])->get("/m/vehicles/fuel-cards/{$card->id}")->assertNotFound();
});

it('preserves shared cards after owner departure and keeps private cards hidden', function () {
    [$family, $users] = fw012P4Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Kept shared', 'visibility' => 'family']))->assertRedirect();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Kept private']))->assertRedirect();
    $shared = FuelCard::where('name', 'Kept shared')->first();
    $private = FuelCard::where('name', 'Kept private')->first();
    $vehicle = Vehicle::createFor($users[1], ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);
    actingAs($users[1])->post("/m/vehicles/{$vehicle->id}/fuel", [
        'filled_on' => '2026-12-12', 'liters' => 20, 'mileage' => 1100, 'fuel_card_id' => $shared->id, 'cost' => 40, 'currency' => 'RON',
    ])->assertRedirect();
    $fillId = VehicleFuelEntry::first()->id;

    $family->members()->detach($users[1]->id);

    actingAs($users[1])->get('/m/vehicles/fuel-cards')->assertRedirect();
    actingAs($users[0])->get("/m/vehicles/fuel-cards/{$shared->id}")->assertOk();
    actingAs($users[0])->patch("/m/vehicles/fuel-cards/{$shared->id}", fw012P4Card(['name' => 'Admin kept shared', 'visibility' => 'family']))->assertRedirect();
    actingAs($users[2])->get("/m/vehicles/fuel-cards/{$shared->id}")->assertOk();
    actingAs($users[0])->get("/m/vehicles/fuel-cards/{$private->id}")->assertNotFound();
    actingAs($users[2])->getJson('/m/vehicles/fuel-cards')->assertJsonMissing(['name' => 'Kept private']);
    expect($private->fresh()->visibility)->toBe('private')
        ->and($private->fresh()->created_by)->toBe($users[1]->id)
        ->and(VehicleFuelEntry::find($fillId)?->fuel_card_id)->toBe($shared->id);

    $family->members()->attach($users[1], ['role' => 'member']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    actingAs($users[1])->get("/m/vehicles/fuel-cards/{$private->id}")->assertOk();

    $other = Family::factory()->create(['owner_id' => $users[1]->id]);
    $other->members()->attach($users[1], ['role' => 'admin']);
    app(ModuleRegistry::class)->enable('vehicles', $other->id);
    session(['active_family_id' => $other->id]);
    actingAs($users[1])->get("/m/vehicles/fuel-cards/{$private->id}")->assertNotFound();
});

it('keeps a private card hidden after the owner account is deleted', function () {
    [, $users] = fw012P4Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Gone owner']))->assertRedirect();
    $card = FuelCard::first();
    $cardId = $card->id;

    $users[1]->delete();

    $fresh = FuelCard::withoutGlobalScopes()->find($cardId);
    expect($fresh)->not->toBeNull()
        ->and($fresh->visibility)->toBe('private')
        ->and($fresh->created_by)->toBeNull();

    actingAs($users[0])->get("/m/vehicles/fuel-cards/{$cardId}")->assertNotFound();
    actingAs($users[2])->getJson('/m/vehicles/fuel-cards')->assertJsonMissing(['name' => 'Gone owner']);
});

it('rejects inaccessible private cards during fuel logging and redacts related payloads', function () {
    [, $users] = fw012P4Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Hidden pump']))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = Vehicle::createFor($users[0], ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);
    actingAs($users[1])->post("/m/vehicles/{$vehicle->id}/fuel", [
        'filled_on' => '2026-12-12', 'liters' => 18, 'mileage' => 1080, 'fuel_card_id' => $card->id, 'cost' => 30, 'currency' => 'RON',
    ])->assertRedirect();

    actingAs($users[2])->post("/m/vehicles/{$vehicle->id}/fuel", [
        'filled_on' => '2026-12-13', 'liters' => 10, 'mileage' => 1100, 'fuel_card_id' => $card->id, 'cost' => 20, 'currency' => 'RON',
    ])->assertSessionHasErrors('fuel_card_id');

    actingAs($users[2])->get("/m/vehicles/{$vehicle->id}/fuel")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('fuelCards', fn ($cards) => collect($cards)->pluck('id')->doesntContain($card->id))
            ->where('entries.0.fuelCardId', null)
            ->where('entries.0.liters', 18));

    actingAs($users[1])->get("/m/vehicles/{$vehicle->id}/fuel")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('entries.0.fuelCardId', $card->id));

    expect(VehicleFuelEntry::count())->toBe(1)
        ->and(VehicleFuelEntry::first()->fuel_card_id)->toBe($card->id);
});

it('does not notify unauthorized members about a private card', function () {
    [, $users] = fw012P4Family();
    Notification::fake();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card([
        'name' => 'Private alerts',
        'assigned_user_id' => $users[2]->id,
        'money_limit' => '10.00',
    ]))->assertSessionHasErrors('assigned_user_id');
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card([
        'name' => 'Private alerts',
        'money_limit' => '10.00',
    ]))->assertRedirect();
    $card = FuelCard::first();
    $vehicle = Vehicle::createFor($users[1], ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);
    actingAs($users[1])->post("/m/vehicles/{$vehicle->id}/fuel", [
        'filled_on' => '2026-12-12', 'liters' => 20, 'mileage' => 1100, 'fuel_card_id' => $card->id, 'cost' => 12, 'currency' => 'RON',
    ])->assertRedirect();

    Notification::assertNotSentTo($users[2], PushAlert::class);
    Notification::assertSentTo($users[1], PushAlert::class);
});

it('enforces the same fuel-card permissions over MCP', function () {
    [$family, $users] = fw012P4Family();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'MCP private']))->assertRedirect();
    actingAs($users[1])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'MCP shared', 'visibility' => 'family']))->assertRedirect();
    $private = FuelCard::where('name', 'MCP private')->first();
    $shared = FuelCard::where('name', 'MCP shared')->first();
    $vehicle = Vehicle::createFor($users[0], ['make' => 'Dacia', 'model' => 'Duster', 'current_mileage' => 1000]);

    $memberToken = mcpConnect($users[2], $family->id, ['vehicles' => 'write'])['access_token'];
    $adminToken = mcpConnect($users[0], $family->id, ['vehicles' => 'write'])['access_token'];

    [, $list] = mcpTool($memberToken, 'vehicles_list_fuel_cards');
    expect(collect($list['cards'])->pluck('name')->all())->toContain('MCP shared')->not->toContain('MCP private');

    [$err] = mcpTool($memberToken, 'vehicles_get_fuel_card', ['fuel_card_id' => $private->id]);
    expect($err)->toBeTrue();
    [$adminErr] = mcpTool($adminToken, 'vehicles_get_fuel_card', ['fuel_card_id' => $private->id]);
    expect($adminErr)->toBeTrue();
    [$sharedErr, $got] = mcpTool($memberToken, 'vehicles_get_fuel_card', ['fuel_card_id' => $shared->id]);
    expect($sharedErr)->toBeFalse()->and($got['card']['name'])->toBe('MCP shared');

    [$logErr] = mcpTool($memberToken, 'vehicles_log_fuel', [
        'vehicle_id' => $vehicle->id, 'liters' => 12, 'mileage_km' => 1100, 'fuel_card_id' => $private->id,
    ]);
    expect($logErr)->toBeTrue();
    expect(VehicleFuelEntry::count())->toBe(0);

    $family->members()->detach($users[2]->id);
    mcpCall($memberToken, 'tools/call', ['name' => 'vehicles_list_fuel_cards', 'arguments' => (object) []])
        ->assertForbidden();
});

it('migrates existing cards to family visibility and defaults new rows to private', function () {
    [, $users] = fw012P4Family();
    actingAs($users[0])->post('/m/vehicles/fuel-cards', fw012P4Card(['name' => 'Legacy shared', 'visibility' => 'family']))->assertRedirect();
    $card = FuelCard::first();
    $card->forceFill(['archived_at' => now(), 'created_by' => null])->save();
    $periodCount = FuelCardPeriod::count();
    $id = $card->id;

    Schema::table('vehicles_fuel_cards', function ($table) {
        $table->dropIndex(['family_id', 'visibility', 'archived_at']);
        $table->dropColumn('visibility');
    });
    expect(Schema::hasColumn('vehicles_fuel_cards', 'visibility'))->toBeFalse();

    $migration = require base_path('modules/vehicles/database/migrations/2026_12_25_100000_add_fuel_card_visibility.php');
    $migration->up();

    $fresh = FuelCard::withoutGlobalScopes()->find($id);
    expect($fresh->visibility)->toBe('family')
        ->and($fresh->id)->toBe($id)
        ->and($fresh->created_by)->toBeNull()
        ->and($fresh->archived_at)->not->toBeNull()
        ->and(FuelCardPeriod::count())->toBe($periodCount);

    actingAs($users[0])->get("/m/vehicles/fuel-cards/{$id}")->assertOk();
    actingAs($users[0])->post("/m/vehicles/fuel-cards/{$id}/restore")->assertRedirect();

    DB::table('vehicles_fuel_cards')->insert([
        'family_id' => $card->family_id,
        'name' => 'Brand new',
        'icon' => 'fuel',
        'color' => '#B5623C',
        'currency' => 'RON',
        'volume_unit' => 'l',
        'funding_source' => 'personal',
        'billing_start_day' => 1,
        'created_by' => $users[1]->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect(DB::table('vehicles_fuel_cards')->where('name', 'Brand new')->value('visibility'))->toBe('private');
});

it('exposes visibility labels in every supported locale', function () {
    foreach (['en', 'ro', 'de', 'fr', 'nl', 'sv', 'nb', 'pt', 'es', 'pl'] as $locale) {
        $vehicles = Translations::all($locale)['vehicles'];
        expect($vehicles['fuel_card_visibility'])->not->toBeEmpty()
            ->and($vehicles['fuel_card_visibility_private'])->not->toBeEmpty()
            ->and($vehicles['fuel_card_visibility_family'])->not->toBeEmpty();
    }
    $pl = Translations::all('pl')['vehicles'];
    expect($pl['fuel_card_visibility'])->toBe('Widoczność karty')
        ->and($pl['fuel_card_visibility_private'])->toBe('Tylko dla mnie')
        ->and($pl['fuel_card_visibility_private_hint'])->toBe('Inni członkowie rodziny nie widzą tej karty.')
        ->and($pl['fuel_card_visibility_family'])->toBe('Dla rodziny')
        ->and($pl['fuel_card_visibility_family_hint'])->toBe('Dorośli członkowie rodziny mogą korzystać z tej karty.')
        ->and($pl['fuel_card_notify_exceeded_label'])->toBe('Przekroczono limit.')
        ->and(Translations::all('en')['vehicles']['fuel_card_notify_exceeded_label'])->toBe('Allowance exceeded.')
        ->and(Translations::all('en')['vehicles']['fuel_card_notify_exceeded'])->toBe(':axis over by :over (used :used).');
});
