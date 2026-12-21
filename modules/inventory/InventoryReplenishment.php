<?php

namespace Modules\Inventory;

use App\Events\ShoppingChanged;
use App\Models\User;
use App\Support\Realtime;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Shopping\Quantity;
use Modules\Shopping\SharedProductCategories;
use Modules\Shopping\ShoppingItem;
use Modules\Shopping\ShoppingList;
use Modules\Shopping\ShoppingShop;

/**
 * Inventory <-> Shopping loop after P3.
 *
 * Buying a linked line creates a purchase occurrence. Stock moves only through put-away or optional
 * automatic receipt of the actual purchased quantity. Replenishment uses usable + open + awaiting.
 */
class InventoryReplenishment
{
    public const LIST_NAME = 'Replenish';

    public function list(User $user): ShoppingList
    {
        $settings = InventorySetting::current();
        $list = $this->existingList($settings);

        if (! $list) {
            $list = ShoppingList::create(['name' => self::LIST_NAME, 'icon' => 'home', 'created_by' => $user->id]);
            $list->shares()->firstOrCreate(['user_id' => $user->id], ['role' => 'owner']);
            $list->setVisibility('family');
        }

        if ($settings->shopping_list_id !== $list->id) {
            $settings->forceFill(['shopping_list_id' => $list->id])->save();
        }

        return $list;
    }

    public function existingList(?InventorySetting $settings = null): ?ShoppingList
    {
        $settings ??= InventorySetting::current();

        $list = $settings->shopping_list_id ? ShoppingList::whereNull('archived_at')->find($settings->shopping_list_id) : null;

        return $list ?? ShoppingList::whereNull('archived_at')->where('name', self::LIST_NAME)->orderBy('id')->first();
    }

