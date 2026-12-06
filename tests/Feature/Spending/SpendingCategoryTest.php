<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Spending\Spend;
use Modules\Spending\SpendCategory;
use Modules\Spending\SpendEvent;

use function Pest\Laravel\actingAs;

function categoryFamily(): array
{
    Http::fake([
        'api.frankfurter.dev/*' => Http::response(['rates' => ['EUR' => 0.2, 'USD' => 1.1, 'RON' => 5.0, 'GBP' => 0.85]]),
        'open.er-api.com/*' => Http::response(['rates' => ['EUR' => 0.2, 'USD' => 1.1, 'RON' => 5.0, 'GBP' => 0.85]]),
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

function categoryEvent(User $admin): SpendEvent
{
    actingAs($admin)->post('/m/spending/events', ['name' => 'Trip', 'currency' => 'EUR'])->assertRedirect();

    return SpendEvent::first();
}

it('normalizes a new category name and rejects a normalized duplicate', function () {
    [, $admin] = categoryFamily();

    actingAs($admin)->post('/m/spending/categories', [
        'name' => "  Pets\u{00A0}toys  ",
        'icon' => 'paw-print',
        'color' => '#7A9A80',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $pets = SpendCategory::where('key', 'pets_toys')->first();
    expect($pets->name)->toBe('Pets toys')
        ->and($pets->name_key)->toBe('pets toys')
        ->and($pets->icon)->toBe('paw-print')
        ->and($pets->color)->toBe('#7A9A80');

    actingAs($admin)->post('/m/spending/categories', ['name' => 'PETS TOYS'])->assertSessionHasErrors('name');
    actingAs($admin)->postJson('/m/spending/categories', ['name' => 'Café'])->assertOk()
        ->assertJsonPath('key', 'cafe');
    actingAs($admin)->postJson('/m/spending/categories', ['name' => "Cafe\u{0301}"])->assertStatus(422);
});

it('offers restore instead of recreating an archived name', function () {
    [, $admin] = categoryFamily();
    actingAs($admin)->post('/m/spending/categories', ['name' => 'Gifts'])->assertRedirect();
    $gifts = SpendCategory::where('key', 'gifts')->first();
    $id = $gifts->id;

    actingAs($admin)->delete("/m/spending/categories/{$id}")->assertRedirect();
    actingAs($admin)->post('/m/spending/categories', ['name' => 'gifts'])->assertSessionHasErrors('name');
    expect(SpendCategory::where('key', 'gifts')->count())->toBe(1);

    actingAs($admin)->post("/m/spending/categories/{$id}/restore")->assertRedirect();
    expect($gifts->fresh()->archived_at)->toBeNull()
        ->and($gifts->fresh()->id)->toBe($id)
        ->and($gifts->fresh()->key)->toBe('gifts');
});

it('renames and recolors without moving historical expenses', function () {
    [, $admin] = categoryFamily();
    $event = categoryEvent($admin);
    actingAs($admin)->post('/m/spending/categories', ['name' => 'Fuel'])->assertRedirect();
    $fuel = SpendCategory::where('key', 'fuel')->first();
    actingAs($admin)->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '40.00', 'currency' => 'USD', 'category' => 'fuel', 'payer_key' => 'u'.$admin->id,
        'note' => 'tank', 'spent_at' => now()->toDateString(),
    ])->assertRedirect();
    $spend = $event->spends()->first();
    $base = $spend->base_amount;

    actingAs($admin)->patch("/m/spending/categories/{$fuel->id}", [
        'name' => 'Car fuel', 'color' => '#2F6B44', 'icon' => 'fuel',
    ])->assertRedirect();

    expect($fuel->fresh()->key)->toBe('fuel')
        ->and($fuel->fresh()->name)->toBe('Car fuel')
        ->and($fuel->fresh()->color)->toBe('#2F6B44')
        ->and($spend->fresh()->category)->toBe('fuel')
        ->and($spend->fresh()->base_amount)->toBe($base)
        ->and($spend->fresh()->currency)->toBe('USD');
});

it('keeps an archived category on an existing expense and out of a new one', function () {
    [, $admin] = categoryFamily();
    $event = categoryEvent($admin);
    actingAs($admin)->post('/m/spending/categories', ['name' => 'Gifts'])->assertRedirect();
    $gifts = SpendCategory::where('key', 'gifts')->first();
    actingAs($admin)->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '12.00', 'currency' => 'EUR', 'category' => 'gifts', 'payer_key' => 'u'.$admin->id,
        'note' => 'book', 'spent_at' => now()->toDateString(),
    ])->assertRedirect();
    $spend = $event->spends()->first();
    actingAs($admin)->delete("/m/spending/categories/{$gifts->id}")->assertRedirect();

    actingAs($admin)->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '3.00', 'currency' => 'EUR', 'category' => 'gifts', 'payer_key' => 'u'.$admin->id,
        'spent_at' => now()->toDateString(),
    ])->assertSessionHasErrors('category');

    actingAs($admin)->patch("/m/spending/spends/{$spend->id}", [
        'amount' => '12.00', 'currency' => 'EUR', 'category' => 'gifts', 'payer_key' => 'u'.$admin->id,
        'note' => 'book for school', 'spent_at' => $spend->spent_at->toDateString(),
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect($spend->fresh()->category)->toBe('gifts')
        ->and($spend->fresh()->note)->toBe('book for school');
});

it('keeps a renamed and archived category in the monthly total and the category drill-down', function () {
    [, $admin] = categoryFamily();
    $event = categoryEvent($admin);
    actingAs($admin)->post('/m/spending/categories', ['name' => 'Fuel'])->assertRedirect();
    actingAs($admin)->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '10.00', 'currency' => 'EUR', 'category' => 'fuel', 'payer_key' => 'u'.$admin->id,
        'spent_at' => now()->toDateString(),
    ])->assertRedirect();
    $before = (int) Spend::where('category', 'fuel')->sum('base_amount');

    $fuel = SpendCategory::where('key', 'fuel')->first();
    actingAs($admin)->patch("/m/spending/categories/{$fuel->id}", ['name' => 'Petrol'])->assertRedirect();
    actingAs($admin)->delete("/m/spending/categories/{$fuel->id}")->assertRedirect();

    expect((int) Spend::where('category', 'fuel')->sum('base_amount'))->toBe($before);
    actingAs($admin)->get('/m/spending/analytics?period=mtd&category=fuel')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('activeCategory', 'fuel')->where('total', $before));
});

