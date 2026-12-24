<?php

use App\Broadcasting\FamilyChannel;
use App\Broadcasting\InventoryChannel;
use App\Models\Family;
use App\Models\FamilyInvitation;
use App\Models\User;
use App\Notifications\LoginCode;
use App\Support\Auth\EmailCode;
use App\Support\Modules\ModuleRegistry;
use App\Support\Security\PublicUrl;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Modules\Birthdays\BirthdayDate;
use Modules\Calendar\IcsFetcher;
use Modules\Contacts\Person;
use Modules\Inventory\InventoryItem;
use Modules\Notes\Folder;
use Modules\Notes\Note;
use Modules\Recipes\Recipe;

use function Pest\Laravel\actingAs;

function sec001s2Family(): array
{
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);

    return [$family, $user];
}

it('does not trust client forwarded headers when TRUSTED_PROXIES is empty', function () {
    config(['security.trusted_proxies' => '']);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->withHeaders([
            'X-Forwarded-For' => '198.51.100.20',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'evil.example',
        ])
        ->get('/login')
        ->assertOk();

    expect(request()->ip())->toBe('203.0.113.10')
        ->and(request()->secure())->toBeFalse()
        ->and(request()->getHost())->not->toBe('evil.example');
});

it('honours forwarded https and client ip from a configured trusted proxy', function () {
    config(['security.trusted_proxies' => '203.0.113.10']);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->withHeaders([
            'X-Forwarded-For' => '198.51.100.20',
            'X-Forwarded-Proto' => 'https',
        ])
        ->get('/login')
        ->assertOk();

    expect(request()->ip())->toBe('198.51.100.20')
        ->and(request()->secure())->toBeTrue();
});

