<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Spending\Fx;
use Modules\Spending\MonthToDate;
use Modules\Spending\SpendEvent;

use function Pest\Laravel\actingAs;

function reportFamily(): array
{
    Cache::flush();
    Http::fake([
        'api.frankfurter.dev/*' => Http::response(['rates' => ['EUR' => 1.4, 'USD' => 1.1, 'RON' => 5]]),
        'open.er-api.com/*' => Http::response(['rates' => ['EUR' => 1.4, 'USD' => 1.1, 'RON' => 5]]),
    ]);
    $admin = User::factory()->create();
    $member = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $admin->id]);
    $family->members()->attach($admin, ['role' => 'admin']);
    $family->members()->attach($member, ['role' => 'member']);
    session(['active_family_id' => $family->id]);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('spending', $family->id);

    return [$family, $admin, $member];
}

function reportInsert(Family $family, SpendEvent $event, User $user, int $count, string $category, string $day, int $cents = 2000): void
{
    $now = now();
    $rows = [];
    for ($i = 0; $i < $count; $i++) {
        $rows[] = [
            'family_id' => $family->id,
            'spend_event_id' => $event->id,
            'amount' => $cents,
            'currency' => 'EUR',
            'base_amount' => $cents,
            'rate' => 1,
            'category' => $category,
            'spent_at' => $day,
            'created_by' => $user->id,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('spending_spends')->insert($chunk);
    }
}

it('includes every expense in the month, past the 200 row feed', function () {
    [$family, $admin, $member] = reportFamily();
    actingAs($admin)->post('/m/spending/events', ['name' => 'Trip', 'currency' => 'EUR'])->assertRedirect();
    actingAs($admin)->post('/m/spending/events', ['name' => 'Private', 'currency' => 'EUR'])->assertRedirect();
    $trip = SpendEvent::where('name', 'Trip')->first();
    $private = SpendEvent::where('name', 'Private')->first();
    $private->setVisibility('private');
    $today = now()->toDateString();
    $lastMonth = now()->subMonthNoOverflow()->startOfMonth()->toDateString();
    reportInsert($family, $trip, $admin, 4, 'food', $lastMonth);
    reportInsert($family, $private, $admin, 3, 'food', $today);

    [$otherFamily, $otherAdmin] = reportFamily();
    actingAs($otherAdmin)->post('/m/spending/events', ['name' => 'Elsewhere', 'currency' => 'EUR'])->assertRedirect();
    reportInsert($otherFamily, SpendEvent::where('name', 'Elsewhere')->first(), $otherAdmin, 5, 'food', $today);

    session(['active_family_id' => $family->id]);
    actingAs($admin)->post('/m/spending/categories', ['name' => 'Gifts'])->assertRedirect();
    $gifts = DB::table('spending_categories')->where('family_id', $family->id)->where('key', 'gifts')->first();
    actingAs($admin)->delete('/m/spending/categories/'.$gifts->id)->assertRedirect();

    foreach ([0, 1, 199, 200, 201, 1000] as $count) {
        DB::table('spending_spends')->where('spend_event_id', $trip->id)->where('spent_at', $today)->delete();
        reportInsert($family, $trip, $admin, $count, 'food', $today);
        actingAs($member)->get('/m/spending')
            ->assertInertia(fn ($page) => $page
                ->where('thisMonth.total', $count * 2000)
                ->where('monthGroups', fn ($groups) => collect($groups)->sum('amount') === $count * 2000
                    && collect($groups)->sum('count') === $count)
                ->where('expenses', fn ($rows) => count($rows) <= 200));
    }

    DB::table('spending_spends')->where('spend_event_id', $trip->id)->where('spent_at', $today)->delete();
    reportInsert($family, $trip, $admin, 200, 'food', $today);
    reportInsert($family, $trip, $admin, 40, 'gifts', $today);
    reportInsert($family, $trip, $admin, 10, 'other', $today);

    actingAs($member)->get('/m/spending/analytics?period=mtd&currency=EUR')
        ->assertInertia(fn ($page) => $page
            ->where('total', 500000)
            ->where('count', 250)
            ->where('byCategory', fn ($rows) => collect($rows)->sum('amount') === 500000
                && collect($rows)->sum('count') === 250
                && collect($rows)->firstWhere('key', 'gifts')['count'] === 40)
            ->where('entries', []));

    $ids = [];
    $cursor = null;
    do {
        $url = '/m/spending/month-expenses?category=food'.($cursor ? '&cursor='.urlencode($cursor) : '');
        $payload = actingAs($member)->getJson($url)->assertOk()->json();
        foreach ($payload['expenses'] as $row) {
            expect($ids)->not->toContain($row['id']);
            $ids[] = $row['id'];
        }
        $cursor = $payload['next'];
    } while ($cursor);
    expect($ids)->toHaveCount(200);

    $pageIds = new ArrayObject;
    for ($page = 1; $page <= 4; $page++) {
        actingAs($member)->get('/m/spending/analytics?period=mtd&currency=EUR&category=food&entries_page='.$page)
            ->assertInertia(fn ($view) => $view
                ->where('total', 400000)
                ->where('count', 200)
                ->where('entries', function ($rows) use ($pageIds) {
                    foreach ($rows as $row) {
                        $pageIds[] = $row['id'];
                    }

                    return count($rows) === 50;
                }));
    }
    expect(collect($pageIds)->unique())->toHaveCount(200);
});

it('reconciles the month total with each converted expense', function () {
    [$family, $admin] = reportFamily();
    actingAs($admin)->post('/m/spending/events', ['name' => 'Trip', 'currency' => 'RON'])->assertRedirect();
    $trip = SpendEvent::first();
    $day = now()->toDateString();
    foreach ([1, 1, 1] as $cents) {
        DB::table('spending_spends')->insert([
            'family_id' => $family->id,
            'spend_event_id' => $trip->id,
            'amount' => $cents,
            'currency' => 'RON',
            'base_amount' => $cents,
            'rate' => 1,
            'category' => 'food',
            'spent_at' => $day,
            'created_by' => $admin->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $ccy = MonthToDate::visibleEventCurrencies($admin->id);
    $each = 0;
    foreach (MonthToDate::monthSpends($ccy) as $row) {
        $each += Fx::convert((int) $row->base_amount, 'RON', 'EUR');
    }
    // Summing the three base cents first, then converting, rounds 4.2 to 4. Per expense it is 1+1+1.
    expect(MonthToDate::total($ccy, 'EUR'))->toBe(3)
        ->and($each)->toBe(3)
        ->and((int) round(3 * 1.4))->toBe(4);

    actingAs($admin)->get('/m/spending/analytics?period=mtd&currency=EUR')
        ->assertInertia(fn ($page) => $page
            ->where('total', 3)
            ->where('count', 3)
            ->where('byCategory', fn ($rows) => collect($rows)->sum('amount') === 3));
    actingAs($admin)->get('/m/spending')
        ->assertInertia(fn ($page) => $page
            ->where('thisMonth.total', 3)
            ->where('monthGroups', fn ($rows) => collect($rows)->sum('amount') === 3 && collect($rows)->sum('count') === 3));
});

it('keeps a missing exchange rate from dropping expenses', function () {
    Cache::flush();
    Http::fake([
        'api.frankfurter.dev/*' => Http::response([], 500),
        'open.er-api.com/*' => Http::response([], 500),
    ]);
    $admin = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $admin->id]);
    $family->members()->attach($admin, ['role' => 'admin']);
    session(['active_family_id' => $family->id]);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('spending', $family->id);
    actingAs($admin)->post('/m/spending/events', ['name' => 'Trip', 'currency' => 'USD'])->assertRedirect();
    $trip = SpendEvent::where('name', 'Trip')->first();
    reportInsert($family, $trip, $admin, 2, 'food', now()->toDateString(), 500);
    actingAs($admin)->get('/m/spending/analytics?period=mtd&currency=EUR')
        ->assertInertia(fn ($page) => $page->where('count', 2)->where('total', 1000)
            ->where('byCategory', fn ($rows) => collect($rows)->sum('amount') === 1000));
});
