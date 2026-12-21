<?php

namespace Modules\Inventory\Console;

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Console\Command;
use Modules\Inventory\ExactQty;
use Modules\Inventory\InventoryAssetFiles;
use Modules\Inventory\InventoryAssetNotifications;
use Modules\Inventory\InventoryAssetReminders;
use Modules\Inventory\InventoryItem;
use Modules\Inventory\InventoryNotifications;
use Modules\Inventory\InventoryProduct;
use Modules\Inventory\InventoryPurchases;
use Modules\Inventory\InventoryReceipts;
use Modules\Inventory\InventoryReplenishment;
use Modules\Inventory\InventorySetting;
use Modules\Inventory\InventoryStock;

/**
 * Daily inventory sweep plus a short retry pass for failed notification deliveries.
 * Automatic receipt recovery from P3 stays on this command. Legacy inventory_alerts is read-only.
 */
class CheckInventory extends Command
{
    protected $signature = 'inventory:check {--retry : Retry failed or abandoned notification deliveries only}';

    protected $description = 'Notify families about inventory conditions and auto-add short stock to Shopping.';

    public function handle(ModuleRegistry $modules): int
    {
        if ($this->option('retry')) {
            $retried = InventoryNotifications::retryAll();
            InventoryAssetFiles::retryCleanups();
            $this->info("Inventory retry: {$retried} delivery(ies) sent.");

            return self::SUCCESS;
        }

        $prior = CurrentFamily::id();

        $familyIds = InventoryProduct::withoutGlobalScopes()
            ->select('family_id')->distinct()->pluck('family_id')
            ->merge(InventoryItem::withoutGlobalScopes()->select('family_id')->distinct()->pluck('family_id'))
            ->unique()
            ->values();

        $notified = 0;
        $addedToShopping = 0;

        try {
            foreach ($familyIds as $familyId) {
                $familyId = (int) $familyId;
                if (! $modules->isEnabled('inventory', $familyId)) {
                    continue;
                }

                CurrentFamily::set($familyId);
                InventoryPurchases::recover($familyId);
                InventoryReceipts::recoverAutomatic($familyId);
                $family = Family::find($familyId);
                if (! $family) {
                    continue;
                }

                $settings = InventorySetting::current($familyId);
                InventoryAssetReminders::seedFamily($familyId);
                $notified += InventoryNotifications::evaluateFamily($familyId);
                $notified += InventoryNotifications::retryFamily($familyId);
                $notified += InventoryAssetNotifications::evaluateFamily($familyId);
                $notified += InventoryAssetNotifications::retryFamily($familyId);
                InventoryAssetFiles::retryCleanups($familyId);
                $addedToShopping += $this->autoReplenish($family, $settings, $modules);
            }
        } finally {
            $prior !== null ? CurrentFamily::set($prior) : CurrentFamily::forget();
        }

        $this->info("Inventory check: {$notified} alert(s) sent, {$addedToShopping} item(s) auto-added to Shopping.");

        return self::SUCCESS;
    }

    private function autoReplenish(Family $family, InventorySetting $settings, ModuleRegistry $modules): int
    {
        if (! $settings->auto_add_low && ! $settings->auto_add_empty) {
            return 0;
        }
        if (! $modules->isEnabled('shopping', $family->id)) {
            return 0;
        }

        $actor = User::find($family->owner_id)
            ?? $family->members()->wherePivot('role', 'admin')->first()
            ?? $family->members()->first();
        if (! $actor) {
            return 0;
        }

        $replenish = app(InventoryReplenishment::class);
        $added = 0;
        foreach ($replenish->replenishable() as $item) {
            if ($item->shopping_item_id !== null) {
                continue;
            }
            $usable = $item->product_id
                ? (InventoryStock::usable(InventoryProduct::query()->find($item->product_id)) ?? '0')
                : ($item->authoritativeQuantity() ?? '0');
            $empty = ExactQty::compare($usable, '0') <= 0;
            $wanted = ($empty && $settings->auto_add_empty) || (! $empty && $replenish->isShort($item) && $settings->auto_add_low);
            if ($wanted && $replenish->addToShopping($item, $actor, null, true)) {
                $added++;
            }
        }

        return $added;
    }
}