it('marks the session cookie Secure when a trusted proxy reports HTTPS', function () {
    config(['security.trusted_proxies' => '203.0.113.10', 'session.secure' => null]);

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->withHeaders(['X-Forwarded-Proto' => 'https'])
        ->get('/login')
        ->assertOk();

    $cookie = collect($response->headers->getCookies())->first(fn ($c) => str_contains($c->getName(), 'session'));
    expect($cookie)->not->toBeNull()
        ->and($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and(strtolower((string) $cookie->getSameSite()))->toBe('lax');
});

it('does not mark the session cookie Secure on plain HTTP without a trusted proxy', function () {
    config(['security.trusted_proxies' => '', 'session.secure' => null]);

    $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->withHeaders(['X-Forwarded-Proto' => 'https'])
        ->get('/login')
        ->assertOk();

    $cookie = collect($response->headers->getCookies())->first(fn ($c) => str_contains($c->getName(), 'session'));
    expect($cookie)->not->toBeNull()
        ->and($cookie->isSecure())->toBeFalse();
});

it('defaults Reverb origins to the application host instead of a wildcard', function () {
    expect(config('reverb.apps.apps.0.allowed_origins'))->not->toContain('*')
        ->and(config('reverb.apps.apps.0.rate_limiting.enabled'))->toBeTrue();
});

it('rejects an untrusted Host header outside local and testing', function () {
    app()->detectEnvironment(fn () => 'production');
    config(['app.url' => 'https://family.example']);

    $this->get('http://evil.example/login')->assertStatus(400);
    $this->get('http://family.example/login')->assertOk();
});

it('keeps generated login URLs on the configured application host', function () {
    config(['app.url' => 'https://family.example']);
    URL::forceRootUrl('https://family.example');
    expect(route('login'))->toContain('family.example')
        ->and(route('login'))->not->toContain('evil.example');
});

it('disables the public demo unless demo mode is enabled', function () {
    config(['security.demo_enabled' => false]);
    $this->get('/demo')->assertNotFound();
    $this->get('/login')->assertOk()->assertInertia(fn ($page) => $page->where('canDemo', false));
});

it('disables reviewer password login unless it is explicitly enabled', function () {
    config(['security.password_login' => false]);
    User::factory()->create(['email' => 'reviewer@example.com']);

    $this->post('/login/password', ['email' => 'reviewer@example.com', 'password' => 'password'])
        ->assertNotFound();
    $this->assertGuest();
    $this->get('/login')->assertOk()->assertInertia(fn ($page) => $page->where('canPasswordLogin', false));
});

it('does not keep a revoked member inside the previous family tenant', function () {
    [$familyA, $user] = sec001s2Family();
    app(ModuleRegistry::class)->enable('inventory', $familyA->id);
    $item = InventoryItem::create(['name' => 'A-Secret', 'quantity' => 1, 'family_id' => $familyA->id]);

    $familyB = Family::factory()->create(['owner_id' => $user->id]);
    $familyB->members()->attach($user, ['role' => 'admin']);
    $familyA->members()->detach($user->id);

    actingAs($user)->withSession(['active_family_id' => $familyA->id])
        ->get("/m/inventory/items/{$item->id}")
        ->assertNotFound();
});

it('sends CSP report-only and nosniff on HTML responses', function () {
    $response = $this->get('/login')->assertOk();
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('X-Frame-Options', 'DENY');
    $csp = (string) $response->headers->get('Content-Security-Policy-Report-Only');
    $nonce = null;
    expect($csp)->toContain("default-src 'self'")
        ->and($csp)->toContain("'wasm-unsafe-eval'")
        ->and($csp)->not->toContain("'unsafe-eval'");
    expect(preg_match("/'nonce-([^']+)'/", $csp, $match))->toBe(1);
    $nonce = $match[1];
    expect($response->getContent())->toContain('nonce="'.$nonce.'"')
        ->and((string) $response->headers->get('Link'))->not->toContain('nonce=')
        ->and(strlen((string) $response->headers->get('Link')))->toBeLessThan(16_384);
});

it('rejects an invalid CSRF token when CSRF is enforced', function () {
    app()->detectEnvironment(fn () => 'local');
    $this->from('/login')->get('/login')->assertOk();
    $this->post('/locale', [
        'locale' => 'en',
        '_token' => 'invalid-csrf-token',
    ])->assertStatus(419);
});

it('rejects a state-changing request without a CSRF token when CSRF is enforced', function () {
    app()->detectEnvironment(fn () => 'local');
    $this->post('/locale', ['locale' => 'en'])->assertStatus(419);
});

it('refuses MCP without a bearer token even when Passport keys are absent', function () {
    config(['passport.private_key' => null, 'passport.public_key' => null]);
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertUnauthorized();
});

it('blocks IPv6 loopback and unique-local calendar URLs', function (string $url) {
    IcsFetcher::$resolveUsing = null;
    expect(fn () => IcsFetcher::get($url))->toThrow(RuntimeException::class, 'blocked');
})->with([
    'v6 loopback' => ['http://[::1]/cal.ics'],
    'v6 ula' => ['http://[fd12:3456:789a::1]/cal.ics'],
]);

it('treats a mixed public and private DNS answer as blocked', function () {
    expect(PublicUrl::publicAddresses('cal.example.com', fn () => ['93.184.216.34', '10.0.0.5']))->toBe([]);
});

it('clips and redacts client-error reports and does not store localStorage dumps', function () {
    Log::spy();

    $this->post('/client-error', [
        'message' => str_repeat('m', 800).' token=super-secret',
        'url' => 'https://family.example/dashboard?session=abc',
        'stack' => 'Error: boom',
        'storage' => '{"token":"leak"}',
        'ua' => 'Pest',
    ])->assertNoContent();

    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) {
        return $message === 'client-error'
            && ! array_key_exists('storage', $context)
            && mb_strlen($context['message']) <= 500
            && ! str_contains($context['message'], 'super-secret');
    });
});

it('still refuses a stranger on the family websocket channel', function () {
    [$family] = sec001s2Family();
    $stranger = User::factory()->create();

    expect((new FamilyChannel)->join($stranger, $family->id))->toBeFalse();
});

