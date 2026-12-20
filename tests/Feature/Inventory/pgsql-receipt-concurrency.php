<?php

// Isolated PostgreSQL 16 receipt/replenishment concurrency checks. Throwaway database only.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryReceipt;
use Modules\Inventory\InventoryReceipts;
use Modules\Inventory\InventoryReplenishment;
use Modules\Inventory\InventorySetting;
use Modules\Inventory\InventoryShoppingOccurrence;
use Modules\Inventory\InventoryStock;
use Modules\Shopping\Quantity;
use Modules\Shopping\ShoppingBulkState;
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
$stateFile = sys_get_temp_dir().'/fw009-p3-concurrency.json';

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
    $proc = proc_open([PHP_BINARY, __FILE__, $role, $case], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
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
    $out = stream_get_contents($pa[1]).stream_get_contents($pa[2]).stream_get_contents($pb[1]).stream_get_contents($pb[2]);
    fclose($pa[1]);
    fclose($pa[2]);
    fclose($pb[1]);
    fclose($pb[2]);

    return [proc_close($a), proc_close($b), trim($out)];
}

function markBought(int $shoppingId): void
{
    DB::transaction(function () use ($shoppingId) {
        $item = ShoppingItem::query()->whereKey($shoppingId)->lockForUpdate()->firstOrFail();
        if (! $item->bought) {
            $item->update(['bought' => true]);
        }
    });
}

