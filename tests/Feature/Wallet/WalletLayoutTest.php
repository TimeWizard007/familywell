<?php

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Facades\DB;
use Modules\Wallet\WalletUi;

use function Pest\Laravel\actingAs;

function walletLayoutFamily(): array
{
    test()->withoutVite();
    $users = User::factory()->count(4)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id]);
    $family->members()->attach($users[0], ['role' => 'admin']);
    $family->members()->attach($users[1], ['role' => 'member']);
    $family->members()->attach($users[2], ['role' => 'admin']);
    $family->members()->attach($users[3], ['role' => 'teen']);
    session(['active_family_id' => $family->id]);
    CurrentFamily::set($family->id);
    test()->artisan('modules:migrate')->assertExitCode(0);
    app(ModuleRegistry::class)->enable('wallet', $family->id);

    return [$family, $users];
}

it('defaults wallet overview to tiles and stores the layout per user', function () {
    [, $users] = walletLayoutFamily();
    actingAs($users[0])->get('/m/wallet')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('wallet/index')->where('walletUi.display', 'tile'));

    actingAs($users[0])->patch('/m/wallet/appearance', ['display' => 'list'])->assertRedirect();
    expect(WalletUi::forUser($users[0]->fresh())['display'])->toBe('list')
        ->and($users[1]->fresh()->wallet_ui)->toBeNull()
        ->and(WalletUi::forUser($users[1]->fresh())['display'])->toBe('tile');

    actingAs($users[0]->fresh())->get('/m/wallet')
        ->assertInertia(fn ($page) => $page->where('walletUi.display', 'list')->has('cards'));

    actingAs($users[1])->patch('/m/wallet/appearance', ['display' => 'list'])->assertRedirect();
    actingAs($users[0])->patch('/m/wallet/appearance', ['display' => 'tile'])->assertRedirect();
    expect(WalletUi::forUser($users[0]->fresh())['display'])->toBe('tile')
        ->and(WalletUi::forUser($users[1]->fresh())['display'])->toBe('list');
});

it('rejects an unknown wallet layout and ignores another user', function () {
    [, $users] = walletLayoutFamily();
    actingAs($users[0])->patch('/m/wallet/appearance', ['display' => 'gallery'])->assertSessionHasErrors('display');
    actingAs($users[0])->patch('/m/wallet/appearance', [])->assertSessionHasErrors('wallet_ui');

    auth()->logout();
    $this->patch('/m/wallet/appearance', ['display' => 'list'])->assertRedirect('/login');
    expect(User::query()->find($users[0]->id)->wallet_ui)->toBeNull();
});

it('lets a teen keep their own wallet layout without seeing private cards', function () {
    [, $users] = walletLayoutFamily();
    actingAs($users[1])->post('/m/wallet', [
        'name' => 'Member private',
        'type' => 'loyalty',
        'card_number' => 'LIB-204418',
        'code_payload' => 'LIB-204418',
    ])->assertRedirect();
    actingAs($users[3])->patch('/m/wallet/appearance', ['display' => 'list'])->assertRedirect();

    actingAs($users[3]->fresh())->get('/m/wallet')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('walletUi.display', 'list')->has('cards', 0));
    expect(WalletUi::forUser($users[0]->fresh())['display'])->toBe('tile');
});

it('adds the wallet_ui column without rewriting existing users', function () {
    expect(DB::getSchemaBuilder()->hasColumn('users', 'wallet_ui'))->toBeTrue();
    $user = User::factory()->create();
    expect($user->fresh()->wallet_ui)->toBeNull()
        ->and(WalletUi::forUser($user)['display'])->toBe('tile');
});
