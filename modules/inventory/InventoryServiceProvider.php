<?php

namespace Modules\Inventory;

use App\Models\User;
use App\Support\Add\AddKinds;
use App\Support\Dashboard\DashboardSummaries;
use App\Support\Engagement;
use App\Support\Mcp\McpTools;
use App\Support\Modules\Hooks;
use App\Support\Trash\Trash;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Modules\Inventory\Console\CheckInventory;
use Modules\Notifications\NotificationCategories;
use Modules\Shopping\ShoppingItem;

class InventoryServiceProvider extends ServiceProvider
{
    /** Register the module's console command so `inventory:check` is available to artisan + the scheduler. */
    public function register(): void
    {
        $this->commands([CheckInventory::class]);
    }

    public function boot(Hooks $hooks): void
    {
        // "Your modules" tile: items that need attention (low, empty, expiring), the Needs attention page's count.
        DashboardSummaries::register('inventory', fn () => ['key' => 'dashboard.sum_inventory', 'params' => ['count' => InventoryItem::all()->filter->needsAttention()->count()]]);
        // Adding a InventoryItem counts as using this module (paywall timing + the admin's progress bar).
        Engagement::track('inventory', InventoryItem::class);
        // Classic add's sub line ("last: bananas"): this person's newest item they can still see (inventory is family-wide).
        AddKinds::last('inventory', fn (User $u) => InventoryItem::where('created_by', $u->id)->latest('id')->value('name'));

        // Close the Shopping -> Inventory half of the loop: when a shopping item the family bought is one
        // we surfaced from inventory, restock the linked item (see InventoryReplenishment). We listen on the
        // shared hooks bus rather than editing the Shopping controller — Shopping just publishes the event,
        // exactly as Tasks publishes task.saved. The listener is a no-op for ordinary (unlinked) grocery lines.
        $hooks->listen('shopping.item.bought', function (ShoppingItem $item) {
            app(InventoryReplenishment::class)->onShoppingItemBought($item);
        });
        $hooks->listen('shopping.item.bought', function (ShoppingItem $item) {
            InventoryPurchases::recover((int) $item->family_id);
            $occurrence = InventoryShoppingOccurrence::query()
                ->where('shopping_item_id', $item->id)
                ->orderByDesc('occurrence_no')
                ->first();
            if ($occurrence) {
                InventoryReceipts::tryAutomatic($occurrence, null);
            }
        });

        // MCP: tools an AI assistant can use on the family's stock, gated by the `inventory:read` /
        // `inventory:write` scopes granted on the consent screen (see docs/mcp.md).
        // Deletes go to the 30-day trash (inventory_list_trash / inventory_restore).
        McpTools::register('inventory', 'Inventory', [
            Mcp\ListItems::class, Mcp\GetItem::class, Mcp\NeedsAttention::class, Mcp\LookupBarcode::class,
            Mcp\AddItem::class, Mcp\UpdateItem::class, Mcp\AdjustQuantity::class, Mcp\AddToShopping::class, Mcp\DeleteItem::class,
            Mcp\ListDeleted::class, Mcp\Restore::class,
            Mcp\Receive::class, Mcp\Consume::class, Mcp\Transfer::class, Mcp\Waste::class, Mcp\ReverseMovement::class,
            Mcp\ListWarehouses::class, Mcp\GetWarehouse::class, Mcp\CreateWarehouse::class, Mcp\ListLocations::class, Mcp\CreateLocation::class,
            Mcp\ListAssets::class, Mcp\GetAsset::class, Mcp\RegisterAsset::class, Mcp\TransferAssets::class, Mcp\UpdateAsset::class,
            Mcp\UpdateAssetPurchase::class, Mcp\UpdateAssetWarranty::class, Mcp\ListAssetMaintenance::class, Mcp\RecordAssetMaintenance::class,
            Mcp\ListUpcomingMaintenance::class, Mcp\ListAssetWarranties::class, Mcp\ListAssetDocuments::class,
            Mcp\CloseAsset::class, Mcp\RestoreAsset::class, ]);

        // 30-day trash: deleted items in Settings > Recently deleted (InventoryTrash).
        Trash::source('inventory', InventoryTrash::class);
        Trash::register(InventoryItem::class);

        // Our notification category, so inventory alerts show in the feed and get their own per-user
        // on/off row on the Notifications settings screen. Registration is idempotent (boot re-runs per
        // request/worker); the family-level condition toggles live separately in InventorySetting.
        NotificationCategories::register('inventory', 'Inventory', 'package');

        // The daily sweep: notify about low/empty/expired/stale stock and auto-add short items to Shopping
        // for families that opted in. Registered the same way recurring-todos:tick is — each module wires
        // its own schedule via the resolved Schedule. NOTE: the scheduler worker may not be live in prod
        // yet; the command is fully runnable by hand (`php artisan inventory:check`) regardless.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('inventory:check')->dailyAt('07:00')->withoutOverlapping();
            $schedule->command('inventory:check --retry')->everyTenMinutes()->withoutOverlapping();
        });

        // Full Inertia pages, gated by `module:inventory` so they only exist for families that enabled
        // it. Inventory is family-wide shared config (every member sees the same stock, like the
        // shopping aisles or spending categories), so there is no per-item sharing to register — the
        // BelongsToFamily scope IS the sharing boundary.
        Route::middleware(['web', 'auth', 'family', 'module:inventory'])
            ->prefix('m/inventory')
            ->name('inventory.')
            ->group(function () {
                Route::get('/', [InventoryController::class, 'index'])->name('index');
                Route::get('/items', [InventoryController::class, 'items'])->name('items');
                Route::get('/items/{item}', [InventoryController::class, 'show'])->name('items.show');

                // Phase 3 focused screens: triage (Needs Attention) + the category/location browse &
                // management screens. All read-open to members.
                Route::get('/needs-attention', [InventoryController::class, 'needsAttention'])->name('needs-attention');
                Route::get('/categories', [InventoryController::class, 'categories'])->name('categories');
                Route::get('/warehouses', [InventoryWarehouseController::class, 'index'])->name('warehouses');
                Route::post('/warehouses', [InventoryWarehouseController::class, 'store'])->name('warehouses.store');
                Route::post('/warehouses/reorder', [InventoryWarehouseController::class, 'reorder'])->name('warehouses.reorder');
                Route::get('/warehouses/{publicId}', [InventoryWarehouseController::class, 'show'])->where('publicId', '[a-f0-9]{32}')->name('warehouses.show');
                Route::patch('/warehouses/{warehouse}', [InventoryWarehouseController::class, 'update'])->whereNumber('warehouse')->name('warehouses.update');
                Route::post('/warehouses/{warehouse}/default', [InventoryWarehouseController::class, 'makeDefault'])->whereNumber('warehouse')->name('warehouses.default');
                Route::post('/warehouses/{warehouse}/archive', [InventoryWarehouseController::class, 'archive'])->whereNumber('warehouse')->name('warehouses.archive');
                Route::post('/warehouses/{warehouse}/restore', [InventoryWarehouseController::class, 'restore'])->whereNumber('warehouse')->name('warehouses.restore');
                Route::get('/locations', [InventoryController::class, 'locations'])->name('locations');
                Route::get('/scan', [InventoryScanController::class, 'index'])->name('scan');
                Route::post('/scan/resolve', [InventoryScanController::class, 'resolve'])->name('scan.resolve');
                Route::post('/scan/create', [InventoryScanController::class, 'create'])->name('scan.create');
                Route::post('/scan/assign', [InventoryScanController::class, 'assign'])->name('scan.assign');
                Route::post('/scan/off', [InventoryScanController::class, 'off'])->name('scan.off');
                Route::get('/p/{publicId}', [InventoryScanController::class, 'product'])->where('publicId', '[a-f0-9]{32}')->name('qr.product');
                Route::get('/l/{publicId}', [InventoryScanController::class, 'location'])->where('publicId', '[a-f0-9]{32}')->name('qr.location');
                Route::get('/w/{publicId}', [InventoryScanController::class, 'warehouse'])->where('publicId', '[a-f0-9]{32}')->name('qr.warehouse');
                Route::get('/a/{publicId}', [InventoryAssetController::class, 'qr'])->where('publicId', '[a-f0-9]{32}')->name('qr.asset');
                Route::get('/assets', [InventoryAssetController::class, 'index'])->name('assets');
                Route::get('/assets/register', [InventoryAssetController::class, 'create'])->name('assets.create');
                Route::get('/assets/warranties', [InventoryAssetCareController::class, 'warranties'])->name('assets.warranties');
                Route::get('/assets/maintenance', [InventoryAssetCareController::class, 'maintenance'])->name('assets.maintenance');
                Route::get('/assets/summaries', [InventoryAssetCareController::class, 'summaries'])->name('assets.summaries');
                Route::post('/assets', [InventoryAssetController::class, 'store'])->name('assets.store');
                Route::post('/assets/transfer', [InventoryAssetController::class, 'transfer'])->name('assets.transfer');
                Route::get('/assets/{asset}', [InventoryAssetController::class, 'show'])->name('assets.show');
                Route::patch('/assets/{asset}', [InventoryAssetController::class, 'update'])->name('assets.update');
                Route::post('/assets/{asset}/status', [InventoryAssetController::class, 'status'])->name('assets.status');
                Route::post('/assets/{asset}/close', [InventoryAssetController::class, 'close'])->name('assets.close');
                Route::post('/assets/{asset}/restore', [InventoryAssetController::class, 'restore'])->name('assets.restore');
                Route::post('/assets/{asset}/correct-registration', [InventoryAssetController::class, 'correctRegistration'])->name('assets.correct-registration');
                Route::patch('/assets/{asset}/purchase', [InventoryAssetCareController::class, 'savePurchase'])->name('assets.purchase');
                Route::post('/assets/{asset}/purchase/clear', [InventoryAssetCareController::class, 'clearPurchase'])->name('assets.purchase.clear');
                Route::patch('/assets/{asset}/warranty', [InventoryAssetCareController::class, 'saveWarranty'])->name('assets.warranty');
                Route::post('/assets/{asset}/warranty/clear', [InventoryAssetCareController::class, 'clearWarranty'])->name('assets.warranty.clear');
                Route::post('/assets/{asset}/documents', [InventoryAssetCareController::class, 'storeDocument'])->name('assets.documents.store');
                Route::patch('/assets/{asset}/documents/{document}', [InventoryAssetCareController::class, 'updateDocument'])->name('assets.documents.update');
                Route::delete('/assets/{asset}/documents/{document}', [InventoryAssetCareController::class, 'destroyDocument'])->name('assets.documents.destroy');
                Route::get('/assets/{asset}/documents/{document}/file', [InventoryAssetCareController::class, 'documentFile'])->name('assets.documents.file');
                Route::post('/assets/{asset}/photos', [InventoryAssetCareController::class, 'storePhoto'])->name('assets.photos.store');
                Route::delete('/assets/{asset}/photos/{photo}', [InventoryAssetCareController::class, 'destroyPhoto'])->name('assets.photos.destroy');
                Route::get('/assets/{asset}/photos/{photo}/file', [InventoryAssetCareController::class, 'photoFile'])->name('assets.photos.file');
                Route::post('/assets/{asset}/maintenance', [InventoryAssetCareController::class, 'storeMaintenance'])->name('assets.maintenance.store');
                Route::patch('/assets/{asset}/maintenance/{maintenance}', [InventoryAssetCareController::class, 'updateMaintenance'])->name('assets.maintenance.update');
                Route::delete('/assets/{asset}/maintenance/{maintenance}', [InventoryAssetCareController::class, 'destroyMaintenance'])->name('assets.maintenance.destroy');
                Route::post('/assets/{asset}/plans', [InventoryAssetCareController::class, 'storePlan'])->name('assets.plans.store');
                Route::post('/assets/{asset}/plans/{plan}/complete', [InventoryAssetCareController::class, 'completePlan'])->name('assets.plans.complete');
                Route::post('/assets/{asset}/spends', [InventoryAssetCareController::class, 'linkSpend'])->name('assets.spends.link');
                Route::delete('/assets/{asset}/spends/{spend}', [InventoryAssetCareController::class, 'unlinkSpend'])->name('assets.spends.unlink');
                Route::post('/assets/{asset}/spends/convert', [InventoryAssetCareController::class, 'convertSpend'])->name('assets.spends.convert');
                Route::get('/labels', [InventoryLabelController::class, 'index'])->name('labels');
                Route::get('/receive', [InventoryReceiptController::class, 'index'])->name('receive');
                Route::post('/receive/{occurrence}', [InventoryReceiptController::class, 'store'])->name('receive.store');
                Route::post('/receive-bulk', [InventoryReceiptController::class, 'bulk'])->name('receive.bulk');
                Route::get('/movements', [InventoryStockController::class, 'movements'])->name('movements');
                Route::post('/movements/{movement}/reverse', [InventoryStockController::class, 'reverse'])->name('movements.reverse');
                Route::get('/products', [InventoryProductController::class, 'index'])->name('products');
                Route::get('/products/suggestions', [InventoryProductController::class, 'suggestions'])->name('products.suggestions');
                Route::post('/products', [InventoryProductController::class, 'store'])->name('products.store');
                Route::get('/products/{product}', [InventoryProductController::class, 'show'])->name('products.show');
                Route::patch('/products/{product}', [InventoryProductController::class, 'update'])->name('products.update');
                Route::post('/products/{product}/archive', [InventoryProductController::class, 'archive'])->name('products.archive');
                Route::post('/products/{product}/restore', [InventoryProductController::class, 'restoreArchive'])->name('products.restore');
                Route::post('/products/{product}/packages', [InventoryProductController::class, 'storePackage'])->name('products.packages.store');
                Route::patch('/products/{product}/packages/{package}', [InventoryProductController::class, 'updatePackage'])->name('products.packages.update');
                Route::delete('/products/{product}/packages/{package}', [InventoryProductController::class, 'destroyPackage'])->name('products.packages.destroy');
                Route::post('/products/{product}/barcodes', [InventoryProductController::class, 'storeBarcode'])->name('products.barcodes.store');
                Route::delete('/products/{product}/barcodes/{barcode}', [InventoryProductController::class, 'destroyBarcode'])->name('products.barcodes.destroy');
                Route::post('/products/{product}/photo', [InventoryProductController::class, 'uploadPhoto'])->name('products.photo.upload');
                Route::delete('/products/{product}/photo', [InventoryProductController::class, 'deletePhoto'])->name('products.photo.delete');
                Route::get('/products/{product}/photo', [InventoryProductController::class, 'photo'])->name('products.photo');
                Route::post('/products/{product}/fefo-preview', [InventoryStockController::class, 'preview'])->name('products.fefo');
                Route::post('/products/{product}/receive', [InventoryStockController::class, 'operate'])->defaults('type', 'receipt')->name('products.receive');
                Route::post('/products/{product}/consume', [InventoryStockController::class, 'operate'])->defaults('type', 'consume')->name('products.consume');
                Route::post('/products/{product}/transfer', [InventoryStockController::class, 'operate'])->defaults('type', 'transfer')->name('products.transfer');
                Route::post('/products/{product}/waste', [InventoryStockController::class, 'operate'])->defaults('type', 'waste')->name('products.waste');
                Route::post('/products/{product}/correct', [InventoryStockController::class, 'operate'])->defaults('type', 'correct')->name('products.correct');
                Route::post('/products/{product}/reconcile', [InventoryStockController::class, 'operate'])->defaults('type', 'reconcile')->name('products.reconcile');

                // Phase 5: module settings (unit system, replenishment + notification policy) and the
                // JSON feed the home-screen widget reads. Settings reads are open to members; the write
                // authorizes admin inside the controller (like the Spending settings).
                Route::get('/settings', [InventoryController::class, 'settings'])->name('settings');
                Route::patch('/settings', [InventoryController::class, 'updateSettings'])->name('settings.update');
                Route::get('/widget', [InventoryController::class, 'widget'])->name('widget');

                // Phase 4: the Inventory -> Shopping loop. The replenishment screen, the per-item "Add to
                // Shopping" push, and the bulk "add all low items" sweep. Open to any member (like the other
                // inventory writes); idempotency lives in InventoryReplenishment, not the routes.
                Route::get('/replenishment', [InventoryController::class, 'replenishment'])->name('replenishment');
                Route::post('/items/{item}/shopping', [InventoryController::class, 'addToShopping'])->name('items.shopping');
                Route::post('/shopping/add-low', [InventoryController::class, 'addLowToShopping'])->name('shopping.add-low');

                // Writes. Any family member may edit stock (inventory is collaborative; the family scope
                // is the boundary). Quick-Update is its own endpoint so the daily "we used the milk"
                // action stays a single, fast round-trip separate from a full edit.
                Route::post('/items', [InventoryController::class, 'store'])->name('items.store');
                Route::patch('/items/{item}', [InventoryController::class, 'update'])->name('items.update');
                Route::delete('/items/{item}', [InventoryController::class, 'destroy'])->name('items.destroy');
                Route::post('/items/{item}/adjust', [InventoryController::class, 'adjust'])->name('items.adjust');

                // Category/location management. Any member can mint a category/location inline while
                // adding an item; these explicit endpoints (add with a chosen icon, change icon, delete)
                // are family config and admin-gated in the controller, like the Spending category settings.
                Route::post('/categories', [InventoryController::class, 'storeCategory'])->name('categories.store');
                Route::patch('/categories/{category}', [InventoryController::class, 'updateCategory'])->name('categories.update');
                Route::delete('/categories/{category}', [InventoryController::class, 'destroyCategory'])->name('categories.destroy');
                Route::post('/categories/{category}/delete', [InventoryController::class, 'deleteUnusedCategory'])->name('categories.delete');
                Route::post('/categories/{category}/restore', [InventoryController::class, 'restoreCategory'])->name('categories.restore');
                Route::post('/categories/{category}/reassign', [InventoryController::class, 'reassignCategory'])->name('categories.reassign');
                Route::post('/locations', [InventoryController::class, 'storeLocation'])->name('locations.store');
                Route::patch('/locations/{location}', [InventoryController::class, 'updateLocation'])->name('locations.update');
                Route::delete('/locations/{location}', [InventoryController::class, 'destroyLocation'])->name('locations.destroy');
                Route::post('/locations/{location}/archive', [InventoryController::class, 'archiveLocation'])->name('locations.archive');
                Route::post('/locations/{location}/restore', [InventoryController::class, 'restoreLocation'])->name('locations.restore');
            });
    }
}