it('does not create an account from a valid code without an invitation', function () {
    Notification::fake();
    session()->forget('invite_token');
    $this->post('/auth/code', ['email' => 'nobody-new@example.com'])->assertRedirect();
    $code = null;
    Notification::assertSentOnDemand(LoginCode::class, function ($n) use (&$code) {
        $code = $n->code;

        return true;
    });
    $this->post('/auth/code/verify', ['code' => $code])->assertSessionHasErrors('code');
    expect(User::where('email', 'nobody-new@example.com')->exists())->toBeFalse();
    $this->assertGuest();
});

it('rejects an expired invitation and does not reuse an emailed invite', function () {
    [$family, $admin] = sec001s2Family();
    $invite = FamilyInvitation::create([
        'family_id' => $family->id,
        'email' => 'guest@example.com',
        'role' => 'member',
        'token' => str_repeat('a', 48),
        'invited_by' => $admin->id,
        'expires_at' => now()->subMinute(),
    ]);

    $this->get('/invite/'.$invite->token)->assertRedirect(route('login'));

    $invite->update(['expires_at' => now()->addDay()]);
    $guest = User::factory()->create(['email' => 'guest@example.com']);
    actingAs($guest)->post('/invite/'.$invite->token)->assertRedirect(route('dashboard'));
    expect($family->members()->where('users.id', $guest->id)->exists())->toBeTrue()
        ->and(FamilyInvitation::where('token', $invite->token)->exists())->toBeFalse();
});

it('consumes a login code once and refuses a replay', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'ana@example.com']);
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);

    $this->post('/auth/code', ['email' => 'ana@example.com']);
    $code = null;
    Notification::assertSentOnDemand(LoginCode::class, function ($n) use (&$code) {
        $code = $n->code;

        return true;
    });
    $this->post('/auth/code/verify', ['code' => $code])->assertRedirect();
    $this->post('/logout');
    $this->post('/auth/code/verify', ['code' => $code])->assertSessionHasErrors('code');
    $this->assertGuest();
    expect(EmailCode::check('ana@example.com', $code))->toBeFalse();
});

it('does not let a stranger mutate another family contact, birthday or note folder', function () {
    [$familyA, $owner] = sec001s2Family();
    $registry = app(ModuleRegistry::class);
    foreach (['contacts', 'birthdays', 'notes'] as $module) {
        $registry->enable($module, $familyA->id);
    }
    CurrentFamily::set($familyA->id);
    $person = Person::create(['name' => 'A-Secret', 'created_by' => $owner->id, 'family_id' => $familyA->id]);
    $birthday = BirthdayDate::create([
        'family_id' => $familyA->id,
        'person_id' => $person->id,
        'month' => 1,
        'day' => 2,
    ]);
    $folder = Folder::create(['name' => 'A-Folder', 'color' => 'gray', 'created_by' => $owner->id, 'family_id' => $familyA->id]);

    $stranger = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $stranger->id]);
    $familyB->members()->attach($stranger, ['role' => 'admin']);
    foreach (['contacts', 'birthdays', 'notes'] as $module) {
        $registry->enable($module, $familyB->id);
    }

    actingAs($stranger)->withSession(['active_family_id' => $familyB->id])
        ->patch("/m/contacts/people/{$person->id}", ['name' => 'Stolen'])
        ->assertNotFound();
    actingAs($stranger)->withSession(['active_family_id' => $familyB->id])
        ->delete("/m/contacts/people/{$person->id}")
        ->assertNotFound();
    actingAs($stranger)->withSession(['active_family_id' => $familyB->id])
        ->patch("/m/birthdays/{$birthday->id}", ['birth_month' => 3, 'birth_day' => 4])
        ->assertNotFound();
    actingAs($stranger)->withSession(['active_family_id' => $familyB->id])
        ->patch("/m/notes/folders/{$folder->id}", ['name' => 'Stolen'])
        ->assertNotFound();

    expect($person->fresh()->name)->toBe('A-Secret')
        ->and($folder->fresh()->name)->toBe('A-Folder');
});

