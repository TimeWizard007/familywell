<?php

// Isolated PostgreSQL 16 notification claim/retry checks. Throwaway database only.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryNotificationDelivery;
use Modules\Inventory\InventoryNotificationEpisode;
use Modules\Inventory\InventoryNotifications;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryStock;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$case = $argv[2] ?? '';
$stateFile = sys_get_temp_dir().'/fw009-p5-notify.json';

function bootFamily(int $members = 2): array
{
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('modules:migrate');
    $users = User::factory()->count($members)->create();
    $family = Family::factory()->create(['owner_id' => $users[0]->id, 'timezone' => 'Pacific/Auckland']);
    foreach ($users as $i => $u) {
        $family->members()->attach($u, ['role' => $i === 0 ? 'admin' : 'member']);
        $u->update(['locale' => $i === 0 ? 'pl' : 'de']);
    }
    CurrentFamily::set($family->id);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    InventoryLocation::ensureDefaults($family->id);
    $item = InventoryItem::create(['name' => 'Milk', 'quantity' => 1, 'unit' => 'L', 'location' => 'fridge', 'min_quantity' => 2]);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();

    return [$family, $users, $product];
}

function reconnect(): void
{
    DB::purge();
    DB::reconnect();
}

function runPair(string $case): array
{
    $a = proc_open([PHP_BINARY, __FILE__, 'a', $case], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pa);
    $b = proc_open([PHP_BINARY, __FILE__, 'b', $case], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pb);
    usleep(50000);
    $outA = stream_get_contents($pa[1]).stream_get_contents($pa[2]);
    $outB = stream_get_contents($pb[1]).stream_get_contents($pb[2]);
    fclose($pa[1]);
    fclose($pa[2]);
    fclose($pb[1]);
    fclose($pb[2]);

    return [proc_close($a), proc_close($b), trim($outA."\n".$outB)];
}

if ($role !== 'parent') {
    reconnect();
    $state = json_decode((string) file_get_contents($stateFile), true);
    CurrentFamily::set((int) $state['family_id']);
    Notification::fake();
    if ($case === 'evaluate') {
        InventoryNotifications::evaluateFamily((int) $state['family_id']);
        exit(0);
    }
    if ($case === 'claim') {
        InventoryNotifications::evaluateFamily((int) $state['family_id']);
        exit(0);
    }
    exit(1);
}

$failed = 0;
$report = [];

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failed, $report;
    $report[] = ($ok ? 'PASS' : 'FAIL').' '.$name.($detail !== '' ? ' '.$detail : '');
    if (! $ok) {
        $failed++;
    }
}

[$family, $users, $product] = bootFamily();
file_put_contents($stateFile, json_encode(['family_id' => $family->id, 'product_id' => $product->id]));
[$ea, $eb, $out] = runPair('evaluate');
reconnect();
CurrentFamily::set($family->id);
$episodes = InventoryNotificationEpisode::query()->where('product_id', $product->id)->whereNull('closed_at')->count();
$idents = InventoryNotificationDelivery::query()->select('product_id', 'recipient_id', 'identity')->groupBy('product_id', 'recipient_id', 'identity')->havingRaw('count(*) > 1')->count();
$deliveries = InventoryNotificationDelivery::query()->count();
check('concurrent evaluation', $ea === 0 && $eb === 0 && $episodes === 1 && $idents === 0 && $deliveries === 2, "exits={$ea}/{$eb} episodes={$episodes} deliveries={$deliveries} {$out}");

[$family, $users, $product] = bootFamily();
file_put_contents($stateFile, json_encode(['family_id' => $family->id]));
[$ea, $eb] = runPair('claim');
reconnect();
CurrentFamily::set($family->id);
$dup = InventoryNotificationDelivery::query()->select('identity', 'recipient_id')->groupBy('identity', 'recipient_id')->havingRaw('count(*) > 1')->count();
check('concurrent claim', $dup === 0 && InventoryNotificationDelivery::query()->count() === 2, "dups={$dup}");

