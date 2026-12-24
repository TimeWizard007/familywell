<?php

use App\Broadcasting\FamilyChannel;
use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use League\CommonMark\CommonMarkConverter;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use Modules\Calendar\IcsFetcher;
use Modules\Inventory\InventoryItem;

use function Pest\Laravel\actingAs;

// Isolated SEC-001 S1 regressions. Synthetic fixtures only. No production targets.

function sec001Family(array $modules = ['inventory']): array
{
    $users = User::factory()->count(1)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id]);
    $family->members()->attach($users[0], ['role' => 'admin']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    foreach ($modules as $module) {
        app(ModuleRegistry::class)->enable($module, $family->id);
    }

    return [$family, $users];
}

it('keeps registration invite-only after the dependency upgrade', function () {
    $this->get('/register')->assertRedirect(route('login'));
    $this->post('/register', [
        'name' => 'No Invite',
        'email' => 'sec001-no-invite@example.com',
        'password' => 'password-password',
        'password_confirmation' => 'password-password',
    ]);
    expect(User::where('email', 'sec001-no-invite@example.com')->exists())->toBeFalse();
    $this->assertGuest();
});

it('rejects a tampered signed verification URL', function () {
    $user = User::factory()->unverified()->create();
    $url = URL::temporarySignedRoute(
        'verification.verify',
        now()->addMinutes(60),
        ['id' => $user->id, 'hash' => sha1($user->email)]
    );
    $tampered = preg_replace('/signature=[0-9a-f]+/', 'signature='.str_repeat('0', 64), $url);

    actingAs($user)->get($tampered)->assertForbidden();
    expect($user->fresh()->hasVerifiedEmail())->toBeFalse();
});

it('does not let another family read or mutate inventory after the upgrade', function () {
    [$familyA, $usersA] = sec001Family();
    $userB = User::factory()->create();
    $familyB = Family::factory()->create(['owner_id' => $userB->id]);
    $familyB->members()->attach($userB, ['role' => 'admin']);
    CurrentFamily::set($familyB->id);
    app(ModuleRegistry::class)->enable('inventory', $familyB->id);
    $itemB = InventoryItem::create(['name' => 'B-Secret', 'quantity' => 3, 'family_id' => $familyB->id]);

    session(['active_family_id' => $familyA->id]);
    CurrentFamily::set($familyA->id);

    actingAs($usersA[0])->get("/m/inventory/items/{$itemB->id}")->assertNotFound();
    actingAs($usersA[0])->post("/m/inventory/items/{$itemB->id}/adjust", ['quantity' => 0])->assertNotFound();
    expect(InventoryItem::withoutGlobalScopes()->find($itemB->id)->authoritativeQuantity())->toBe('3');
});