it('does not keep a revoked member on a leftover private share', function () {
    [$family, $owner] = sec001s2Family();
    app(ModuleRegistry::class)->enable('notes', $family->id);
    CurrentFamily::set($family->id);
    $member = User::factory()->create();
    $family->members()->attach($member, ['role' => 'member']);
    $note = Note::createFor($owner, ['title' => 'Private A']);
    $note->setVisibility('invited');
    $note->shares()->create(['user_id' => $member->id, 'role' => 'editor']);

    $familyB = Family::factory()->create(['owner_id' => $member->id]);
    $familyB->members()->attach($member, ['role' => 'admin']);
    app(ModuleRegistry::class)->enable('notes', $familyB->id);

    actingAs($owner)->withSession(['active_family_id' => $family->id])
        ->delete(route('family.members.destroy', $member->id))
        ->assertRedirect();

    actingAs($member)->withSession(['active_family_id' => $familyB->id])
        ->get("/m/notes/{$note->id}")
        ->assertNotFound();
});

it('rejects an SVG photo upload', function () {
    [$family, $user] = sec001s2Family();
    app(ModuleRegistry::class)->enable('recipes', $family->id);
    CurrentFamily::set($family->id);
    $recipe = Recipe::createFor($user, ['title' => 'Soup']);
    $svg = UploadedFile::fake()->create('x.svg', 20, 'image/svg+xml');

    actingAs($user)->withSession(['active_family_id' => $family->id])
        ->post("/m/recipes/{$recipe->id}/photo", ['photo' => $svg])
        ->assertSessionHasErrors('photo');
});

it('rejects a non-loopback http OAuth redirect URI', function () {
    mcpKeys();
    $this->postJson('/oauth/register', [
        'client_name' => 'Evil',
        'redirect_uris' => ['http://evil.example/cb'],
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
});

it('does not switch a signed-in real user into the demo via GET /demo', function () {
    config(['security.demo_enabled' => true]);
    test()->artisan('modules:migrate')->assertExitCode(0);
    $demoOwner = User::factory()->create();
    $demo = Family::factory()->create(['owner_id' => $demoOwner->id]);
    $demo->forceFill(['is_demo' => true])->save();
    $demo->members()->attach($demoOwner->id, ['role' => 'admin']);

    [$family, $user] = sec001s2Family();
    actingAs($user)->withSession(['active_family_id' => $family->id])
        ->get('/demo')
        ->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($user);
});

it('limits production password login to the configured reviewer addresses', function () {
    config([
        'security.password_login' => true,
        'security.password_login_emails' => ['demo@familywell.co'],
    ]);
    User::factory()->create(['email' => 'reviewer@example.com']);

    $this->post('/login/password', ['email' => 'reviewer@example.com', 'password' => 'password'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();
});

it('does not let a stranger read another family inventory item', function () {
    [$familyA] = sec001s2Family();
    app(ModuleRegistry::class)->enable('inventory', $familyA->id);
    $item = InventoryItem::create(['name' => 'A-Secret', 'quantity' => 1, 'family_id' => $familyA->id]);

    $stranger = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $stranger->id]);
    $familyB->members()->attach($stranger, ['role' => 'admin']);

    actingAs($stranger)->withSession(['active_family_id' => $familyB->id])
        ->get("/m/inventory/items/{$item->id}")
        ->assertNotFound();
});

it('keeps teens off the inventory websocket channel', function () {
    [$family, $admin] = sec001s2Family();
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    $teen = User::factory()->create();
    $family->members()->attach($teen, ['role' => 'teen']);

    expect((new InventoryChannel)->join($admin, $family->id))->toBeTrue()
        ->and((new InventoryChannel)->join($teen, $family->id))->toBeFalse();
});

it('accepts a valid CSRF token on a state-changing request', function () {
    app()->detectEnvironment(fn () => 'local');
    $this->from('/login')->get('/login')->assertOk();
    $this->post('/locale', [
        'locale' => 'en',
        '_token' => csrf_token(),
    ])->assertRedirect();
});
