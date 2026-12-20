<?php

// Isolated PostgreSQL 16 stock-engine concurrency checks. Throwaway database only.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLedger;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryReplenishment;
use Modules\Inventory\InventoryStock;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$case = $argv[2] ?? '';
$stateFile = sys_get_temp_dir().'/fw009-p2-concurrency.json';

function bootFamily(): array
{
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('modules:migrate');
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    CurrentFamily::set($family->id);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    app(ModuleRegistry::class)->enable('shopping', $family->id);
    InventoryLocation::ensureDefaults($family->id);

    return [$family, $user];
}

function reconnect(): void
{
    DB::purge();
    DB::reconnect();
}

function spawn(string $case, string $role): int
{
    $cmd = [PHP_BINARY, __FILE__, $role, $case];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($proc)) {
        return 1;
    }
    stream_set_timeout($pipes[1], 20);
    stream_set_timeout($pipes[2], 20);
    $out = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if (trim($out) !== '') {
        echo $out;
    }

    return $code;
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

if ($role !== 'parent') {
    $state = json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR);
    CurrentFamily::set($state['family_id']);
    reconnect();
    $product = InventoryProduct::query()->findOrFail($state['product_id']);
    $userId = (int) $state['user_id'];
    try {
        match ($case) {
            'receipt-missing' => InventoryStock::operate($product, 'receipt', [
                'quantity' => '1',
                'location_id' => $state['pantry_id'],
                'idempotency_key' => 'rcpt-'.$role,
            ], $userId),
            'undated' => InventoryStock::operate($product, 'receipt', [
                'quantity' => '1',
                'location_id' => $role === 'a' ? $state['fridge_id'] : $state['pantry_id'],
                'idempotency_key' => 'undated-'.$role,
            ], $userId),
            'final-unit' => InventoryStock::operate($product, 'consume', [
                'quantity' => '1',
                'location_id' => $state['fridge_id'],
                'idempotency_key' => 'final-'.$role,
            ], $userId),
            'receipt-vs-consume' => $role === 'a'
                ? InventoryStock::operate($product, 'receipt', [
                    'quantity' => '1',
                    'location_id' => $state['fridge_id'],
                    'idempotency_key' => 'rvc-r',
                ], $userId)
                : InventoryStock::operate($product, 'consume', [
                    'quantity' => '1',
                    'location_id' => $state['fridge_id'],
                    'idempotency_key' => 'rvc-c',
                ], $userId),
            'transfer-same-source' => InventoryStock::operate($product, 'transfer', [
                'quantity' => '1',
                'from_location_id' => $state['fridge_id'],
                'to_location_id' => $role === 'a' ? $state['pantry_id'] : $state['kitchen_id'],
                'batch_id' => $state['batch_id'],
                'idempotency_key' => 'tss-'.$role,
            ], $userId),
            'transfer-opposite' => $role === 'a'
                ? InventoryStock::operate($product, 'transfer', [
                    'quantity' => '1',
                    'from_location_id' => $state['fridge_id'],
                    'to_location_id' => $state['pantry_id'],
                    'batch_id' => $state['batch_id'],
                    'idempotency_key' => 'opp-a',
                ], $userId)
                : InventoryStock::operate($product, 'transfer', [
                    'quantity' => '1',
                    'from_location_id' => $state['pantry_id'],
                    'to_location_id' => $state['fridge_id'],
                    'batch_id' => $state['batch_id'],
                    'idempotency_key' => 'opp-b',
                ], $userId),
            'idem-same' => InventoryStock::operate($product, 'receipt', [
                'quantity' => '1',
                'location_id' => $state['fridge_id'],
                'idempotency_key' => 'dup-key',
            ], $userId),
            'idem-diff' => InventoryStock::operate($product, 'receipt', [
                'quantity' => $role === 'a' ? '1' : '2',
                'location_id' => $state['fridge_id'],
                'idempotency_key' => 'diff-key',
            ], $userId),
            'reverse-vs-consume' => $role === 'a'
                ? InventoryStock::operate($product, 'reverse', [
                    'movement_id' => $state['receipt_id'],
                    'idempotency_key' => 'rev-a',
                ], $userId)
                : InventoryStock::operate($product, 'consume', [
                    'quantity' => '1',
                    'location_id' => $state['fridge_id'],
                    'idempotency_key' => 'rev-c',
                ], $userId),
            'archive-vs-receipt' => $role === 'a'
                ? tap($product, fn ($p) => $p->update(['archived_at' => now()]))
                : InventoryStock::operate($product, 'receipt', [
                    'quantity' => '1',
                    'location_id' => $state['fridge_id'],
                    'idempotency_key' => 'arch-r',
                ], $userId),
            'location-archive-vs-transfer' => $role === 'a'
                ? DB::transaction(function () use ($state) {
                    $loc = InventoryLocation::query()->where('id', $state['pantry_id'])->lockForUpdate()->first();
                    $has = DB::table('inventory_balances')->where('location_id', $loc->id)->where('quantity', '>', 0)->exists();
                    if (! $has) {
                        $loc->update(['archived_at' => now()]);
                    }
                })
                : InventoryStock::operate($product, 'transfer', [
                    'quantity' => '1',
                    'from_location_id' => $state['fridge_id'],
                    'to_location_id' => $state['pantry_id'],
                    'batch_id' => $state['batch_id'],
                    'idempotency_key' => 'loc-t',
                ], $userId),
            'buy-vs-adjust' => $role === 'a'
                ? app(InventoryReplenishment::class)->onShoppingItemBought(ShoppingItem::query()->findOrFail($state['shopping_id']))
                : InventoryItem::query()->findOrFail($state['item_id'])->setQuantity('3', $userId),
            default => throw new RuntimeException('unknown case'),
        };
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, $role.' '.$case.' '.$e::class.' '.$e->getMessage()."\n");
        exit(3);
    }
}