it('rejects another family and a member who cannot manage categories', function () {
    [$familyA, $adminA, $memberA] = categoryFamily();
    actingAs($adminA)->post('/m/spending/categories', ['name' => 'Gifts'])->assertRedirect();
    $gifts = SpendCategory::where('key', 'gifts')->first();

    actingAs($memberA)->delete("/m/spending/categories/{$gifts->id}")->assertForbidden();
    actingAs($memberA)->post("/m/spending/categories/{$gifts->id}/restore")->assertForbidden();

    [$familyB, $adminB] = categoryFamily();
    actingAs($adminB)->patch("/m/spending/categories/{$gifts->id}", ['name' => 'Stolen'])->assertNotFound();
    $event = categoryEvent($adminB);
    actingAs($adminB)->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '4.00', 'currency' => 'EUR', 'category' => 'gifts', 'payer_key' => 'u'.$adminB->id,
        'spent_at' => now()->toDateString(),
    ])->assertSessionHasErrors('category');
    expect(SpendCategory::withoutGlobalScopes()->where('family_id', $familyA->id)->where('key', 'gifts')->value('name'))->toBe('Gifts')
        ->and(SpendCategory::withoutGlobalScopes()->where('family_id', $familyB->id)->where('key', 'gifts')->exists())->toBeFalse();
});

it('rejects a second create or rename onto a name the family already has', function () {
    [, $admin] = categoryFamily();
    actingAs($admin)->post('/m/spending/categories', ['name' => 'Fuel'])->assertRedirect();
    actingAs($admin)->post('/m/spending/categories', ['name' => 'Parking'])->assertRedirect();
    actingAs($admin)->post('/m/spending/categories', ['name' => 'fuel'])->assertSessionHasErrors('name');
    $parking = SpendCategory::where('key', 'parking')->first();
    actingAs($admin)->patch("/m/spending/categories/{$parking->id}", ['name' => 'Fuel'])->assertSessionHasErrors('name');
    expect($parking->fresh()->name)->toBe('Parking');
});

it('rejects an icon or colour outside the allowed sets', function () {
    [, $admin] = categoryFamily();
    actingAs($admin)->post('/m/spending/categories', ['name' => 'Gifts', 'icon' => '<svg>', 'color' => 'red'])
        ->assertSessionHasErrors(['icon', 'color']);
    expect(SpendCategory::where('key', 'gifts')->exists())->toBeFalse();
});

