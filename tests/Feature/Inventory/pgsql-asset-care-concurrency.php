<?php

// Isolated PostgreSQL 16 P4 asset-care concurrency checks. Throwaway database only.

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Inventory\InventoryAsset;
use Modules\Inventory\InventoryAssetCare;
use Modules\Inventory\InventoryAssetConversion;
use Modules\Inventory\InventoryAssetDocument;
use Modules\Inventory\InventoryAssetFiles;
use Modules\Inventory\InventoryAssetFinance;
use Modules\Inventory\InventoryAssetMaintenance;
use Modules\Inventory\InventoryAssetPlan;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryAssetSpend;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryMovement;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryStock;
use Modules\Inventory\InventoryTracking;
use Modules\Spending\Spend;
use Modules\Spending\SpendEvent;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (config('database.default') !== 'pgsql') {
    fwrite(STDERR, "pgsql required\n");
    exit(2);
}

$role = $argv[1] ?? 'parent';
$case = $argv[2] ?? '';
$stateFile = sys_get_temp_dir().'/fw010-p4-concurrency.json';
$failed = 0;

function reconnect(): void
{
    DB::purge();
    DB::reconnect();
}

function bootFamily(): array
{
    Artisan::call('migrate:fresh', ['--force' => true]);
    Artisan::call('modules:migrate');
    $user = User::factory()->create();
    $family = Family::factory()->create(['owner_id' => $user->id]);
    $family->members()->attach($user, ['role' => 'admin']);
    CurrentFamily::set($family->id);
    app(ModuleRegistry::class)->enable('inventory', $family->id);
    app(ModuleRegistry::class)->enable('spending', $family->id);
    InventoryLocation::ensureDefaults($family->id);
    config(['filesystems.disks.r2.key' => null]);
    Storage::disk('local')->deleteDirectory('inventory');

    return [$family, $user];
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

function check(bool $ok, string $label, string $detail = ''): void
{
    global $failed;
    echo ($ok ? 'PASS' : 'FAIL').' '.$label.($detail !== '' ? ' '.$detail : '')."\n";
    if (! $ok) {
        $failed++;
    }
}

function assetProduct(): InventoryProduct
{
    $item = InventoryItem::create(['name' => 'Laptop', 'quantity' => null, 'unit' => 'pieces', 'location' => 'office']);
    $product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
    $product->update(['tracking_mode' => 'asset', 'auto_replenish' => false]);

    return $product->fresh();
}

function pdfFile(): UploadedFile
{
    $path = sys_get_temp_dir().'/fw010-p4-'.bin2hex(random_bytes(4)).'.pdf';
    file_put_contents($path, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");

    return new UploadedFile($path, 'invoice.pdf', 'application/pdf', null, true);
}

if ($role !== 'parent') {
    $state = json_decode((string) file_get_contents($stateFile), true, 512, JSON_THROW_ON_ERROR);
    CurrentFamily::set($state['family_id']);
    reconnect();
    $userId = (int) $state['user_id'];
    $user = User::query()->findOrFail($userId);
    $product = InventoryProduct::query()->findOrFail($state['product_id']);
    $asset = InventoryAsset::query()->findOrFail($state['asset_id']);
    try {
        match ($case) {
            'concurrent-metadata' => InventoryAssetCare::savePurchase($asset, [
                'seller' => 'Seller-'.$role,
                'purchase_amount' => $role === 'a' ? '10.00' : '11.00',
                'purchase_currency' => 'EUR',
            ], $userId),
            'concurrent-close' => InventoryAssets::close($asset, [
                'status' => $role === 'a' ? 'sold' : 'disposed',
                'reason' => 'race-'.$role,
                'idempotency_key' => 'close-'.$role,
            ], $userId),
            'close-vs-transfer' => $role === 'a'
                ? InventoryAssets::close($asset, [
                    'status' => 'lost',
                    'reason' => 'lost',
                    'idempotency_key' => 'cvt-c',
                ], $userId)
                : InventoryAssets::transfer($product, [
                    'asset_ids' => [$asset->id],
                    'to_location_id' => $state['garage_id'],
                    'idempotency_key' => 'cvt-t',
                ], $userId),
            'dup-restore' => InventoryAssets::restore($asset, [
                'location_id' => $state['office_id'],
                'idempotency_key' => 'restore-'.$role,
            ], $userId),
            'reverse-vs-transfer' => $role === 'a'
                ? InventoryStock::operate($product, 'reverse', [
                    'movement_id' => $state['movement_id'],
                    'idempotency_key' => 'rev-a',
                ], $userId)
                : InventoryAssets::transfer($product, [
                    'asset_ids' => [$asset->id],
                    'to_location_id' => $state['garage_id'],
                    'idempotency_key' => 'rev-t',
                ], $userId),
            'complete-retry' => InventoryAssetCare::completePlan(
                InventoryAssetPlan::query()->findOrFail($state['plan_id']),
                ['serviced_on' => '2026-12-20', 'title' => 'Done', 'type' => 'inspection'],
                $userId,
            ),
            'dup-complete' => InventoryAssetCare::completePlan(
                InventoryAssetPlan::query()->findOrFail($state['plan_id']),
                ['serviced_on' => '2026-12-20', 'title' => 'Done-'.$role, 'type' => 'inspection'],
                $userId,
            ),
            'dup-convert' => InventoryAssetFinance::convert($asset, [
                'amount' => '25.00',
                'currency' => 'EUR',
                'spent_at' => '2026-12-01',
                'category' => 'other',
                'description' => 'Laptop',
                'idempotency_key' => 'conv-'.$role,
            ], $user),
            'dup-link' => InventoryAssetFinance::link($asset, ['spend_id' => $state['spend_id']], $user),
            'archive-vs-document' => $role === 'a'
                ? InventoryAssets::archive($asset)
                : InventoryAssetCare::addDocument($asset, ['category' => 'invoice', 'title' => 'Invoice'], pdfFile(), $userId),
            'archive-vs-maintenance' => $role === 'a'
                ? InventoryAssets::archive($asset)
                : InventoryAssetCare::addMaintenance($asset, [
                    'serviced_on' => '2026-12-01',
                    'type' => 'repair',
                    'title' => 'Fix-'.$role,
                ], $userId),
            'delete-vs-document' => $role === 'a'
                ? InventoryAssetCare::deleteDocument(
                    InventoryAssetDocument::query()->findOrFail($state['document_id']),
                    $userId,
                )
                : InventoryAssetCare::addDocument($asset, ['category' => 'receipt', 'title' => 'Receipt'], pdfFile(), $userId),
            default => throw new RuntimeException('unknown case'),
        };
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage()."\n");
        exit(1);
    }
}

$cases = [
    'concurrent-metadata',
    'concurrent-close',
    'close-vs-transfer',
    'dup-restore',
    'reverse-vs-transfer',
    'complete-retry',
    'dup-complete',
    'dup-convert',
    'dup-link',
    'archive-vs-document',
    'archive-vs-maintenance',
    'delete-vs-document',
];

foreach ($cases as $case) {
    [$family, $user] = bootFamily();
    $product = assetProduct();
    $office = InventoryLocation::where('key', 'office')->firstOrFail();
    $garage = InventoryLocation::where('key', 'garage')->firstOrFail();
    InventoryAssets::register($product, [
        'location_id' => $office->id,
        'idempotency_key' => 'seed-'.$case,
    ], $user->id);
    $asset = InventoryAsset::query()->firstOrFail();
    $planId = null;
    $spendId = null;
    $documentId = null;
    $movementId = InventoryMovement::query()->where('product_id', $product->id)->orderByDesc('id')->value('id');
    if (in_array($case, ['dup-restore'], true)) {
        InventoryAssets::close($asset, ['status' => 'sold', 'reason' => 'sold', 'idempotency_key' => 'seed-close'], $user->id);
        $movementId = InventoryMovement::query()->where('product_id', $product->id)->orderByDesc('id')->value('id');
    }
    if ($case === 'reverse-vs-transfer') {
        InventoryAssets::transfer($product->fresh(), [
            'asset_ids' => [$asset->id],
            'to_location_id' => $garage->id,
            'idempotency_key' => 'seed-transfer',
        ], $user->id);
        $movementId = InventoryMovement::query()->where('idempotency_key', 'seed-transfer')->value('id');
    }
    if (in_array($case, ['complete-retry', 'dup-complete'], true)) {
        InventoryAssetCare::addPlan($asset, ['due_on' => '2026-12-20', 'type' => 'inspection', 'title' => 'Check'], $user->id);
        $planId = InventoryAssetPlan::query()->value('id');
    }
    if (in_array($case, ['dup-convert', 'dup-link'], true)) {
        InventoryAssetCare::savePurchase($asset, ['purchase_amount' => '25.00', 'purchase_currency' => 'EUR'], $user->id);
        $event = SpendEvent::createFor($user, ['name' => 'Home', 'currency' => 'EUR']);
        if ($case === 'dup-link') {
            $spend = $event->spends()->create([
                'payer_id' => $user->id,
                'family_id' => $family->id,
                'created_by' => $user->id,
                ...$event->buildSpend(['amount' => '25.00', 'currency' => 'EUR', 'category' => 'other', 'spent_at' => '2026-12-01']),
            ]);
            $spendId = $spend->id;
        }
    }
    if (in_array($case, ['archive-vs-document', 'archive-vs-maintenance'], true)) {
        InventoryAssets::close($asset, ['status' => 'disposed', 'reason' => 'gone', 'idempotency_key' => 'seed-close-arch'], $user->id);
    }
    if ($case === 'delete-vs-document') {
        $doc = InventoryAssetCare::addDocument($asset, ['category' => 'invoice', 'title' => 'Invoice'], pdfFile(), $user->id);
        $documentId = InventoryAssetDocument::query()->where('public_id', $doc['id'])->value('id');
    }
    file_put_contents($stateFile, json_encode([
        'family_id' => $family->id,
        'user_id' => $user->id,
        'product_id' => $product->id,
        'asset_id' => $asset->id,
        'office_id' => $office->id,
        'garage_id' => $garage->id,
        'plan_id' => $planId,
        'spend_id' => $spendId,
        'document_id' => $documentId,
        'movement_id' => $movementId,
    ]));
    [$ea, $eb, $out] = runPair($case);
    CurrentFamily::set($family->id);
    reconnect();
    $fresh = InventoryProduct::query()->findOrFail($product->id);
    $recon = InventoryStock::reconstruct($fresh);
    $inv = InventoryAssets::invariant($fresh);
    $orphans = InventoryAsset::query()->where('product_id', $product->id)->whereIn('status', InventoryTracking::POSSESSED)->whereNull('location_id')->count();
    $ok = $recon['match'] && $inv['ok'] && $orphans === 0 && ! str_contains($out, 'deadlock') && ! str_contains(strtolower($out), '40p01');
    $asset = InventoryAsset::query()->findOrFail($asset->id);
    if ($case === 'concurrent-metadata') {
        $ok = $ok && $ea === 0 && $eb === 0 && in_array($asset->seller, ['Seller-a', 'Seller-b'], true);
    }
    if ($case === 'concurrent-close') {
        $ok = $ok && (($ea === 0) xor ($eb === 0)) && in_array($asset->status, ['sold', 'disposed'], true)
            && InventoryMovement::query()->where('product_id', $product->id)->where('type', 'waste')->count() === 1;
    }
    if ($case === 'close-vs-transfer') {
        $possessed = $asset->possessed();
        $ok = $ok && (($possessed && $asset->location_id === $garage->id) || (! $possessed && $asset->status === 'lost'));
    }
    if ($case === 'dup-restore') {
        $ok = $ok && $asset->possessed() && InventoryMovement::query()->where('product_id', $product->id)->where('type', 'receipt')->count() === 2;
    }
    if ($case === 'reverse-vs-transfer') {
        $ok = $ok && $inv['ok'];
    }
    if (in_array($case, ['complete-retry', 'dup-complete'], true)) {
        $ok = $ok && InventoryAssetPlan::query()->whereNotNull('completed_at')->count() === 1
            && InventoryAssetMaintenance::query()->count() === 1;
    }
    if ($case === 'dup-convert') {
        $ok = $ok && Spend::query()->count() === 1 && InventoryAssetConversion::query()->count() === 1;
    }
    if ($case === 'dup-link') {
        $ok = $ok && InventoryAssetSpend::query()->count() === 1 && Spend::query()->count() === 1;
    }
    if ($case === 'archive-vs-document') {
        $docs = InventoryAssetDocument::query()->count();
        $missing = InventoryAssetDocument::query()->get()->filter(fn ($d) => ! InventoryAssetFiles::exists((int) $d->family_id, (int) $d->asset_id, 'documents', $d->storage_name))->count();
        $ok = $ok && $missing === 0 && $docs === 1 && ($ea === 0 || $eb === 0);
    }
    if ($case === 'archive-vs-maintenance') {
        $ok = $ok && InventoryAssetMaintenance::query()->count() <= 1;
    }
    if ($case === 'delete-vs-document') {
        $missing = InventoryAssetDocument::query()->get()->filter(fn ($d) => ! InventoryAssetFiles::exists((int) $d->family_id, (int) $d->asset_id, 'documents', $d->storage_name))->count();
        $docs = InventoryAssetDocument::query()->count();
        $ok = $ok && $missing === 0 && $docs >= 1 && ($ea === 0 || $eb === 0);
    }
    check($ok, $case, 'exits='.$ea.'/'.$eb.' recon='.($recon['match'] ? '1' : '0').' inv='.($inv['ok'] ? '1' : '0').($out !== '' ? ' notes='.substr(preg_replace('/\s+/', ' ', $out), 0, 180) : ''));
}

echo $failed ? "RESULT fail\n" : "RESULT pass\n";
exit($failed ? 1 : 0);