$failed = false;
function check(bool $ok, string $label, string $detail = ''): void
{
    global $failed;
    echo ($ok ? 'PASS ' : 'FAIL ').$label.($detail !== '' ? ' '.$detail : '')."\n";
    if (! $ok) {
        $failed = true;
    }
}

function seedCase(string $case): array
{
    [$family, $user] = bootFamily();
    $fridge = InventoryLocation::where('key', 'fridge')->firstOrFail();
    $pantry = InventoryLocation::where('key', 'pantry')->firstOrFail();
    $kitchen = InventoryLocation::where('key', 'kitchen')->firstOrFail();
    $qty = match ($case) {
        'receipt-missing', 'undated' => 0,
        'final-unit', 'transfer-same-source' => 1,
        'transfer-opposite' => 2,
        default => 2,
    };
    $item = InventoryItem::create(['name' => 'Milk', 'quantity' => $qty, 'unit' => 'bottles', 'location' => 'fridge', 'min_quantity' => 1, 'target_quantity' => 6]);
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    if (in_array($case, ['receipt-missing', 'undated'], true)) {
        DB::table('inventory_balances')->where('product_id', $product->id)->delete();
        InventoryLedger::wipe(function () use ($product) {
            DB::table('inventory_movement_lines')->where('product_id', $product->id)->delete();
            DB::table('inventory_movements')->where('product_id', $product->id)->delete();
        });
        if ($case === 'undated') {
            DB::table('inventory_batches')->where('product_id', $product->id)->delete();
        }
        $product->forceFill(['stock_state' => 'counted'])->save();
    }
    $batchId = (int) DB::table('inventory_batches')->where('product_id', $product->id)->where('kind', 'undated')->value('id');
    if ($case === 'transfer-opposite') {
        InventoryStock::operate($product, 'transfer', [
            'quantity' => '1',
            'from_location_id' => $fridge->id,
            'to_location_id' => $pantry->id,
            'batch_id' => $batchId,
            'idempotency_key' => 'seed-opp',
        ], $user->id);
    }
    $receiptId = null;
    if ($case === 'reverse-vs-consume') {
        $result = InventoryStock::operate($product->fresh(), 'receipt', [
            'quantity' => '1',
            'location_id' => $fridge->id,
            'idempotency_key' => 'seed-rev',
        ], $user->id);
        $receiptId = $result['movementId'];
    }
    $shoppingId = null;
    if ($case === 'buy-vs-adjust') {
        $list = ShoppingList::create(['name' => 'Weekly', 'created_by' => $user->id]);
        $shop = ShoppingItem::create(['shopping_list_id' => $list->id, 'name' => 'Milk', 'created_by' => $user->id]);
        $item->forceFill(['shopping_item_id' => $shop->id])->save();
        $shoppingId = $shop->id;
    }
    $state = [
        'family_id' => $family->id,
        'user_id' => $user->id,
        'product_id' => $product->id,
        'item_id' => $item->id,
        'fridge_id' => $fridge->id,
        'pantry_id' => $pantry->id,
        'kitchen_id' => $kitchen->id,
        'batch_id' => $batchId,
        'receipt_id' => $receiptId,
        'shopping_id' => $shoppingId,
    ];
    file_put_contents($GLOBALS['stateFile'], json_encode($state));

    return $state;
}