it('suffixes normalized duplicates and leaves another family untouched', function () {
    [$familyA] = categoryFamily();
    [$familyB] = categoryFamily();
    $now = now();
    $insert = function (int $familyId, string $key, string $name, string $nameKey) use ($now) {
        DB::table('spending_categories')->insert([
            'family_id' => $familyId,
            'key' => $key,
            'name' => $name,
            'name_key' => $nameKey,
            'icon' => 'tag',
            'color' => '#8A6D9A',
            'is_default' => false,
            'position' => 40,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    };
    $long = str_repeat('N', 40);
    $insert($familyA->id, 'case_a', 'Pets', 'tmp-a1');
    $insert($familyA->id, 'case_b', 'PETS', 'tmp-a2');
    $insert($familyA->id, 'space_a', 'Pets  toys', 'tmp-a3');
    $insert($familyA->id, 'space_b', "Pets\u{00A0}toys", 'tmp-a4');
    $insert($familyA->id, 'uni_a', 'Café', 'tmp-a5');
    $insert($familyA->id, 'uni_b', "Cafe\u{0301}", 'tmp-a6');
    $insert($familyA->id, 'long_a', $long, 'tmp-a7');
    $insert($familyA->id, 'long_b', $long, 'tmp-a8');
    $insert($familyA->id, 'long_c', $long, 'tmp-a9');
    $insert($familyB->id, 'same', 'Pets', 'tmp-b1');

    SpendCategory::backfillNameKeys();

    $name = fn (string $key) => DB::table('spending_categories')->where('family_id', $familyA->id)->where('key', $key)->value('name');
    $keyOf = fn (string $key) => DB::table('spending_categories')->where('family_id', $familyA->id)->where('key', $key)->value('name_key');
    expect($name('case_a'))->toBe('Pets')
        ->and($name('case_b'))->toBe('PETS 2')
        ->and($keyOf('case_a'))->toBe('pets')
        ->and($keyOf('case_b'))->toBe('pets 2')
        ->and($name('space_b'))->toBe('Pets toys 2')
        ->and(mb_strlen($name('long_b')))->toBeLessThanOrEqual(40)
        ->and(mb_strlen($name('long_c')))->toBeLessThanOrEqual(40)
        ->and($keyOf('long_a'))->not->toBe($keyOf('long_b'))
        ->and($keyOf('long_b'))->not->toBe($keyOf('long_c'))
        ->and($name('uni_a'))->toBe('Café')
        ->and($keyOf('uni_b'))->toBe('café 2')
        ->and(DB::table('spending_categories')->where('family_id', $familyB->id)->where('key', 'same')->value('name'))->toBe('Pets');

    $ids = DB::table('spending_categories')->whereIn('key', ['case_a', 'case_b', 'long_a', 'long_b', 'long_c'])->pluck('id', 'key');
    expect($ids)->toHaveCount(5);
});

it('lets a member record an expense in an existing category without managing categories', function () {
    [, $admin, $member] = categoryFamily();
    $event = categoryEvent($admin);
    actingAs($admin)->post('/m/spending/categories', ['name' => 'Gifts'])->assertRedirect();

    actingAs($member)->get('/m/spending/settings')
        ->assertOk()
        ->assertInertia(fn ($p) => $p->where('canManage', false));
    actingAs($member)->get('/m/spending')
        ->assertOk()
        ->assertInertia(fn ($p) => $p->where('canManageCategories', false)->where('spendingUi.display', 'chronological'));

    actingAs($member)->post('/m/spending/categories', ['name' => 'Secret'])->assertForbidden();
    actingAs($member)->postJson('/m/spending/categories', ['name' => 'Secret'])->assertForbidden();

    actingAs($member)->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '8.00', 'currency' => 'EUR', 'category' => 'gifts', 'payer_key' => 'u'.$member->id,
        'spent_at' => now()->toDateString(),
    ])->assertRedirect()->assertSessionHasNoErrors();
    expect(Spend::where('category', 'gifts')->count())->toBe(1);
});

