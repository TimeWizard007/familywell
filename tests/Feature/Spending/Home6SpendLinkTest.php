<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Modules\Shopping\ShoppingList;
use Modules\Shopping\ShoppingShop;
use Modules\Spending\Spend;
use Modules\Spending\SpendCategory;
use Modules\Spending\SpendEvent;
use Modules\Spending\SpendingUi;

function home6SpendFamily(int $members = 3): array
{
    test()->withoutVite();
    $users = User::factory()->count($members)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id, 'timezone' => 'Europe/Bucharest']);
    $family->members()->attach($users[0], ['role' => 'admin']);
    $family->members()->attach($users[1], ['role' => 'member']);
    if ($members > 2) {
        $family->members()->attach($users[2], ['role' => 'teen']);
    }
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    app(ModuleRegistry::class)->enable('spending', $family->id);
    app(ModuleRegistry::class)->enable('wallet', $family->id);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    SpendCategory::ensureDefaults();

    return [$family, $users];
}

function home6SpendPayload(SpendEvent $event, array $extra = []): array
{
    return [
        'amount' => 12.5,
        'currency' => $event->currency,
        'category' => 'food',
        'payer_key' => 'u'.auth()->id(),
        'store' => 'Corner Bakery',
        'spent_at' => FamilyClock::today(),
        ...$extra,
    ];
}

it('keeps shopping and spending lists independent and allows optional links', function () {
    [, $users] = home6SpendFamily();
    $this->actingAs($users[0]);
    $event = SpendEvent::createFor($users[0], ['name' => 'Household', 'currency' => 'EUR']);
    $list = ShoppingList::createFor($users[0], ['name' => 'Weekly shop', 'store' => 'Corner Bakery']);
    $shop = ShoppingShop::query()->where('name', 'Corner Bakery')->firstOrFail();

    $this->post("/m/spending/events/{$event->id}/spends", home6SpendPayload($event, [
        'shopping_list_id' => $list->id,
        'shopping_shop_id' => $shop->id,
    ]))->assertRedirect();
    $this->post("/m/spending/events/{$event->id}/spends", home6SpendPayload($event, [
        'amount' => 8,
        'store' => 'Farmers market',
        'add_anyway' => true,
    ]))->assertRedirect();
    $this->post("/m/spending/events/{$event->id}/spends", home6SpendPayload($event, [
        'amount' => 4.2,
        'shopping_list_id' => $list->id,
        'add_anyway' => true,
    ]))->assertRedirect();

    $linked = Spend::query()->where('shopping_list_id', $list->id)->orderBy('id')->get();
    expect($linked)->toHaveCount(2)
        ->and($linked[0]->shopping_shop_id)->toBe($shop->id)
        ->and($linked[0]->store)->toBe('Corner Bakery')
        ->and(Spend::query()->where('store', 'Farmers market')->value('shopping_list_id'))->toBeNull()
        ->and(SpendEvent::query()->count())->toBeGreaterThan(0)
        ->and(ShoppingList::query()->count())->toBe(1);
});

it('preserves historical store names after shop rename, merge and shopping-list trash', function () {
    [, $users] = home6SpendFamily();
    $this->actingAs($users[0]);
    $event = SpendEvent::createFor($users[0], ['name' => 'Household', 'currency' => 'EUR']);
    $keep = ShoppingShop::create(['name' => 'Keep Shop']);
    $away = ShoppingShop::create(['name' => 'Away Shop']);
    $list = ShoppingList::createFor($users[0], ['name' => 'Rename list']);

    $this->post("/m/spending/events/{$event->id}/spends", home6SpendPayload($event, [
        'store' => 'Away Shop',
        'shopping_shop_id' => $away->id,
        'shopping_list_id' => $list->id,
    ]))->assertRedirect();
    $spend = Spend::query()->firstOrFail();

    $this->patch("/m/shopping/shops/{$away->id}", ['name' => 'Away Renamed'])->assertRedirect();
    $spend->refresh();
    expect($spend->store)->toBe('Away Shop')
        ->and($spend->shopping_shop_name)->toBe('Away Renamed')
        ->and($spend->amount)->toBe(1250);

    $this->patch("/m/shopping/shops/{$away->id}", ['name' => 'Keep Shop'])->assertRedirect();
    $spend->refresh();
    expect($spend->store)->toBe('Away Shop')
        ->and($spend->shopping_shop_id)->toBe($keep->id)
        ->and($spend->shopping_shop_name)->toBe('Keep Shop')
        ->and($spend->base_amount)->toBe(1250);

    $this->patch("/m/shopping/lists/{$list->id}", ['name' => 'Renamed list'])->assertRedirect();
    expect($spend->fresh()->shopping_list_name)->toBe('Renamed list');

    $this->delete("/m/shopping/lists/{$list->id}")->assertRedirect();
    $spend->refresh();
    expect($spend->shopping_list_id)->toBe($list->id)
        ->and($spend->shopping_list_name)->toBe('Renamed list')
        ->and($spend->store)->toBe('Away Shop');
});