    public function addToShopping(InventoryItem $item, User $user, ?ShoppingList $destination = null, bool $automatic = false): ?ShoppingItem
    {
        return DB::transaction(function () use ($item, $user, $destination, $automatic) {
            if ($item->shopping_item_id) {
                ShoppingItem::query()->where('id', $item->shopping_item_id)->lockForUpdate()->first();
            }
            $product = $item->product_id
                ? InventoryProduct::query()->where('id', $item->product_id)->lockForUpdate()->first()
                : InventoryProduct::query()->where('legacy_item_id', $item->id)->lockForUpdate()->first();
            if ($product) {
                DB::table('inventory_products')->where('id', $product->id)->lockForUpdate()->first();
            }
            $item->refresh();

            if ($item->shopping_item_id !== null) {
                $existing = ShoppingItem::find($item->shopping_item_id);
                if ($existing && ! $existing->bought) {
                    return $existing;
                }
                $item->forceFill(['shopping_item_id' => null])->save();
            }

            $coverage = $this->coverage($item, $automatic ? null : $user, $automatic);
            if ($coverage['unknownOpen']) {
                return null;
            }
            if (ExactQty::compare($coverage['need'], '0') <= 0) {
                return null;
            }

            $list = $destination ?? $this->list($user);
            ShoppingList::query()->where('id', $list->id)->lockForUpdate()->first();
            $duplicate = ShoppingItem::activeDuplicate($list, $item->name);
            if ($duplicate && ! $duplicate->inventory_product_id) {
                if (! $automatic) {
                    throw ValidationException::withMessages([
                        'name' => Translations::get('inventory.replenish_duplicate'),
                    ]);
                }

                return null;
            }

            ShoppingShop::ensure($item->shop);
            $purchase = $this->purchaseSuggestion($item, $product, $coverage['need']);
            $category = $product?->category ?: $item->category;

            $shoppingItem = $list->items()->create([
                'name' => $item->name,
                'quantity' => $purchase['label'],
                'quantity_amount' => $purchase['amount'],
                'quantity_unit' => $purchase['unit'],
                'quantity_mode' => $purchase['amount'] ? Quantity::STRUCTURED : null,
                'note' => Translations::get('inventory.replenish_note'),
                'store' => $item->shop ?: null,
                'created_by' => $user->id,
                'inventory_product_id' => $product?->id,
                'department' => SharedProductCategories::shoppingDepartment((int) CurrentFamily::id(), $category),
            ]);
            if ($purchase['amount']) {
                $shoppingItem->quantityIntent = Quantity::STRUCTURED;
                $shoppingItem->save();
            }

            $item->forceFill(['shopping_item_id' => $shoppingItem->id])->save();

            Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));

            return $shoppingItem;
        });
    }

    public function addAllLow(User $user): int
    {
        $added = 0;
        foreach ($this->replenishable() as $item) {
            if ($item->shopping_item_id !== null) {
                continue;
            }
            try {
                if ($this->addToShopping($item, $user)) {
                    $added++;
                }
            } catch (ValidationException) {
                continue;
            }
        }

        return $added;
    }

    /**
     * Purchase no longer tops stock up to target. Occurrence identity is persisted with the shopping
     * transition; this listener only recovers, clears the open link, and may auto-receive.
     */
    public function onShoppingItemBought(ShoppingItem $item): void
    {
        InventoryPurchases::recover((int) $item->family_id);

        $inventoryItem = InventoryItem::where('shopping_item_id', $item->id)->first();
        if ($inventoryItem) {
            $inventoryItem->forceFill(['shopping_item_id' => null])->save();
        }
    }

    public function replenishable()
    {
        return InventoryItem::query()
            ->where('auto_replenish', true)
            ->get()
            ->filter(fn (InventoryItem $i) => $this->isShort($i));
    }

    public function isShort(InventoryItem $item): bool
    {
        $product = $this->product($item);
        if (! $product || $product->stock_state !== 'counted' || InventoryTracking::isAsset($product)) {
            return false;
        }
        $usable = InventoryStock::usable($product) ?? '0';
        $min = ExactQty::fromDb($product->min_quantity ?? $item->getRawOriginal('min_quantity')) ?? '0';
        if (ExactQty::compare($usable, '0') <= 0) {
            return true;
        }

        return ExactQty::compare($min, '0') === 1 && ExactQty::compare($usable, $min) <= 0;
    }

    /** @return array{usable:string,open:string,awaiting:string,cover:string,need:string,unknownOpen:bool} */
    public function coverage(InventoryItem $item, ?User $actor = null, bool $familyVisibleOnly = false): array
    {
        $product = $this->product($item);
        $usable = $product ? (InventoryStock::usable($product) ?? '0') : ($item->authoritativeQuantity() ?? '0');
        $open = '0';
        $unknownOpen = false;
        $awaiting = '0';

        if ($product) {
            foreach ($this->openLinkedLines($product, $actor, $familyVisibleOnly) as $line) {
                $converted = $this->lineStock($product, $line);
                if ($converted === null) {
                    $unknownOpen = true;

                    continue;
                }
                $open = ExactQty::add($open, $converted);
            }
            $awaitingQty = $this->awaiting($product);
            if ($awaitingQty === null) {
                $unknownOpen = true;
                $awaiting = '0';
            } else {
                $awaiting = $awaitingQty;
            }
        }

        $cover = ExactQty::add(ExactQty::add($usable, $open), $awaiting);
        $need = $this->need($item, $product, $usable, $cover);

        return compact('usable', 'open', 'awaiting', 'cover', 'need', 'unknownOpen');
    }

    public function evaluateProduct(InventoryProduct $product): void
    {
        $item = $product->legacy_item_id ? InventoryItem::query()->find($product->legacy_item_id) : null;
        if (! $item || ! $item->auto_replenish) {
            return;
        }
        unset($item);
    }

    /** @return Collection<int, ShoppingItem> */
    private function openLinkedLines(InventoryProduct $product, ?User $actor, bool $familyVisibleOnly): Collection
    {
        $legacyIds = InventoryItem::query()
            ->where('product_id', $product->id)
            ->whereNotNull('shopping_item_id')
            ->pluck('shopping_item_id');
        $lines = ShoppingItem::query()
            ->where('bought', false)
            ->where(function ($q) use ($product, $legacyIds) {
                $q->where('inventory_product_id', $product->id);
                if ($legacyIds->isNotEmpty()) {
                    $q->orWhereIn('id', $legacyIds);
                }
            })
            ->with('list')
            ->get();

        return $lines->filter(function (ShoppingItem $line) use ($actor, $familyVisibleOnly) {
            $list = $line->list;
            if (! $list) {
                return false;
            }
            if ($familyVisibleOnly || ! $actor) {
                return $list->visibility() === 'family';
            }

            return app(ShareAccess::class)->canView($actor, $list);
        })->values();
    }

    private function awaiting(InventoryProduct $product): ?string
    {
        $sum = '0';
        $rows = InventoryShoppingOccurrence::query()
            ->where('product_id', $product->id)
            ->whereIn('status', ['pending', 'partial'])
            ->get();
        foreach ($rows as $row) {
            $remaining = $row->remainingQuantity();
            if ($remaining === null) {
                return null;
            }
            $sum = ExactQty::add($sum, $remaining);
        }

        return $sum;
    }

    public function preview(InventoryItem $item, ?User $actor = null): array
    {
        $coverage = $this->coverage($item, $actor);
        $product = $this->product($item);
        $purchase = $this->purchaseSuggestion($item, $product, $coverage['need']);

        return [...$coverage, 'purchase' => $purchase];
    }

    private function need(InventoryItem $item, ?InventoryProduct $product, string $usable, string $cover): string
    {
        if (! $this->isShort($item) && ! ($product && $product->stock_state === 'counted' && ExactQty::compare($usable, '0') <= 0)) {
            if (! $this->isShort($item)) {
                return '0';
            }
        }
        if (! $this->isShort($item)) {
            return '0';
        }
        $target = ExactQty::fromDb($product?->target_quantity ?? $item->getRawOriginal('target_quantity'));
        $min = ExactQty::fromDb($product?->min_quantity ?? $item->getRawOriginal('min_quantity')) ?? '0';
        if ($target !== null && ExactQty::compare($target, '0') === 1) {
            $need = ExactQty::sub($target, $cover);

            return ExactQty::isNegative($need) ? '0' : $need;
        }
        if (ExactQty::compare($min, '0') === 1) {
            $fallback = ExactQty::add($min, $min);
            $need = ExactQty::sub($fallback, $cover);

            return ExactQty::isNegative($need) ? '0' : $need;
        }
        $need = ExactQty::sub('1', $cover);

        return ExactQty::isNegative($need) ? '0' : $need;
    }

    /** @return array{amount:?string,unit:?string,label:?string} */
    private function purchaseSuggestion(InventoryItem $item, ?InventoryProduct $product, string $need): array
    {
        if (! $product) {
            return ['amount' => $need, 'unit' => InventoryPurchaseConversion::shoppingUnit($item->unit), 'label' => $need.' '.$item->unit];
        }
        $product->loadMissing(['defaultPackage.purchaseUnit', 'purchaseUnit', 'stockUnit']);
        $package = $product->defaultPackage;
        if ($package && ExactQty::compare(ExactQty::fromDb($package->stock_quantity) ?? '0', '0') === 1) {
            $factor = ExactQty::fromDb($package->stock_quantity) ?? '1';
            try {
                $raw = ExactQty::divExact($need, $factor, 6);
            } catch (\InvalidArgumentException) {
                $raw = $need;
            }
            $count = ($package->purchaseUnit?->kind === 'count' || ($product->purchaseUnit?->kind === 'count'))
                ? ExactQty::ceilCount($raw)
                : $raw;
            $unit = InventoryPurchaseConversion::shoppingUnit($package->purchaseUnit?->key ?? $product->purchaseUnit?->key ?? $item->unit);

            return ['amount' => $count, 'unit' => $unit, 'label' => $count.' '.$unit];
        }
        $unit = InventoryPurchaseConversion::shoppingUnit($product->purchaseUnit?->key ?? $product->stockUnit?->key ?? $item->unit);
        $factor = ExactQty::fromDb($product->purchase_to_stock);
        $amount = $need;
        if ($factor && ExactQty::compare($factor, '0') === 1 && $product->purchaseUnit) {
            try {
                $amount = ExactQty::divExact($need, $factor, (int) ($product->purchaseUnit->scale ?? 6));
            } catch (\InvalidArgumentException) {
                $amount = $need;
                $unit = $product->stockUnit?->key ?? $item->unit;
            }
            if ($product->purchaseUnit->kind === 'count') {
                $amount = ExactQty::ceilCount($amount);
            }
        }

        return ['amount' => $amount, 'unit' => $unit, 'label' => $amount.' '.$unit];
    }

    private function lineStock(InventoryProduct $product, ShoppingItem $line): ?string
    {
        $snap = InventoryPurchaseConversion::snapshot($line, $product);

        return $snap['purchased_stock_quantity'];
    }

    private function product(InventoryItem $item): ?InventoryProduct
    {
        if ($item->product_id) {
            return InventoryProduct::query()->find($item->product_id);
        }

        return InventoryProduct::query()->where('legacy_item_id', $item->id)->first();
    }
}
