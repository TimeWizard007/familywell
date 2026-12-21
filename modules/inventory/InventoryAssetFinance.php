<?php

namespace Modules\Inventory;

use App\Events\InventoryChanged;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Realtime;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Spending\Mcp\SpendData;
use Modules\Spending\Spend;
use Modules\Spending\SpendEvent;
use Modules\Spending\SpendSetting;

/**
 * Optional links from an asset to an existing Spending record.
 * Linking never edits the spend. Private spend visibility is applied at read time.
 * Purchase price on the asset is descriptive acquisition information, not a second expense.
 */
final class InventoryAssetFinance
{
    public static function defaultCurrency(?int $familyId = null): string
    {
        $familyId ??= CurrentFamily::id();
        if ($familyId && app(ModuleRegistry::class)->isEnabled('spending', (int) $familyId) && class_exists(SpendSetting::class)) {
            return SpendSetting::defaultCurrency((int) $familyId) ?: InventoryMoney::fallbackCurrency();
        }

        return InventoryMoney::fallbackCurrency();
    }

    public static function spendingAvailable(?int $familyId = null): bool
    {
        $familyId ??= CurrentFamily::id();

        return $familyId
            && class_exists(Spend::class)
            && app(ModuleRegistry::class)->isEnabled('spending', (int) $familyId);
    }

    public static function links(InventoryAsset $asset, ?int $userId): array
    {
        if (! InventoryAssetCare::schemaReady() || ! self::spendingAvailable((int) $asset->family_id) || ! $userId) {
            return [];
        }
        $rows = InventoryAssetSpend::query()->where('asset_id', $asset->id)->orderBy('id')->get();
        $out = [];
        foreach ($rows as $row) {
            $spend = self::visibleSpend($userId, (int) $row->spend_id);
            if (! $spend) {
                $out[] = [
                    'linked' => true,
                    'visible' => false,
                    'missing' => ! Spend::includingExcluded()->where('id', $row->spend_id)->exists(),
                ];

                continue;
            }
            $out[] = [
                'linked' => true,
                'visible' => true,
                'id' => $spend->id,
                'amount' => $spend->amount,
                'currency' => $spend->currency,
                'note' => $spend->note,
                'store' => $spend->store,
                'spentAt' => optional($spend->spent_at)?->toDateString(),
                'listId' => $spend->spend_event_id,
                'listName' => $spend->event?->name,
                'allocatedAmount' => $row->allocated_amount,
                'shared' => InventoryAssetSpend::query()->where('spend_id', $spend->id)->count() > 1,
            ];
        }

        return $out;
    }

    public static function conversion(InventoryAsset $asset, ?int $userId): ?array
    {
        $row = InventoryAssetConversion::query()->where('asset_id', $asset->id)->first();
        if (! $row) {
            return null;
        }
        $visible = $userId && $row->spend_id ? self::visibleSpend($userId, (int) $row->spend_id) : null;

        return [
            'converted' => true,
            'spendId' => $visible?->id,
            'visible' => $visible !== null,
        ];
    }

