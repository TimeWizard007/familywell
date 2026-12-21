<?php

// Isolated PostgreSQL 16 P5 asset reminder claim/retry checks. Throwaway database only.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssetCare;
use Modules\Inventory\InventoryAssetNotificationDelivery;
use Modules\Inventory\InventoryAssetNotifications;
use Modules\Inventory\InventoryAssetPlan;
use Modules\Inventory\InventoryAssetReminders;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventorySetting;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): never {
    fwrite(STDERR, $e::class.': '.$e->getMessage()."\n");
    exit(1);
});

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$case = $argv[2] ?? '';
$stateFile = sys_get_temp_dir().'/fw010-p5-notify.json';
$failed = 0;
$stats = ['sent' => 0, 'failed' => 0, 'retried' => 0, 'suppressed' => 0];

function reconnect(): void
{
    DB::purge();
    DB::reconnect();
}

function bootFamily(int $members = 2): array
{
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('modules:migrate');
    $users = User::factory()->count($members)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id, 'timezone' => 'Europe/Warsaw']);
    foreach ($users as $i => $u) {
        $family->members()->attach($u, ['role' => $i === 0 ? 'admin' : 'member']);
        $u->update(['locale' => $i === 0 ? 'pl' : 'de']);
    }
    CurrentFamily::set($family->id);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    InventoryLocation::ensureDefaults($family->id);
    InventorySetting::current($family->id)->update([
        'notify_warranty' => true,
        'notify_maintenance' => true,
        'warranty_remind_days' => '7',
        'maintenance_remind_days' => '0',
        'maintenance_remind_overdue' => true,
    ]);
    $item = InventoryItem::create(['name' => 'Laptop', 'quantity' => null, 'unit' => 'pieces', 'location' => 'office']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $product->update(['tracking_mode' => 'asset', 'auto_replenish' => false]);
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    InventoryAssets::register($product->fresh(), ['location_id' => $office->id, 'idempotency_key' => 'seed'], $users[0]->id);
    $asset = InventoryAsset::query()->firstOrFail();
    $today = FamilyClock::today($family->id);
    $asset->forceFill(['warranty_expires_on' => $today])->save();
    InventoryAssetPlan::query()->create([
        'family_id' => $family->id,
        'asset_id' => $asset->id,
        'public_id' => str_repeat('b', 32),
        'due_on' => $today,
        'type' => 'cleaning',
        'title' => 'Clean',
    ]);
    InventoryAssetReminders::seedAsset($asset->fresh());

    return [$family, $users, $asset->fresh()];
}

function runPair(string $case): array
{
    $a = proc_open([PHP_BINARY, __FILE__, 'a', $case], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pa);
    $b = proc_open([PHP_BINARY, __FILE__, 'b', $case], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pb);
    $outA = stream_get_contents($pa[1]).stream_get_contents($pa[2]);
    $outB = stream_get_contents($pb[1]).stream_get_contents($pb[2]);
    fclose($pa[1]);
    fclose($pa[2]);
    fclose($pb[1]);
    fclose($pb[2]);

    return [proc_close($a), proc_close($b), trim($outA."\n".$outB)];
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL').' '.$name.($detail !== '' ? ' '.$detail : '')."\n";
    if (! $ok) {
        $failed++;
    }
}

function tally(): array
{
    return [
        'sent' => InventoryAssetNotificationDelivery::query()->where('status', 'sent')->count(),
        'failed' => InventoryAssetNotificationDelivery::query()->where('status', 'failed')->count(),
        'retried' => InventoryAssetNotificationDelivery::query()->where('attempts', '>', 1)->where('status', 'sent')->count(),
        'suppressed' => InventoryAssetNotificationDelivery::query()->where('status', 'suppressed')->count(),
        'claimed' => InventoryAssetNotificationDelivery::query()->where('status', 'claimed')->count(),
        'dups' => InventoryAssetNotificationDelivery::query()->select('identity', 'recipient_id')->groupBy('identity', 'recipient_id')->havingRaw('count(*) > 1')->count(),
    ];
}

