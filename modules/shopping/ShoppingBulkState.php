<?php

namespace Modules\Shopping;

use App\Events\ShoppingChanged;
use App\Models\User;
use App\Support\Realtime;
use App\Support\Sharing\ShareAccess;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Sets bought on many shopping items in one transaction. Desired state, never a toggle:
// an already-bought item keeps its bought_at, and an already-active item stays active.
class ShoppingBulkState
{
    public const MAX = 100;

    public function __construct(private ShareAccess $access) {}

    /**
     * @param  list<int|string>  $ids
     */
    public function apply(User $user, array $ids, bool $bought, ?ShoppingList $list = null): void
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        if ($ids === []) {
            throw ValidationException::withMessages([
                'ids' => Translations::get('shopping.bulk_empty'),
            ]);
        }
        if (count($ids) > self::MAX) {
            throw ValidationException::withMessages([
                'ids' => str_replace(':count', (string) self::MAX, Translations::get('shopping.bulk_limit')),
            ]);
        }

        if ($list !== null) {
            abort_unless($this->access->roleFor($user, $list) !== null, 403);
        }

        $newlyBought = [];

        DB::transaction(function () use ($user, $ids, $bought, $list, &$newlyBought) {
            $live = ShoppingItem::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $known = ShoppingItem::withTrashed()->whereIn('id', $ids)->orderBy('id')->get()->keyBy('id');

            if ($live->count() !== count($ids)) {
                throw ValidationException::withMessages([
                    'ids' => Translations::get('shopping.bulk_stale'),
                ]);
            }

            foreach ($ids as $id) {
                $item = $live->get($id);
                $row = $known->get($id);
                if (! $item || ! $row || $row->trashed()) {
                    throw ValidationException::withMessages([
                        'ids' => Translations::get('shopping.bulk_stale'),
                    ]);
                }
                if ($list !== null && (int) $item->shopping_list_id !== (int) $list->id) {
                    throw ValidationException::withMessages([
                        'ids' => Translations::get('shopping.bulk_wrong_list'),
                    ]);
                }
                $itemList = $item->list;
                abort_unless($itemList && $this->access->roleFor($user, $itemList) !== null, 403);
            }

            foreach ($ids as $id) {
                $item = $live->get($id);
                if ((bool) $item->bought === $bought) {
                    continue;
                }
                $wasBought = (bool) $item->bought;
                $item->update(['bought' => $bought]);
                if ($bought && ! $wasBought) {
                    $newlyBought[] = [$item->fresh(), $wasBought];
                }
            }
        });

        foreach ($newlyBought as [$item, $wasBought]) {
            $item?->settleBought($wasBought, $user);
        }

        Realtime::broadcast(new ShoppingChanged((int) CurrentFamily::id()));
    }
}