    public static function picker(int $userId): array
    {
        if (! self::spendingAvailable()) {
            return [];
        }
        $eventIds = SpendEvent::query()->visibleTo($userId)->pluck('id');

        return Spend::query()->with('event')
            ->whereIn('spend_event_id', $eventIds)
            ->orderByDesc('spent_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (Spend $spend) => [
                'id' => $spend->id,
                'amount' => $spend->amount,
                'currency' => $spend->currency,
                'note' => $spend->note,
                'store' => $spend->store,
                'spentAt' => optional($spend->spent_at)?->toDateString(),
                'listName' => $spend->event?->name,
            ])->all();
    }

    public static function lists(int $userId): array
    {
        if (! self::spendingAvailable()) {
            return [];
        }

        return SpendEvent::query()->visibleTo($userId)->whereNull('archived_at')->orderBy('name')->get()
            ->map(fn (SpendEvent $event) => [
                'id' => $event->id,
                'name' => $event->name,
                'currency' => $event->currency,
                'categories' => $event->categoryKeys(),
            ])->all();
    }

    /** @param  array<string, mixed>  $input */
    public static function link(InventoryAsset $asset, array $input, User $user): array
    {
        if (! self::spendingAvailable((int) $asset->family_id)) {
            throw ValidationException::withMessages(['spend_id' => Translations::get('inventory.spending_unavailable')]);
        }
        $spend = self::visibleSpend((int) $user->id, (int) ($input['spend_id'] ?? 0), true);
        if (! $spend) {
            abort(404);
        }
        $allocated = array_key_exists('allocated_amount', $input) ? InventoryMoney::parse($input['allocated_amount'], 'allocated_amount') : null;
        DB::transaction(function () use ($asset, $spend, $allocated, $user) {
            $locked = InventoryAsset::query()->where('id', $asset->id)->lockForUpdate()->firstOrFail();
            $lockedSpend = Spend::query()->where('id', $spend->id)->lockForUpdate()->firstOrFail();
            if ($allocated !== null) {
                $others = (int) InventoryAssetSpend::query()
                    ->where('spend_id', $lockedSpend->id)
                    ->where('asset_id', '!=', $locked->id)
                    ->whereNotNull('allocated_amount')
                    ->lockForUpdate()
                    ->get()
                    ->sum('allocated_amount');
                if ($allocated < 0 || ($others + $allocated) > (int) $lockedSpend->amount) {
                    throw ValidationException::withMessages(['allocated_amount' => Translations::get('inventory.allocation_exceeds')]);
                }
            }
            InventoryAssetSpend::query()->updateOrCreate(
                ['family_id' => $locked->family_id, 'asset_id' => $locked->id, 'spend_id' => $lockedSpend->id],
                ['allocated_amount' => $allocated, 'created_by' => $user->id],
            );
        });
        InventoryAssetCare::payload($asset->fresh(['product', 'location']), $user->id);
        DB::afterCommit(fn () => Realtime::broadcast(new InventoryChanged((int) $asset->family_id)));

        return self::links($asset->fresh(), $user->id);
    }

    public static function unlink(InventoryAsset $asset, int $spendId, User $user): void
    {
        $spend = self::visibleSpend((int) $user->id, $spendId);
        if (! $spend && InventoryAssetSpend::query()->where('asset_id', $asset->id)->where('spend_id', $spendId)->exists()) {
            abort(404);
        }
        InventoryAssetSpend::query()->where('asset_id', $asset->id)->where('spend_id', $spendId)->delete();
    }

    /** @param  array<string, mixed>  $input */
    public static function convert(InventoryAsset $asset, array $input, User $user): array
    {
        if (! self::spendingAvailable((int) $asset->family_id)) {
            throw ValidationException::withMessages(['spend' => Translations::get('inventory.spending_unavailable')]);
        }
        $key = trim((string) ($input['idempotency_key'] ?? ''));
        if ($key === '') {
            throw ValidationException::withMessages(['idempotency_key' => Translations::get('inventory.idempotency_required')]);
        }

        return DB::transaction(function () use ($asset, $input, $user, $key) {
            $locked = InventoryAsset::query()->where('id', $asset->id)->lockForUpdate()->firstOrFail();
            $existing = InventoryAssetConversion::query()->where('asset_id', $locked->id)->lockForUpdate()->first();
            if ($existing) {
                return [
                    'replayed' => true,
                    'spendId' => self::visibleSpend($user->id, (int) $existing->spend_id)?->id,
                    'links' => self::links($locked, $user->id),
                ];
            }
            try {
                $reservation = InventoryAssetConversion::query()->create([
                    'family_id' => $locked->family_id,
                    'asset_id' => $locked->id,
                    'spend_id' => null,
                    'idempotency_key' => $key,
                    'created_by' => $user->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                $existing = InventoryAssetConversion::query()->where('asset_id', $locked->id)->first();

                return [
                    'replayed' => true,
                    'spendId' => $existing?->spend_id ? self::visibleSpend($user->id, (int) $existing->spend_id)?->id : null,
                    'links' => self::links($locked, $user->id),
                ];
            }
            $amountMajor = $input['amount'] ?? InventoryMoney::major($locked->purchase_amount);
            $amountMinor = InventoryMoney::parse($amountMajor, 'amount');
            if ($amountMinor === null || $amountMinor < 1) {
                throw ValidationException::withMessages(['amount' => Translations::get('inventory.spend_amount_required')]);
            }
            $currency = InventoryMoney::currency($input['currency'] ?? $locked->purchase_currency, 'currency') ?: self::defaultCurrency((int) $locked->family_id);
            $event = ! empty($input['list_id'])
                ? SpendData::event($user, $input['list_id'], edit: true)
                : SpendEvent::others($user);
            if (! $event) {
                abort(404);
            }
            [$spend] = SpendData::addExpense($user, $event, [
                'amount' => InventoryMoney::major($amountMinor),
                'currency' => $currency,
                'category' => $input['category'] ?? 'other',
                'payer_key' => $input['payer_key'] ?? 'u'.$user->id,
                'note' => $input['description'] ?? ($locked->name ?: $locked->product?->name),
                'store' => $input['store'] ?? $locked->seller,
                'spent_at' => $input['spent_at'] ?? optional($locked->purchased_on)?->toDateString() ?? FamilyClock::today($locked->family_id),
            ]);
            $reservation->update(['spend_id' => $spend->id]);
            InventoryAssetSpend::query()->firstOrCreate(
                ['family_id' => $locked->family_id, 'asset_id' => $locked->id, 'spend_id' => $spend->id],
                ['created_by' => $user->id],
            );

            return [
                'replayed' => false,
                'spendId' => $spend->id,
                'links' => self::links($locked->fresh(), $user->id),
            ];
        });
    }

    private static function visibleSpend(int $userId, int $spendId, bool $edit = false): ?Spend
    {
        if ($spendId < 1 || ! class_exists(SpendData::class)) {
            return null;
        }

        return SpendData::spend(User::query()->find($userId) ?? new User, $spendId, $edit);
    }
}