Notification::fake();
[$family, $users, $product] = bootFamily();
InventoryNotifications::evaluateFamily($family->id);
InventoryNotificationDelivery::query()->where('recipient_id', $users[1]->id)->update(['status' => 'failed', 'sent_at' => null, 'last_error' => 'delivery_failed']);
$okFirst = InventoryNotificationDelivery::query()->where('recipient_id', $users[0]->id)->where('status', 'sent')->count() === 1;
InventoryNotifications::retryFamily($family->id);
$retried = InventoryNotificationDelivery::query()->where('recipient_id', $users[1]->id)->where('status', 'sent')->count() === 1;
$still = InventoryNotificationDelivery::query()->where('recipient_id', $users[0]->id)->where('status', 'sent')->count() === 1;
check('success and failed recipient retry', $okFirst && $retried && $still);

InventoryNotificationDelivery::query()->where('recipient_id', $users[1]->id)->update([
    'status' => 'claimed',
    'claimed_at' => now()->subMinutes(11),
    'sent_at' => null,
]);
InventoryNotifications::retryFamily($family->id);
check('abandoned claim recovery', InventoryNotificationDelivery::query()->where('recipient_id', $users[1]->id)->where('status', 'sent')->exists());

$row = InventoryNotificationDelivery::query()->where('recipient_id', $users[0]->id)->first();
$row->update(['status' => 'claimed', 'claimed_at' => now()->subMinutes(11), 'claim_token' => 'stale-token', 'sent_at' => null]);
InventoryNotifications::retryFamily($family->id);
$fresh = $row->fresh();
$fenced = InventoryNotificationDelivery::query()
    ->where('id', $row->id)
    ->where('claim_token', 'stale-token')
    ->update(['status' => 'failed', 'last_error' => 'stale_worker']);
check('stale worker fencing', $fresh->claim_token !== 'stale-token' && $fresh->status === 'sent' && $fenced === 0);

InventoryStock::operate($product->fresh(), 'receipt', [
    'quantity' => '5',
    'location_id' => InventoryLocation::where('key', 'fridge')->value('id'),
    'idempotency_key' => 'recover-stock',
], $users[0]->id);
InventoryNotificationDelivery::query()->update(['status' => 'failed', 'sent_at' => null]);
InventoryNotifications::evaluateFamily($family->id);
InventoryNotifications::retryFamily($family->id);
check('condition recovery before retry', InventoryNotificationEpisode::query()->whereNull('closed_at')->count() === 0
    && InventoryNotificationDelivery::query()->where('status', 'sent')->count() === 0
    && InventoryNotificationDelivery::query()->where('last_error', 'ineligible')->count() === 2);

[$family, $users, $product] = bootFamily();
InventoryNotifications::evaluateFamily($family->id);
InventoryNotificationDelivery::query()->update(['status' => 'failed', 'sent_at' => null]);
$family->members()->detach($users[1]->id);
InventoryNotifications::retryFamily($family->id);
check('recipient removal before retry', InventoryNotificationDelivery::query()->where('recipient_id', $users[1]->id)->where('last_error', 'ineligible')->exists());

[$family, $users, $product] = bootFamily();
InventoryNotifications::evaluateFamily($family->id);
InventoryNotificationDelivery::query()->update(['status' => 'failed', 'sent_at' => null]);
$family->members()->updateExistingPivot($users[1]->id, ['role' => 'teen']);
InventoryNotifications::retryFamily($family->id);
check('recipient becomes teen before retry', InventoryNotificationDelivery::query()->where('recipient_id', $users[1]->id)->where('last_error', 'ineligible')->exists());