it('rejects archived spending lists, other families and teens', function () {
    [$family, $users] = home6SpendFamily();
    $this->actingAs($users[0]);
    $event = SpendEvent::createFor($users[0], ['name' => 'Household', 'currency' => 'EUR']);
    $event->forceFill(['archived_at' => now()])->save();
    $this->post("/m/spending/events/{$event->id}/spends", home6SpendPayload($event))->assertSessionHasErrors('archived');

    $other = Family::factory()->create(['owner_id' => $users[1]->id]);
    $other->members()->attach($users[1], ['role' => 'admin']);
    $this->actingAs($users[2])->get('/m/spending/finish-expense')->assertNotFound();
    $this->actingAs($users[2])->post('/m/spending/finish-expense', [
        'idempotency_key' => 'teen-finish',
        'amount' => 3,
        'currency' => 'EUR',
        'category' => 'food',
        'spent_at' => FamilyClock::today(),
    ])->assertNotFound();

    $this->actingAs($users[1])->withSession(['active_family_id' => $other->id]);
    CurrentFamily::set($other->id);
    app(ModuleRegistry::class)->enable('shopping', $other->id);
    app(ModuleRegistry::class)->enable('spending', $other->id);
    SpendCategory::ensureDefaults();
    $this->get('/m/spending/finish-expense')->assertOk();
    expect(Spend::query()->count())->toBe(0);
    CurrentFamily::set($family->id);
});

it('creates one finish expense, skips without writing, and ignores retries', function () {
    [, $users] = home6SpendFamily();
    $this->actingAs($users[0]);
    $list = ShoppingList::createFor($users[0], ['name' => 'Costco run', 'store' => 'Costco']);
    $shop = ShoppingShop::query()->where('name', 'Costco')->firstOrFail();
    $event = SpendEvent::others($users[0]);

    $this->getJson('/m/spending/finish-expense')->assertOk()
        ->assertJsonPath('eventId', $event->id);

    $payload = [
        'idempotency_key' => 'finish:list-'.$list->id.':sess-1',
        'event_id' => $event->id,
        'amount' => 21.4,
        'currency' => $event->currency,
        'category' => 'food',
        'store' => 'Costco',
        'spent_at' => FamilyClock::today(),
        'shopping_list_id' => $list->id,
        'shopping_shop_id' => $shop->id,
        'remember_list' => true,
    ];
    $this->postJson('/m/spending/finish-expense', $payload)->assertOk()->assertJsonPath('duplicate', false);
    $this->postJson('/m/spending/finish-expense', $payload)->assertOk()->assertJsonPath('duplicate', true);
    expect(Spend::query()->count())->toBe(1)
        ->and(Spend::query()->value('shopping_list_id'))->toBe($list->id)
        ->and(SpendingUi::shoppingEventId($users[0]->fresh()))->toBe($event->id);

    $this->postJson('/m/spending/finish-expense', [
        ...$payload,
        'idempotency_key' => 'finish:list-'.$list->id.':sess-2',
        'amount' => 9.1,
        'add_anyway' => true,
    ])->assertOk();
    expect(Spend::query()->count())->toBe(2);

    $copy = Spend::query()->firstOrFail();
    $this->post("/m/spending/spends/{$copy->id}/duplicate")->assertRedirect();
    expect(Spend::query()->whereNotNull('idempotency_key')->count())->toBe(2)
        ->and(Spend::query()->count())->toBe(3);
});

it('does not assign a shop for an all-shops finish and keeps unlinked expenses valid', function () {
    [, $users] = home6SpendFamily();
    $this->actingAs($users[0]);
    $list = ShoppingList::createFor($users[0], ['name' => 'Mixed shops']);
    $event = SpendEvent::createFor($users[0], ['name' => 'Household', 'currency' => 'EUR']);

    $this->postJson('/m/spending/finish-expense', [
        'idempotency_key' => 'finish:list-'.$list->id.':all',
        'event_id' => $event->id,
        'amount' => 15,
        'currency' => 'EUR',
        'category' => 'food',
        'spent_at' => FamilyClock::today(),
        'shopping_list_id' => $list->id,
    ])->assertOk();

    $spend = Spend::query()->firstOrFail();
    expect($spend->shopping_list_id)->toBe($list->id)
        ->and($spend->shopping_shop_id)->toBeNull()
        ->and($spend->store)->toBeNull();

    $this->post("/m/spending/events/{$event->id}/spends", home6SpendPayload($event, [
        'store' => 'Farmers market',
        'add_anyway' => true,
    ]))->assertRedirect();
    expect(Spend::query()->where('store', 'Farmers market')->value('shopping_shop_id'))->toBeNull();
});