it('rejects a guest session and a forged bearer token on MCP', function () {
    mcpKeys();
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertUnauthorized();
    $this->withHeaders(['Authorization' => 'Bearer forged.token.value', 'Accept' => 'application/json'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
        ->assertUnauthorized();
});

it('keeps calendar import SSRF blocks for loopback, metadata and private DNS answers', function (string $url, ?array $ips) {
    if ($ips !== null) {
        IcsFetcher::$resolveUsing = fn () => $ips;
    }
    Http::fake();
    expect(fn () => IcsFetcher::get($url))->toThrow(RuntimeException::class, 'blocked');
    Http::assertNothingSent();
})->with([
    'loopback' => ['http://127.0.0.1/cal.ics', null],
    'metadata' => ['http://169.254.169.254/latest/meta-data', null],
    'private dns' => ['https://cal.example.com/x.ics', ['10.0.0.5']],
]);

it('refuses a non-member on the private family websocket channel', function () {
    [$family] = sec001Family([]);
    $stranger = User::factory()->create();

    expect((new FamilyChannel)->join($stranger, $family->id))->toBeFalse();
});

it('escapes raw HTML in CommonMark output used by the markdown stack', function () {
    $html = (new CommonMarkConverter([
        'html_input' => 'escape',
        'allow_unsafe_links' => false,
    ]))->convert('<script>alert(1)</script> [xss](javascript:alert(1))')->getContent();

    expect($html)->not->toContain('<script>')
        ->and($html)->toContain('&lt;script&gt;')
        ->and($html)->not->toContain('href="javascript:')
        ->and($html)->not->toContain("href='javascript:");
});

it('installs Axios 1.22.0 for the verified npm advisories', function () {
    $lock = json_decode((string) file_get_contents(base_path('package-lock.json')), true);
    $installed = json_decode((string) file_get_contents(base_path('node_modules/axios/package.json')), true);

    expect($lock['packages']['node_modules/axios']['version'] ?? null)->toBe('1.22.0')
        ->and($installed['version'] ?? null)->toBe('1.22.0')
        ->and(version_compare((string) ($installed['version'] ?? '0'), '1.22.0', '>='))->toBeTrue();
});

it('installs a CommonMark release that includes the 2.11.1 denial-of-service fix', function () {
    $installed = json_decode((string) file_get_contents(base_path('vendor/composer/installed.json')), true);
    $packages = $installed['packages'] ?? $installed;
    $version = null;
    foreach ($packages as $package) {
        if (($package['name'] ?? null) === 'league/commonmark') {
            $version = $package['version'] ?? null;
            break;
        }
    }

    expect($version)->not->toBeNull()
        ->and(version_compare((string) $version, '2.11.1', '>='))->toBeTrue();
});

it('keeps GitHub-flavored CommonMark rendering compatible', function () {
    $html = (new GithubFlavoredMarkdownConverter([
        'html_input' => 'strip',
        'allow_unsafe_links' => false,
    ]))->convert("# Title\n\n| a | b |\n| --- | --- |\n| 1 | 2 |\n\n~~gone~~")->getContent();

    expect($html)->toContain('<h1>Title</h1>')
        ->and($html)->toContain('<table>')
        ->and($html)->toContain('<del>gone</del>');
});

it('rejects unsafe CommonMark link schemes', function () {
    $html = (new GithubFlavoredMarkdownConverter([
        'html_input' => 'strip',
        'allow_unsafe_links' => false,
    ]))->convert('[xss](javascript:alert(1)) [data](data:text/html,hi)')->getContent();

    expect($html)->not->toContain('href="javascript:')
        ->and($html)->not->toContain('href="data:');
});

it('bounds crafted multi-table Markdown memory use on the patched converter', function () {
    $converter = new GithubFlavoredMarkdownConverter([
        'html_input' => 'strip',
        'allow_unsafe_links' => false,
        'max_nesting_level' => 100,
        'max_delimiters_per_line' => 1000,
    ]);
    $table = str_repeat('|a', 71)."|\n".str_repeat('|-', 71)."|\n".str_repeat("a\n", 141)."\n";
    $before = memory_get_peak_usage(true);
    $html = $converter->convert(str_repeat($table, 56))->getContent();
    $peak = memory_get_peak_usage(true);

    expect($html)->not->toBe('')
        ->and($peak - $before)->toBeLessThan(96 * 1024 * 1024)
        ->and(strlen($html))->toBeLessThan(2_000_000);
});

it('rejects a malformed multipart body without a server error', function () {
    $response = $this->call(
        'POST',
        '/login',
        [],
        [],
        [],
        [
            'CONTENT_TYPE' => 'multipart/form-data; boundary=sec001',
            'HTTP_ACCEPT' => 'text/html',
        ],
        "--sec001\r\nContent-Disposition: form-data; name=\"email\"\r\n\r\nincomplete"
    );

    expect($response->status())->toBeLessThan(500);
});

it('binds JSON-path query values instead of interpolating them', function () {
    $payload = "x' OR 1=1 --";
    $sql = DB::table('users')->where('email', $payload)->toSql();

    expect($sql)->toContain('?')
        ->and($sql)->not->toContain($payload);
});

it('requires authentication before private inventory pages', function () {
    $this->get('/m/inventory')->assertRedirect(route('login'));
});
