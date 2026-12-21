<?php

// Isolated P4 database + storage backup and restore. Throwaway paths only.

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
use Modules\Inventory\InventoryAssetDocument;
use Modules\Inventory\InventoryAssetFiles;
use Modules\Inventory\InventoryAssetMaintenance;
use Modules\Inventory\InventoryAssets;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryLocation;
use Modules\Inventory\InventoryProduct;

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$root = sys_get_temp_dir().'/fw010-p4-restore';
$liveDb = $root.'/live.sqlite';
$liveStore = $root.'/live-storage';
$backupDb = $root.'/backup.sqlite';
$backupStore = $root.'/backup-storage';
$restoredDb = $root.'/restored.sqlite';
$restoredStore = $root.'/restored-storage';

function rrmdir(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($dir);
}

rrmdir($root);
mkdir($liveStore, 0777, true);
touch($liveDb);
chmod($liveDb, 0666);

config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => $liveDb,
    'filesystems.disks.r2' => ['driver' => 'local', 'root' => $liveStore, 'throw' => true],
    'filesystems.disks.local.root' => $liveStore,
]);
Storage::forgetDisk('r2');
Storage::forgetDisk('local');
DB::purge('sqlite');
DB::reconnect('sqlite');

if (config('database.connections.sqlite.database') !== $liveDb) {
    fwrite(STDERR, "refusing unexpected database\n");
    exit(2);
}

Artisan::call('migrate:fresh', ['--force' => true]);
Artisan::call('modules:migrate');
$user = User::factory()->create();
$family = Family::factory()->create(['owner_id' => $user->id]);
$family->members()->attach($user, ['role' => 'admin']);
CurrentFamily::set($family->id);
app(ModuleRegistry::class)->enable('inventory', $family->id);
InventoryLocation::ensureDefaults($family->id);
$item = InventoryItem::create(['name' => 'Laptop', 'quantity' => null, 'unit' => 'pieces', 'location' => 'office']);
$product = InventoryProduct::query()->where('legacy_item_id', $item->id)->firstOrFail();
$product->update(['tracking_mode' => 'asset', 'auto_replenish' => false]);
$office = InventoryLocation::where('key', 'office')->firstOrFail();
InventoryAssets::register($product->fresh(), ['location_id' => $office->id, 'idempotency_key' => 'restore-reg'], $user->id);
$asset = InventoryAsset::query()->firstOrFail();
InventoryAssetCare::savePurchase($asset, ['purchased_on' => '2025-01-02', 'purchase_amount' => '10.00', 'purchase_currency' => 'EUR'], $user->id);
InventoryAssetCare::addMaintenance($asset->fresh(), ['serviced_on' => '2026-01-03', 'type' => 'repair', 'title' => 'Fan'], $user->id);
$maintenance = InventoryAssetMaintenance::query()->firstOrFail();
$path = $root.'/invoice.pdf';
file_put_contents($path, "%PDF-1.4\nrestore\n%%EOF\n");
$upload = new UploadedFile($path, 'invoice.pdf', 'application/pdf', null, true);
$doc = InventoryAssetCare::addDocument($asset->fresh(), [
    'category' => 'invoice',
    'title' => 'Invoice',
    'maintenance_id' => $maintenance->id,
], $upload, $user->id);
$row = InventoryAssetDocument::query()->where('public_id', $doc['id'])->firstOrFail();
$original = Storage::disk(InventoryAssetFiles::disk())->get(InventoryAssetFiles::path((int) $row->family_id, (int) $row->asset_id, 'documents', $row->storage_name));
$sha = hash('sha256', $original);

copy($liveDb, $backupDb);
mkdir($backupStore, 0777, true);
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($liveStore, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($it as $file) {
    $target = $backupStore.substr($file->getPathname(), strlen($liveStore));
    $file->isDir() ? mkdir($target, 0777, true) : copy($file->getPathname(), $target);
}

unlink($liveDb);
rrmdir($liveStore);
copy($backupDb, $restoredDb);
mkdir($restoredStore, 0777, true);
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($backupStore, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($it as $file) {
    $target = $restoredStore.substr($file->getPathname(), strlen($backupStore));
    $file->isDir() ? mkdir($target, 0777, true) : copy($file->getPathname(), $target);
}

config([
    'database.connections.sqlite.database' => $restoredDb,
    'filesystems.disks.r2' => ['driver' => 'local', 'root' => $restoredStore, 'throw' => true],
    'filesystems.disks.local.root' => $restoredStore,
]);
Storage::forgetDisk('r2');
Storage::forgetDisk('local');
DB::purge('sqlite');
DB::reconnect('sqlite');
CurrentFamily::set($family->id);
$restored = InventoryAssetDocument::query()->where('public_id', $doc['id'])->firstOrFail();
$bytes = Storage::disk(InventoryAssetFiles::disk())->get(InventoryAssetFiles::path((int) $restored->family_id, (int) $restored->asset_id, 'documents', $restored->storage_name));
$assetOk = InventoryAsset::query()->where('public_id', $asset->public_id)->where('purchase_amount', 1000)->exists();
$maintOk = InventoryAssetMaintenance::query()->where('id', $restored->maintenance_id)->where('title', 'Fan')->exists();
$ok = hash('sha256', $bytes) === $sha && $sha === $restored->sha256 && $assetOk && $maintOk && $bytes === $original;
echo $ok ? "RESTORE pass sha={$sha}\n" : "RESTORE fail\n";
exit($ok ? 0 : 1);