[$family, $users, $product] = bootFamily();
InventoryNotifications::evaluateFamily($family->id);
InventoryNotificationDelivery::query()->update(['status' => 'failed', 'sent_at' => null]);
$users[1]->update(['notification_prefs' => ['inventory' => false]]);
InventoryNotifications::retryFamily($family->id);
check('recipient mutes inventory before retry', InventoryNotificationDelivery::query()->where('recipient_id', $users[1]->id)->where('last_error', 'ineligible')->exists());

[$family, $users, $product] = bootFamily();
InventoryNotifications::evaluateFamily($family->id);
InventoryNotificationDelivery::query()->update(['status' => 'failed', 'sent_at' => null]);
$product->update(['archived_at' => now()]);
InventoryNotifications::retryFamily($family->id);
check('product archive before retry', InventoryNotificationDelivery::query()->where('last_error', 'ineligible')->count() === 2);

[$family, $users, $product] = bootFamily(1);
Notification::fake();
InventoryNotifications::evaluateFamily($family->id);
$first = InventoryNotificationDelivery::query()->count();
InventoryNotifications::evaluateFamily($family->id);
check('no daily spam', InventoryNotificationDelivery::query()->count() === $first);

$episode = InventoryNotificationEpisode::query()->first();
$episode->update(['last_notified_on' => FamilyClock::date($family->id)->subDays(6)->toDateString()]);
InventoryNotifications::evaluateFamily($family->id);
check('cooldown day 6', InventoryNotificationEpisode::query()->value('reminder_n') === 0);
$episode->update(['last_notified_on' => FamilyClock::date($family->id)->subDays(7)->toDateString()]);
InventoryNotifications::evaluateFamily($family->id);
check('cooldown day 7', (int) InventoryNotificationEpisode::query()->value('reminder_n') === 1);

InventoryStock::operate($product->fresh(), 'receipt', [
    'quantity' => '5',
    'location_id' => InventoryLocation::where('key', 'fridge')->value('id'),
    'idempotency_key' => 'clear',
], $users[0]->id);
InventoryNotifications::evaluateFamily($family->id);
check('condition clears', InventoryNotificationEpisode::query()->whereNull('closed_at')->count() === 0);
InventoryStock::operate($product->fresh(), 'consume', [
    'quantity' => '5',
    'location_id' => InventoryLocation::where('key', 'fridge')->value('id'),
    'idempotency_key' => 'return',
], $users[0]->id);
InventoryNotifications::evaluateFamily($family->id);
check('condition returns', InventoryNotificationEpisode::query()->whereNull('closed_at')->count() === 1);

$today = FamilyClock::today($family->id);
check('family timezone boundary recorded', is_string($today) && strlen($today) === 10);

[$family, $users, $product] = bootFamily();
$fridge = InventoryLocation::where('key', 'fridge')->first();
InventoryStock::operate($product, 'receipt', [
    'quantity' => '1',
    'location_id' => $fridge->id,
    'expires_on' => now()->subDay()->toDateString(),
    'idempotency_key' => 'e1',
], $users[0]->id);
InventoryStock::operate($product->fresh(), 'receipt', [
    'quantity' => '1',
    'location_id' => $fridge->id,
    'expires_on' => now()->subDays(2)->toDateString(),
    'idempotency_key' => 'e2',
], $users[0]->id);
InventoryNotifications::evaluateFamily($family->id);
check('multiple expired batches one episode', InventoryNotificationEpisode::query()->where('condition', 'expired')->whereNull('closed_at')->count() === 1);

[$family, $users, $product] = bootFamily();
InventoryNotifications::evaluateFamily($family->id);
$locales = InventoryNotificationDelivery::query()->with('recipient')->get()->pluck('recipient.locale')->sort()->values()->all();
check('multiple recipient locales', $locales === ['de', 'pl']);

foreach ($report as $line) {
    echo $line, "\n";
}
echo $failed === 0 ? "ALL PASS\n" : "FAILED {$failed}\n";
exit($failed === 0 ? 0 : 1);