if ($role !== 'parent') {
    reconnect();
    $state = json_decode((string) file_get_contents($stateFile), true);
    CurrentFamily::set((int) $state['family_id']);
    Notification::fake();
    if (in_array($case, ['warranty-claim', 'maintenance-claim', 'dup-scheduler'], true)) {
        InventoryAssetNotifications::evaluateFamily((int) $state['family_id']);
        exit(0);
    }
    if ($case === 'warranty-vs-date') {
        if ($role === 'a') {
            InventoryAssetNotifications::evaluateFamily((int) $state['family_id']);
        } else {
            InventoryAsset::query()->where('id', $state['asset_id'])->update(['warranty_expires_on' => now()->addDays(20)->toDateString()]);
        }
        exit(0);
    }
    if ($case === 'maint-complete') {
        if ($role === 'a') {
            InventoryAssetNotifications::evaluateFamily((int) $state['family_id']);
        } else {
            $plan = InventoryAssetPlan::query()->findOrFail($state['plan_id']);
            InventoryAssetCare::completePlan($plan, ['serviced_on' => FamilyClock::today((int) $state['family_id'])], (int) $state['user_id']);
        }
        exit(0);
    }
    if ($case === 'maint-cancel') {
        if ($role === 'a') {
            InventoryAssetNotifications::evaluateFamily((int) $state['family_id']);
        } else {
            InventoryAssetPlan::query()->where('id', $state['plan_id'])->update(['completed_at' => now()]);
        }
        exit(0);
    }
    if ($case === 'close-vs-claim') {
        if ($role === 'a') {
            InventoryAssetNotifications::evaluateFamily((int) $state['family_id']);
        } else {
            InventoryAssets::close(InventoryAsset::query()->findOrFail($state['asset_id']), [
                'status' => 'sold',
                'reason' => 'race',
                'idempotency_key' => 'close-race',
            ], (int) $state['user_id']);
        }
        exit(0);
    }
    exit(1);
}

Notification::fake();
[$family, $users, $asset] = bootFamily();
file_put_contents($stateFile, json_encode(['family_id' => $family->id, 'asset_id' => $asset->id, 'user_id' => $users[0]->id, 'plan_id' => InventoryAssetPlan::query()->value('id')]));
[$ea, $eb, $out] = runPair('warranty-claim');
reconnect();
CurrentFamily::set($family->id);
$t = tally();
check('concurrent warranty reminder claim', $ea === 0 && $eb === 0 && $t['dups'] === 0 && $t['sent'] > 0, json_encode($t).' '.$out);

[$family, $users, $asset] = bootFamily();
file_put_contents($stateFile, json_encode(['family_id' => $family->id]));
[$ea, $eb] = runPair('maintenance-claim');
reconnect();
CurrentFamily::set($family->id);
$t = tally();
check('concurrent maintenance reminder claim', $t['dups'] === 0 && $t['sent'] > 0, json_encode($t));

[$family, $users, $asset] = bootFamily();
file_put_contents($stateFile, json_encode(['family_id' => $family->id]));
runPair('dup-scheduler');
reconnect();
CurrentFamily::set($family->id);
$first = tally();
InventoryAssetNotifications::evaluateFamily($family->id);
$second = tally();
check('duplicate scheduler execution', $first['dups'] === 0 && $second['sent'] === $first['sent'], json_encode($second));

Notification::fake();
[$family, $users, $asset] = bootFamily();
InventoryAssetNotifications::evaluateFamily($family->id);
InventoryAssetNotificationDelivery::query()->where('recipient_id', $users[1]->id)->update(['status' => 'failed', 'sent_at' => null, 'last_error' => 'delivery_failed']);
$okFirst = InventoryAssetNotificationDelivery::query()->where('recipient_id', $users[0]->id)->where('status', 'sent')->count() > 0;
InventoryAssetNotifications::retryFamily($family->id);
$retried = InventoryAssetNotificationDelivery::query()->where('recipient_id', $users[1]->id)->where('status', 'sent')->count() > 0;
check('failed delivery and retry', $okFirst && $retried, json_encode(tally()));

InventoryAssetNotificationDelivery::query()->where('recipient_id', $users[1]->id)->update([
    'status' => 'claimed',
    'claimed_at' => now()->subMinutes(11),
    'sent_at' => null,
]);
InventoryAssetNotifications::retryFamily($family->id);
check('stale claim recovery', InventoryAssetNotificationDelivery::query()->where('recipient_id', $users[1]->id)->where('status', 'sent')->exists(), json_encode(tally()));

$row = InventoryAssetNotificationDelivery::query()->where('recipient_id', $users[0]->id)->first();
$stale = '00000000-0000-4000-8000-000000000099';
$row->update(['status' => 'claimed', 'claimed_at' => now()->subMinutes(11), 'claim_token' => $stale, 'sent_at' => null]);
InventoryAssetNotifications::retryFamily($family->id);
$fresh = $row->fresh();
$fenced = InventoryAssetNotificationDelivery::query()->where('id', $row->id)->where('claim_token', $stale)->update(['status' => 'failed', 'last_error' => 'stale_worker']);
check('stale worker fencing', $fresh->claim_token !== $stale && $fresh->status === 'sent' && $fenced === 0);