function snapshot(int $productId): array
{
    $balances = DB::table('inventory_balances')->where('product_id', $productId)->get();
    $neg = $balances->contains(fn ($b) => bccomp((string) $b->quantity, '0', 6) < 0);
    $dupBal = DB::table('inventory_balances')->select('product_id', 'location_id', 'batch_id', DB::raw('count(*) as c'))
        ->where('product_id', $productId)->groupBy('product_id', 'location_id', 'batch_id')->havingRaw('count(*) > 1')->count();
    $undated = DB::table('inventory_batches')->where('product_id', $productId)->where('kind', 'undated')->count();
    $sum = '0';
    foreach ($balances as $b) {
        $sum = bcadd($sum, (string) $b->quantity, 6);
    }
    $product = InventoryProduct::query()->findOrFail($productId);
    $recon = InventoryStock::reconstruct($product);

    return compact('neg', 'dupBal', 'undated', 'sum', 'recon');
}

$cases = [
    'receipt-missing' => 'two concurrent receipts into a previously nonexistent balance',
    'undated' => 'concurrent creation of the undated batch',
    'final-unit' => 'two consumes competing for the final available unit',
    'receipt-vs-consume' => 'receipt versus consumption',
    'transfer-same-source' => 'two transfers competing for the same source balance',
    'transfer-opposite' => 'transfers in opposite directions',
    'idem-same' => 'concurrent duplicate idempotency keys',
    'idem-diff' => 'same idempotency key with different payloads',
    'reverse-vs-consume' => 'reversal versus consumption',
    'archive-vs-receipt' => 'product archive versus receipt',
    'location-archive-vs-transfer' => 'location archive versus transfer',
    'buy-vs-adjust' => 'linked-shopping purchase versus manual stock adjustment',
];

foreach ($cases as $case => $label) {
    $state = seedCase($case);
    [$ea, $eb, $out] = runPair($case);
    $snap = snapshot((int) $state['product_id']);
    $ok = ! $snap['neg'] && $snap['dupBal'] === 0 && $snap['undated'] <= 1 && $snap['recon']['match'];
    $detail = 'exits='.$ea.'/'.$eb.' onHand='.rtrim(rtrim($snap['sum'], '0'), '.').' undated='.$snap['undated'];
    if ($case === 'final-unit' || $case === 'transfer-same-source') {
        $ok = $ok && bccomp($snap['sum'], '0', 6) >= 0 && ($ea === 0 xor $eb === 0 || ($ea === 0 && $eb === 0 && bccomp($snap['sum'], '0', 6) === 0));
        if ($case === 'final-unit') {
            $ok = ! $snap['neg'] && $snap['recon']['match'] && bccomp($snap['sum'], '0', 6) === 0 && (($ea === 0) !== ($eb === 0) || ($ea !== 0 && $eb !== 0));
            // Exactly one consume should succeed; the other must fail. If both fail, stock was lost.
            $ok = ! $snap['neg'] && $snap['recon']['match'] && bccomp($snap['sum'], '0', 6) === 0 && (($ea === 0) xor ($eb === 0));
        }
        if ($case === 'transfer-same-source') {
            $ok = ! $snap['neg'] && $snap['recon']['match'] && bccomp($snap['sum'], '1', 6) === 0 && (($ea === 0) xor ($eb === 0));
        }
    }
    if ($case === 'receipt-missing' || $case === 'undated') {
        $ok = $ok && $ea === 0 && $eb === 0 && bccomp($snap['sum'], '2', 6) === 0 && $snap['undated'] === 1;
    }
    if ($case === 'idem-same') {
        $moves = InventoryMovement::where('idempotency_key', 'dup-key')->count();
        $ok = $ok && $moves === 1 && bccomp($snap['sum'], '3', 6) === 0;
        $detail .= ' movements='.$moves;
    }
    if ($case === 'idem-diff') {
        $moves = InventoryMovement::where('idempotency_key', 'diff-key')->count();
        $ok = $ok && $moves === 1 && ($ea === 0 xor $eb === 0);
        $detail .= ' movements='.$moves;
    }
    if ($case === 'transfer-opposite') {
        $ok = $ok && $ea === 0 && $eb === 0 && bccomp($snap['sum'], '2', 6) === 0;
    }
    if ($case === 'receipt-vs-consume') {
        $ok = $ok && bccomp($snap['sum'], '2', 6) === 0;
    }
    if ($out !== '') {
        $detail .= ' notes='.substr(preg_replace('/\s+/', ' ', $out), 0, 180);
    }
    check($ok, $label, $detail);
}

echo $failed ? "RESULT fail\n" : "RESULT pass\n";
exit($failed ? 1 : 0);
