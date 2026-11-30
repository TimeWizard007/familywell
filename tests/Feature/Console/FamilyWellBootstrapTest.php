<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Translations;
use Illuminate\Support\Facades\Cache;

use function Pest\Laravel\actingAs;

it('creates the first account on an empty installation', function () {
    expect(User::count())->toBe(0)->and(Family::count())->toBe(0);

    $this->artisan('familywell:bootstrap', ['email' => ' Owner@Example.com '])
        ->expectsOutputToContain('First account created for owner@example.com')
        ->assertSuccessful();

    $user = User::sole();
    expect($user->email)->toBe('owner@example.com')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->name)->toBeNull()
        ->and($user->is_platform_admin)->toBeFalse()
        ->and($user->families)->toHaveCount(0)
        ->and(Family::count())->toBe(0);
});

it('rejects an invalid email', function () {
    $this->artisan('familywell:bootstrap', ['email' => 'not-an-email'])
        ->assertFailed();

    expect(User::count())->toBe(0);
});

it('refuses a second bootstrap', function () {
    $this->artisan('familywell:bootstrap', ['email' => 'first@example.com'])->assertSuccessful();

    $this->artisan('familywell:bootstrap', ['email' => 'second@example.com'])
        ->expectsOutputToContain('already has a user or a family')
        ->assertFailed();

    expect(User::count())->toBe(1)
        ->and(User::sole()->email)->toBe('first@example.com');
});

it('refuses bootstrap when a family already exists', function () {
    $owner = User::factory()->create();
    Family::factory()->create(['owner_id' => $owner->id]);

    $this->artisan('familywell:bootstrap', ['email' => 'another@example.com'])
        ->expectsOutputToContain('already has a user or a family')
        ->assertFailed();
});

it('refuses bootstrap when only a user already exists', function () {
    User::factory()->create(['email' => 'existing@example.com']);

    $this->artisan('familywell:bootstrap', ['email' => 'another@example.com'])
        ->expectsOutputToContain('already has a user or a family')
        ->assertFailed();

    expect(User::count())->toBe(1);
});

it('refuses when another bootstrap holds the lock', function () {
    $lock = Cache::lock('familywell:bootstrap', 30);
    expect($lock->get())->toBeTrue();

    try {
        $this->artisan('familywell:bootstrap', ['email' => 'race@example.com'])
            ->expectsOutputToContain('Another bootstrap is already running')
            ->assertFailed();
    } finally {
        $lock->release();
    }

    expect(User::count())->toBe(0);
});

it('refuses when the cache store cannot provide a shared lock', function () {
    config(['cache.default' => 'null']);
    Cache::forgetDriver();

    $this->artisan('familywell:bootstrap', ['email' => 'nolock@example.com'])
        ->expectsOutputToContain('Cache store cannot provide a shared lock')
        ->assertFailed();

    expect(User::count())->toBe(0);
});

it('lets the bootstrap account sign in with an email code and reach family onboarding', function () {
    $this->artisan('familywell:bootstrap', ['email' => 'owner@example.com'])->assertSuccessful();

    // Existing-account path (bootstrap already inserted the row): land on the app, then RequireName → About you.
    signInWithCode('owner@example.com')->assertRedirect(route('dashboard', absolute: false));

    $user = User::sole();
    actingAs($user)->get('/dashboard')->assertRedirect(route('onboarding.about'));
    // RequireName used redirect()->guest(), so About you returns to the intended dashboard URL;
    // RequireFamily then sends a family-less user into onboarding.
    actingAs($user)->post('/onboarding/about', ['name' => 'Owner'])->assertRedirect();
    actingAs($user->fresh())->get('/dashboard')->assertRedirect(route('onboarding.index'));

    actingAs($user->fresh())->post('/onboarding', [
        'name' => 'The Household',
        'color' => '#2D5E3A',
        'emoji' => '🏡',
    ])->assertRedirect(route('onboarding.invite', absolute: false));

    expect($user->fresh()->families)->toHaveCount(1)
        ->and($user->fresh()->families->first()->pivot->role)->toBe('admin');
});

it('keeps HTTP registration blocked without an invitation after bootstrap', function () {
    $this->artisan('familywell:bootstrap', ['email' => 'owner@example.com'])->assertSuccessful();

    signInWithCode('newcomer@example.com')
        ->assertSessionHasErrors(['code' => Translations::get('auth.invite_required')]);

    $this->assertGuest();
    expect(User::where('email', 'newcomer@example.com')->exists())->toBeFalse()
        ->and(User::count())->toBe(1);
});