it('keeps each person spending list preference to themselves', function () {
    [, $admin, $member] = categoryFamily();

    actingAs($admin)->get('/m/spending')
        ->assertInertia(fn ($p) => $p->where('spendingUi.display', 'chronological')->where('spendingUi.categoryOrder', 'name'));

    actingAs($admin)->patch('/m/spending/appearance', ['display' => 'category', 'category_order' => 'amount'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();
    expect($admin->fresh()->spending_ui)->toMatchArray(['display' => 'category', 'category_order' => 'amount']);
    $admin->refresh();
    actingAs($admin)->get('/m/spending')
        ->assertInertia(fn ($p) => $p->where('spendingUi.display', 'category')->where('spendingUi.categoryOrder', 'amount'));
    actingAs($member)->get('/m/spending')
        ->assertInertia(fn ($p) => $p->where('spendingUi.display', 'chronological')->where('spendingUi.categoryOrder', 'name'));

    actingAs($admin)->patch('/m/spending/appearance', ['display' => 'tiles'])->assertSessionHasErrors('display');
});

it('reconciles category subtotals with the monthly total, including a custom category', function () {
    [, $admin] = categoryFamily();
    $event = categoryEvent($admin);
    actingAs($admin)->post('/m/spending/categories', ['name' => 'Gifts'])->assertRedirect();
    $day = now()->toDateString();
    actingAs($admin)->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '10.00', 'currency' => 'EUR', 'category' => 'food', 'payer_key' => 'u'.$admin->id, 'spent_at' => $day,
    ])->assertRedirect();
    actingAs($admin)->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '2.50', 'currency' => 'EUR', 'category' => 'gifts', 'payer_key' => 'u'.$admin->id,
        'note' => 'card', 'store' => 'Lidl', 'spent_at' => $day,
    ])->assertRedirect();

    actingAs($admin)->get('/m/spending/analytics?period=mtd&currency=EUR')
        ->assertInertia(fn ($p) => $p->where('total', 1250)->where('count', 2)->where('byCategory', function ($rows) {
            $rows = collect($rows);

            return $rows->sum('amount') === 1250
                && $rows->firstWhere('key', 'food')['count'] === 1
                && $rows->firstWhere('key', 'gifts')['count'] === 1
                && $rows->firstWhere('key', 'gifts')['amount'] === 250;
        }));

    $gifts = SpendCategory::where('key', 'gifts')->first();
    actingAs($admin)->patch("/m/spending/categories/{$gifts->id}", ['name' => 'Presents'])->assertRedirect();
    actingAs($admin)->delete("/m/spending/categories/{$gifts->id}")->assertRedirect();

    actingAs($admin)->get('/m/spending/analytics?period=mtd&currency=EUR&category=gifts')
        ->assertInertia(fn ($p) => $p
            ->where('total', 250)
            ->where('count', 1)
            ->where('entries.0.originalAmount', 250)
            ->where('entries.0.originalCurrency', 'EUR')
            ->where('entries.0.store', 'Lidl')
            ->where('byCategory', fn ($rows) => collect($rows)->sum('amount') === 1250));
});

it('keeps December and January expenses in their own months', function () {
    [, $admin] = categoryFamily();
    $event = categoryEvent($admin);
    actingAs($admin)->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '3.00', 'currency' => 'EUR', 'category' => 'food', 'payer_key' => 'u'.$admin->id, 'spent_at' => '2025-12-31',
    ])->assertRedirect();
    actingAs($admin)->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '4.00', 'currency' => 'EUR', 'category' => 'food', 'payer_key' => 'u'.$admin->id, 'spent_at' => '2026-01-01',
    ])->assertRedirect();

    actingAs($admin)->get('/m/spending/analytics?period=custom&from=2025-12-01&to=2025-12-31&currency=EUR')
        ->assertInertia(fn ($p) => $p->where('total', 300)->where('count', 1));
    actingAs($admin)->get('/m/spending/analytics?period=custom&from=2026-01-01&to=2026-01-31&currency=EUR')
        ->assertInertia(fn ($p) => $p->where('total', 400)->where('count', 1));
});

it('does not report another family expenses in this family totals', function () {
    [, $adminA] = categoryFamily();
    $event = categoryEvent($adminA);
    actingAs($adminA)->post("/m/spending/events/{$event->id}/spends", [
        'amount' => '9.00', 'currency' => 'EUR', 'category' => 'food', 'payer_key' => 'u'.$adminA->id, 'spent_at' => now()->toDateString(),
    ])->assertRedirect();

    [, $adminB] = categoryFamily();
    actingAs($adminB)->get('/m/spending/analytics?period=mtd&currency=EUR&category=food')
        ->assertInertia(fn ($p) => $p->where('total', 0)->where('count', 0)->where('entries', []));
});