if ($role !== 'parent') {
    $state = json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR);
    CurrentFamily::set($state['family_id']);
    reconnect();
    $user = User::query()->findOrFail($state['user_id']);
    try {
        match ($case) {
            'purchase-same' => markBought((int) $state['shopping_id']),
            'purchase-vs-bulk' => $role === 'a'
                ? markBought((int) $state['shopping_id'])
                : app(ShoppingBulkState::class)->apply($user, [(int) $state['shopping_id']], true),
            'restore-vs-purchase' => $role === 'a'
                ? DB::transaction(function () use ($state) {
                    $item = ShoppingItem::query()->whereKey($state['shopping_id'])->lockForUpdate()->firstOrFail();
                    $item->update(['bought' => false]);
                })
                : markBought((int) $state['shopping_id']),
            'auto-twice' => InventoryReceipts::tryAutomatic(InventoryShoppingOccurrence::query()->findOrFail($state['occurrence_id']), null),
            'partial-compete' => InventoryReceipts::receive(
                InventoryShoppingOccurrence::query()->findOrFail($state['occurrence_id']),
                ['quantity' => '2', 'location_id' => $state['fridge_id'], 'idempotency_key' => 'part-'.$role],
                $state['user_id'],
            ),
            'auto-vs-manual' => $role === 'a'
                ? InventoryReceipts::tryAutomatic(InventoryShoppingOccurrence::query()->findOrFail($state['occurrence_id']), null)
                : InventoryReceipts::receive(
                    InventoryShoppingOccurrence::query()->findOrFail($state['occurrence_id']),
                    ['quantity' => '2', 'location_id' => $state['fridge_id'], 'idempotency_key' => 'manual'],
                    $state['user_id'],
                ),
            'receipt-vs-restore' => $role === 'a'
                ? InventoryReceipts::receive(
                    InventoryShoppingOccurrence::query()->findOrFail($state['occurrence_id']),
                    ['quantity' => '2', 'location_id' => $state['fridge_id'], 'idempotency_key' => 'rcv'],
                    $state['user_id'],
                )
                : DB::transaction(function () use ($state) {
                    $item = ShoppingItem::query()->whereKey($state['shopping_id'])->lockForUpdate()->firstOrFail();
                    $item->update(['bought' => false]);
                }),
            'reverse-vs-receipt' => $role === 'a'
                ? InventoryStock::operate(InventoryProduct::query()->findOrFail($state['product_id']), 'reverse', [
                    'movement_id' => $state['movement_id'],
                    'idempotency_key' => 'rev',
                ], $state['user_id'])
                : InventoryReceipts::receive(
                    InventoryShoppingOccurrence::query()->findOrFail($state['occurrence_id']),
                    ['quantity' => '1', 'location_id' => $state['fridge_id'], 'idempotency_key' => 'more'],
                    $state['user_id'],
                ),
            'reverse-vs-consume' => $role === 'a'
                ? InventoryStock::operate(InventoryProduct::query()->findOrFail($state['product_id']), 'reverse', [
                    'movement_id' => $state['movement_id'],
                    'idempotency_key' => 'rev-c',
                ], $state['user_id'])
                : InventoryStock::operate(InventoryProduct::query()->findOrFail($state['product_id']), 'consume', [
                    'quantity' => '2',
                    'location_id' => $state['fridge_id'],
                    'idempotency_key' => 'eat',
                ], $state['user_id']),
            'replenish-twice' => app(InventoryReplenishment::class)->addToShopping(InventoryItem::query()->findOrFail($state['item_id']), $user),
            'manual-vs-scheduled' => app(InventoryReplenishment::class)->addToShopping(
                InventoryItem::query()->findOrFail($state['item_id']),
                $user,
                null,
                $role === 'b',
            ),
            'purchase-vs-replenish' => $role === 'a'
                ? markBought((int) $state['shopping_id'])
                : app(InventoryReplenishment::class)->addToShopping(InventoryItem::query()->findOrFail($state['item_id']), $user),
            'putaway-vs-replenish' => $role === 'a'
                ? InventoryReceipts::receive(
                    InventoryShoppingOccurrence::query()->findOrFail($state['occurrence_id']),
                    ['quantity' => '2', 'location_id' => $state['fridge_id'], 'idempotency_key' => 'put'],
                    $state['user_id'],
                )
                : app(InventoryReplenishment::class)->addToShopping(InventoryItem::query()->findOrFail($state['item_id']), $user),
            'archive-vs-receipt' => $role === 'a'
                ? InventoryProduct::query()->whereKey($state['product_id'])->update(['archived_at' => now()])
                : InventoryReceipts::receive(
                    InventoryShoppingOccurrence::query()->findOrFail($state['occurrence_id']),
                    ['quantity' => '2', 'location_id' => $state['fridge_id'], 'idempotency_key' => 'arch'],
                    $state['user_id'],
                ),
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
    $item = InventoryItem::create(['name' => 'Milk', 'quantity' => 0, 'unit' => 'bottles', 'location' => 'fridge', 'min_quantity' => 1, 'target_quantity' => 4]);
    $product = InventoryProduct::where('legacy_item_id', $item->id)->firstOrFail();
    $list = ShoppingList::create(['name' => 'Weekly', 'created_by' => $user->id]);
    $shop = $list->items()->create([
        'name' => 'Milk',
        'created_by' => $user->id,
        'inventory_product_id' => $product->id,
        'quantity_mode' => Quantity::STRUCTURED,
        'quantity_amount' => '2',
        'quantity_unit' => 'bottle',
        'quantity' => '2 bottle',
    ]);
    $item->forceFill(['shopping_item_id' => $shop->id, 'product_id' => $product->id])->save();

    $occurrenceId = null;
    $movementId = null;
    if (! in_array($case, ['purchase-same', 'purchase-vs-bulk', 'restore-vs-purchase', 'replenish-twice', 'manual-vs-scheduled', 'purchase-vs-replenish'], true)) {
        markBought($shop->id);
        $shop->settleBought(false, $user);
        $occurrence = InventoryShoppingOccurrence::where('shopping_item_id', $shop->id)->firstOrFail();
        $occurrenceId = $occurrence->id;
        $item->forceFill(['shopping_item_id' => null])->save();
    }
    if (in_array($case, ['auto-twice', 'auto-vs-manual'], true)) {
        InventorySetting::current($family->id)->update(['auto_receive' => true]);
        InventoryShoppingOccurrence::where('id', $occurrenceId)->update(['auto_pending' => true, 'status' => 'pending']);
    }
    if (in_array($case, ['reverse-vs-receipt', 'reverse-vs-consume'], true)) {
        InventoryReceipts::receive(InventoryShoppingOccurrence::findOrFail($occurrenceId), [
            'quantity' => '2',
            'location_id' => $fridge->id,
            'idempotency_key' => 'seed-rcv',
        ], $user->id);
        $movementId = InventoryReceipt::where('occurrence_id', $occurrenceId)->value('movement_id');
    }
    if (in_array($case, ['replenish-twice', 'manual-vs-scheduled'], true)) {
        $item->forceFill(['shopping_item_id' => null])->save();
        $shop->delete();
    }

    $state = [
        'family_id' => $family->id,
        'user_id' => $user->id,
        'product_id' => $product->id,
        'item_id' => $item->id,
        'fridge_id' => $fridge->id,
        'shopping_id' => $shop->id,
        'occurrence_id' => $occurrenceId,
        'movement_id' => $movementId,
    ];
    file_put_contents($GLOBALS['stateFile'], json_encode($state));

    return $state;
}

$cases = [
    'purchase-same' => 'concurrent purchase of the same item',
    'purchase-vs-bulk' => 'single versus bulk purchase',
    'restore-vs-purchase' => 'purchase restore and repurchase race',
    'auto-twice' => 'duplicate automatic receipt execution',
    'partial-compete' => 'two partial receipts competing for remaining quantity',
    'auto-vs-manual' => 'automatic receipt versus manual put-away',
    'receipt-vs-restore' => 'receipt versus restore',
    'reverse-vs-receipt' => 'receipt reversal versus another receipt',
    'reverse-vs-consume' => 'receipt reversal versus consumption',
    'replenish-twice' => 'concurrent replenishment requests',
    'manual-vs-scheduled' => 'scheduled versus manual replenishment',
    'purchase-vs-replenish' => 'purchase versus replenishment',
    'putaway-vs-replenish' => 'put-away versus replenishment',
    'archive-vs-receipt' => 'product archive versus receipt',
];

foreach ($cases as $case => $label) {
    $state = seedCase($case);
    [$ea, $eb, $out] = runPair($case);
    CurrentFamily::set($state['family_id']);
    reconnect();
    $product = InventoryProduct::query()->findOrFail($state['product_id']);
    $onHand = InventoryStock::onHand($product) ?? '0';
    $occ = InventoryShoppingOccurrence::query()->where('shopping_item_id', $state['shopping_id'])->count();
    $receipts = InventoryReceipt::query()->count();
    $neg = DB::table('inventory_balances')->where('product_id', $product->id)->where('quantity', '<', 0)->exists();
    $recon = InventoryStock::reconstruct($product);
    $open = ShoppingItem::query()->where('inventory_product_id', $product->id)->where('bought', false)->count();
    $ok = ! $neg && $recon['match'] && $occ <= 2;
    $detail = "exits={$ea}/{$eb} onHand={$onHand} occ={$occ} receipts={$receipts} open={$open}";
    if (in_array($case, ['purchase-same', 'purchase-vs-bulk'], true)) {
        $ok = $ok && $occ === 1 && $receipts === 0 && bccomp($onHand, '0', 6) === 0;
    }
    if ($case === 'auto-twice') {
        $ok = $ok && $receipts === 1 && bccomp($onHand, '2', 6) === 0;
    }
    if ($case === 'partial-compete') {
        $received = InventoryShoppingOccurrence::query()->find($state['occurrence_id'])?->received_stock_quantity ?? '0';
        $ok = $ok && bccomp((string) $received, '2', 6) <= 0 && $receipts <= 1;
        $detail .= ' received='.$received;
    }
    if ($case === 'auto-vs-manual') {
        $ok = $ok && $receipts === 1 && bccomp($onHand, '2', 6) === 0;
    }
    if (in_array($case, ['replenish-twice', 'manual-vs-scheduled'], true)) {
        $ok = $ok && $open <= 1;
    }
    if ($out !== '') {
        $detail .= ' notes='.substr(preg_replace('/\s+/', ' ', $out), 0, 180);
    }
    check($ok, $label, $detail);
}

// Crash after shopping commit, before receipt processing.
$state = seedCase('auto-twice');
CurrentFamily::set($state['family_id']);
reconnect();
InventoryReceipts::recoverAutomatic();
InventoryReceipts::recoverAutomatic();
$receipts = InventoryReceipt::count();
check($receipts === 1, 'recovery after crash before automatic receipt', 'receipts='.$receipts);

echo $failed ? "RESULT fail\n" : "RESULT pass\n";
exit($failed ? 1 : 0);