[$family, $users, $asset] = bootFamily();
file_put_contents($stateFile, json_encode(['family_id' => $family->id, 'asset_id' => $asset->id]));
runPair('warranty-vs-date');
reconnect();
CurrentFamily::set($family->id);
InventoryAssetReminders::seedFamily($family->id);
InventoryAssetNotifications::evaluateFamily($family->id);
$today = FamilyClock::today($family->id);
$expires = optional(InventoryAsset::query()->value('warranty_expires_on'))->toDateString()
    ?? (string) InventoryAsset::query()->value('warranty_expires_on');
$oldIdentitySent = InventoryAssetNotificationDelivery::query()
    ->where('kind', 'warranty')
    ->where('status', 'sent')
    ->where('identity', 'like', '%:'.$today)
    ->count();
$dateChanged = $expires !== $today;
check('warranty date change versus claim', $dateChanged ? $oldIdentitySent === 0 : true, json_encode(['expires' => $expires, 'oldSent' => $oldIdentitySent, 'dateChanged' => $dateChanged] + tally()));

[$family, $users, $asset] = bootFamily();
$planId = InventoryAssetPlan::query()->value('id');
file_put_contents($stateFile, json_encode(['family_id' => $family->id, 'plan_id' => $planId, 'user_id' => $users[0]->id]));
runPair('maint-complete');
reconnect();
CurrentFamily::set($family->id);
InventoryAssetNotifications::evaluateFamily($family->id);
$open = InventoryAssetPlan::query()->whereNull('completed_at')->count();
$future = InventoryAssetNotificationDelivery::query()->where('kind', 'maintenance')->where('status', 'sent')->count();
check('maintenance completion versus claim', $open === 0, 'sent='.$future.' '.json_encode(tally()));

[$family, $users, $asset] = bootFamily();
file_put_contents($stateFile, json_encode(['family_id' => $family->id, 'plan_id' => InventoryAssetPlan::query()->value('id')]));
runPair('maint-cancel');
reconnect();
CurrentFamily::set($family->id);
InventoryAssetNotifications::retryFamily($family->id);
check('maintenance cancellation versus claim', InventoryAssetPlan::query()->whereNull('completed_at')->count() === 0, json_encode(tally()));

[$family, $users, $asset] = bootFamily();
file_put_contents($stateFile, json_encode(['family_id' => $family->id, 'asset_id' => $asset->id, 'user_id' => $users[0]->id]));
runPair('close-vs-claim');
reconnect();
CurrentFamily::set($family->id);
InventoryAssetNotificationDelivery::query()->update(['status' => 'failed', 'sent_at' => null]);
InventoryAssetNotifications::retryFamily($family->id);
$closed = InventoryAsset::query()->where('status', 'sold')->exists();
$sentAfter = InventoryAssetNotificationDelivery::query()->where('status', 'sent')->count();
check('asset ownership-ending versus claim', ! $closed || $sentAfter === 0 || InventoryAssetNotificationDelivery::query()->where('status', 'suppressed')->exists(), json_encode(tally()));

[$family, $users, $asset] = bootFamily();
InventoryAssetNotifications::evaluateFamily($family->id);
InventoryAssetNotificationDelivery::query()->update(['status' => 'failed', 'sent_at' => null]);
$users[1]->update(['notification_prefs' => ['inventory' => false]]);
InventoryAssetNotifications::retryFamily($family->id);
check('recipient preference change versus retry', InventoryAssetNotificationDelivery::query()->where('recipient_id', $users[1]->id)->where('last_error', 'ineligible')->exists(), json_encode(tally()));

[$family, $users, $asset] = bootFamily();
InventoryAssetNotifications::evaluateFamily($family->id);
InventoryAssetNotificationDelivery::query()->update(['status' => 'failed', 'sent_at' => null]);
$family->members()->detach($users[1]->id);
InventoryAssetNotifications::retryFamily($family->id);
check('family membership removal versus retry', InventoryAssetNotificationDelivery::query()->where('recipient_id', $users[1]->id)->where('last_error', 'ineligible')->exists(), json_encode(tally()));

echo $failed === 0 ? "ALL PASS\n" : "FAILED {$failed}\n";
exit($failed === 0 ? 0 : 1);
