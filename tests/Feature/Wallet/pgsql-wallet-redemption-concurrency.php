<?php

// Isolated PostgreSQL 16 wallet voucher concurrency. Throwaway database only.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Modules\Wallet\WalletCard;
use Modules\Wallet\WalletCardRedemption;
use Modules\Wallet\WalletRedemption;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$stateFile = sys_get_temp_dir().'/fw013-p3-wallet-concurrency.json';

function bootWallet(): array
{
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('modules:migrate');
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    CurrentFamily::set($family->id);
    app(ModuleRegistry::class)->enable('wallet', $family->id);
    $card = WalletCard::create([
        'owner_user_id' => $user->id,
        'created_by' => $user->id,
        'type' => 'custom',
        'kind' => 'voucher',
        'status' => 'active',
        'name' => 'Race card',
        'initial_value' => '10.00',
        'remaining_value' => '10.00',
        'currency' => 'PLN',
        'visibility' => 'private',
        'color' => 'slate',
    ]);

    return [$family, $user, $card];
}

if ($role === 'parent') {
    [$family, $user, $card] = bootWallet();
    file_put_contents($stateFile, json_encode([
        'family_id' => $family->id,
        'user_id' => $user->id,
        'card_id' => $card->id,
    ]));
    $a = proc_open([PHP_BINARY, __FILE__, 'a'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pa);
    $b = proc_open([PHP_BINARY, __FILE__, 'b'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pb);
    $outA = stream_get_contents($pa[1]).stream_get_contents($pa[2]);
    $outB = stream_get_contents($pb[1]).stream_get_contents($pb[2]);
    fclose($pa[1]);
    fclose($pa[2]);
    fclose($pb[1]);
    fclose($pb[2]);
    $ea = proc_close($a);
    $eb = proc_close($b);
    CurrentFamily::set($family->id);
    $fresh = WalletCard::query()->find($card->id);
    $remaining = (string) $fresh->remaining_value;
    $rows = WalletCardRedemption::query()->where('wallet_card_id', $card->id)->where('action', 'redeem')->count();
    $ok = bccomp($remaining, '0.00', 2) >= 0 && $rows === 1 && bccomp($remaining, '3.00', 2) === 0 && (($ea === 0) xor ($eb === 0));
    echo ($ok ? 'PASS' : 'FAIL')." remaining={$remaining} rows={$rows} exits={$ea}/{$eb}\n";
    if (trim($outA.$outB) !== '') {
        echo $outA.$outB;
    }
    exit($ok ? 0 : 1);
}

$state = json_decode((string) file_get_contents($stateFile), true);
CurrentFamily::set((int) $state['family_id']);
$user = User::query()->find($state['user_id']);
$card = WalletCard::query()->find($state['card_id']);
try {
    WalletRedemption::redeem($card, $user, [
        'idempotency_key' => 'race-'.$role,
        'amount' => '7.00',
    ]);
    echo "{$role} ok\n";
    exit(0);
} catch (Throwable $e) {
    echo "{$role} blocked ".$e->getMessage()."\n";
    exit(1);
}
