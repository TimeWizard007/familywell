<?php

namespace Modules\Inventory;

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Notifications\ChannelDeliveryResult;
use Modules\Notifications\ChannelLedger;
use Modules\Notifications\Notify;

/**
 * Per-recipient inventory notification ledger. Episode identity is distinct from reminder identity.
 * Device delivery is best-effort: tryPush success means the send path did not throw.
 */
final class InventoryNotifications
{
    public const CLAIM_TTL_MINUTES = 10;

    public const COOLDOWN_DAYS = 7;

    public static function evaluateFamily(int $familyId): int
    {
        if (! app(ModuleRegistry::class)->isEnabled('inventory', $familyId)) {
            return 0;
        }
        CurrentFamily::set($familyId);
        $family = Family::find($familyId);
        if (! $family) {
            return 0;
        }
        $settings = InventorySetting::current($familyId);
        $today = FamilyClock::today($familyId);
        $sent = 0;
        $products = InventoryProduct::query()->whereNull('archived_at')->get();
        foreach ($products as $product) {
            $sent += self::evaluateProduct($product, $settings, $family, $today);
        }
        InventoryNotificationEpisode::query()
            ->whereNull('closed_at')
            ->whereNotIn('product_id', $products->pluck('id')->all() ?: [0])
            ->update(['closed_at' => now()]);

        return $sent;
    }

    public static function retryFamily(int $familyId): int
    {
        if (! app(ModuleRegistry::class)->isEnabled('inventory', $familyId)) {
            return 0;
        }
        CurrentFamily::set($familyId);
        $family = Family::find($familyId);
        if (! $family) {
            return 0;
        }
        $cutoff = now()->subMinutes(self::CLAIM_TTL_MINUTES);
        $rows = InventoryNotificationDelivery::query()
            ->where(function ($q) use ($cutoff) {
                $q->where('status', InventoryNotificationDelivery::STATUS_FAILED)
                    ->orWhere(fn ($q) => $q->where('status', InventoryNotificationDelivery::STATUS_CLAIMED)->where('claimed_at', '<', $cutoff));
            })
            ->get();
        $sent = 0;
        foreach ($rows as $row) {
            $sent += self::retryDelivery($row, $family) ? 1 : 0;
        }

        return $sent;
    }

    public static function retryAll(): int
    {
        $sent = 0;
        $familyIds = InventoryNotificationDelivery::withoutGlobalScopes()
            ->whereIn('status', [InventoryNotificationDelivery::STATUS_FAILED, InventoryNotificationDelivery::STATUS_CLAIMED])
            ->distinct()
            ->pluck('family_id');
        $prior = CurrentFamily::id();
        try {
            foreach ($familyIds as $familyId) {
                $sent += self::retryFamily((int) $familyId);
            }
        } finally {
            $prior !== null ? CurrentFamily::set($prior) : CurrentFamily::forget();
        }

        $sent += InventoryAssetNotifications::retryAll();

        return $sent;
    }

    /** @return list<User> */
    public static function recipients(Family $family): array
    {
        return $family->members()->wherePivot('role', '!=', 'teen')->get()->all();
    }

    private static function evaluateProduct(InventoryProduct $product, InventorySetting $settings, Family $family, string $today): int
    {
        $facts = InventoryConditions::forProduct($product);
        $condition = InventoryConditions::notifyCondition($product, $settings);
        $episode = DB::transaction(function () use ($product, $settings, $today, $condition) {
            InventoryProduct::query()->where('id', $product->id)->lockForUpdate()->first();
            $open = InventoryNotificationEpisode::query()
                ->where('product_id', $product->id)
                ->whereNull('closed_at')
                ->lockForUpdate()
                ->get();
            foreach ($open as $row) {
                if ($condition === null || $row->condition !== $condition || ! $settings->notifies((string) $condition)) {
                    $row->update(['closed_at' => now()]);
                }
            }
            if ($condition === null || ! $settings->notifies($condition)) {
                return null;
            }
            $episode = InventoryNotificationEpisode::query()
                ->where('product_id', $product->id)
                ->where('condition', $condition)
                ->whereNull('closed_at')
                ->first();
            if (! $episode) {
                return self::openEpisode($product, $condition, $today);
            }
            if ($episode->last_notified_on !== null) {
                $elapsed = Carbon::parse($episode->last_notified_on->toDateString())->diffInDays(Carbon::parse($today));
                $currentSent = InventoryNotificationDelivery::query()
                    ->where('episode_id', $episode->id)
                    ->where('identity', $episode->identity())
                    ->where('status', InventoryNotificationDelivery::STATUS_SENT)
                    ->exists();
                if ($elapsed >= self::COOLDOWN_DAYS && $currentSent) {
                    $episode->update(['reminder_n' => (int) $episode->reminder_n + 1]);
                    $episode->refresh();
                }
            }

            return $episode;
        }, 3);

        if (! $episode instanceof InventoryNotificationEpisode) {
            return 0;
        }

        return self::deliverEpisode($product->fresh(), $episode->fresh(), $family, $today);
    }

    private static function deliverEpisode(InventoryProduct $product, InventoryNotificationEpisode $episode, Family $family, string $today): int
    {
        $facts = InventoryConditions::forProduct($product);
        $settings = InventorySetting::current((int) $product->family_id);
        if (InventoryConditions::notifyCondition($product, $settings) !== $episode->condition || $episode->closed_at !== null) {
            return 0;
        }
        $sent = 0;
        $identity = $episode->identity();
        foreach (self::recipients($family) as $user) {
            if (! self::stillEligible($user, $family, $product, $episode, $facts)) {
                continue;
            }
            $row = self::claim($product, $episode, $user, $identity);
            if (! $row || $row->status === InventoryNotificationDelivery::STATUS_SENT) {
                continue;
            }
            if ($row->status === InventoryNotificationDelivery::STATUS_CLAIMED
                && $row->claimed_at
                && $row->claimed_at->gt(now()->subMinutes(self::CLAIM_TTL_MINUTES))
                && (int) $row->attempts > 1) {
                continue;
            }
            $sent += self::send($row, $user, $product, $episode, $facts) ? 1 : 0;
        }
        $anySent = InventoryNotificationDelivery::query()
            ->where('episode_id', $episode->id)
            ->where('identity', $identity)
            ->where('status', InventoryNotificationDelivery::STATUS_SENT)
            ->exists();
        if ($sent > 0) {
            $episode->update(['last_notified_on' => $today]);
        }

        return $sent;
    }

    private static function openEpisode(InventoryProduct $product, string $condition, string $today): InventoryNotificationEpisode
    {
        $legacy = null;
        if ($product->legacy_item_id) {
            $legacy = InventoryAlert::withoutGlobalScopes()
                ->where('inventory_item_id', $product->legacy_item_id)
                ->where('condition', $condition)
                ->first();
        }
        $episode = InventoryNotificationEpisode::query()->create([
            'family_id' => $product->family_id,
            'product_id' => $product->id,
            'condition' => $condition,
            'started_on' => $legacy?->last_notified_on?->toDateString() ?? $today,
            'reminder_n' => 0,
            'last_notified_on' => $legacy?->last_notified_on?->toDateString(),
            'closed_at' => null,
        ]);
        if ($legacy) {
            $family = Family::find($product->family_id);
            if ($family) {
                foreach (self::recipients($family) as $user) {
                    $keys = [
                        'product_id' => $product->id,
                        'recipient_id' => $user->id,
                        'identity' => $episode->identity(),
                    ];
                    if (InventoryNotificationDelivery::query()->where($keys)->exists()) {
                        continue;
                    }
                    try {
                        DB::transaction(fn () => InventoryNotificationDelivery::query()->create($keys + [
                            'family_id' => $product->family_id,
                            'episode_id' => $episode->id,
                            'condition' => $condition,
                            'status' => InventoryNotificationDelivery::STATUS_SENT,
                            'claim_token' => (string) Str::uuid(),
                            'attempts' => 1,
                            'claimed_at' => now(),
                            'sent_at' => now(),
                            'last_error' => null,
                        ]));
                    } catch (QueryException) {
                        // Unique identity already exists; PostgreSQL needs the insert in its own savepoint.
                    }
                }
            }
        }

        return $episode;
    }

    private static function claim(InventoryProduct $product, InventoryNotificationEpisode $episode, User $user, string $identity): ?InventoryNotificationDelivery
    {
        $token = (string) Str::uuid();
        $existing = InventoryNotificationDelivery::query()
            ->where('product_id', $product->id)
            ->where('recipient_id', $user->id)
            ->where('identity', $identity)
            ->first();
        if ($existing) {
            return self::reclaim($existing, $token);
        }

        try {
            // Nested transaction = PostgreSQL savepoint. A unique violation must not abort the outer test/request transaction.
            return DB::transaction(fn () => InventoryNotificationDelivery::query()->create([
                'family_id' => $product->family_id,
                'product_id' => $product->id,
                'recipient_id' => $user->id,
                'episode_id' => $episode->id,
                'condition' => $episode->condition,
                'identity' => $identity,
                'status' => InventoryNotificationDelivery::STATUS_CLAIMED,
                'claim_token' => $token,
                'attempts' => 1,
                'claimed_at' => now(),
            ]));
        } catch (QueryException) {
            $row = InventoryNotificationDelivery::query()
                ->where('product_id', $product->id)
                ->where('recipient_id', $user->id)
                ->where('identity', $identity)
                ->first();

            return $row ? self::reclaim($row, $token) : null;
        }
    }

    private static function reclaim(InventoryNotificationDelivery $row, string $token): ?InventoryNotificationDelivery
    {
        if ($row->status === InventoryNotificationDelivery::STATUS_SENT) {
            return $row;
        }
        $stale = $row->status === InventoryNotificationDelivery::STATUS_FAILED
            || ($row->status === InventoryNotificationDelivery::STATUS_CLAIMED && $row->claimed_at && $row->claimed_at->lt(now()->subMinutes(self::CLAIM_TTL_MINUTES)));
        if (! $stale) {
            return null;
        }
        InventoryNotificationDelivery::query()
            ->where('id', $row->id)
            ->where('claim_token', $row->claim_token)
            ->where('status', $row->status)
            ->update([
                'status' => InventoryNotificationDelivery::STATUS_CLAIMED,
                'claim_token' => $token,
                'attempts' => (int) $row->attempts + 1,
                'claimed_at' => now(),
                'last_error' => null,
            ]);

        return $row->fresh();
    }

    /**
     * @param  array{condition:?string,usable:?string,expired:string,expiringBatches:int,expiredBatches:int,unit:?string}  $facts
     */
    private static function send(InventoryNotificationDelivery $row, User $user, InventoryProduct $product, InventoryNotificationEpisode $episode, array $facts): bool
    {
        $family = Family::find($product->family_id);
        $facts = InventoryConditions::forProduct($product->fresh());
        if (! $family || ! self::stillEligible($user, $family, $product->fresh(), $episode->fresh(), $facts)) {
            self::fence($row, InventoryNotificationDelivery::STATUS_FAILED, 'ineligible');

            return false;
        }
        $locale = $user->locale ?: 'en';
        [$title, $body] = self::message($product, $episode->condition, $facts, $locale);
        if (! ChannelLedger::due($row)) {
            return false;
        }
        $result = Notify::deliver($user, 'inventory', $title, $body, '/m/inventory/products/'.$product->public_id, prior: ChannelLedger::prior($row));
        $ok = $result->stopped();
        self::fence(
            $row,
            $ok ? InventoryNotificationDelivery::STATUS_SENT : InventoryNotificationDelivery::STATUS_FAILED,
            $ok ? ($result->pushStatus === 'accepted' ? null : $result->lastPushError) : ($result->lastPushError ?: 'delivery_failed'),
            $ok,
            $result,
        );

        return $ok;
    }

    private static function retryDelivery(InventoryNotificationDelivery $row, Family $family): bool
    {
        $product = InventoryProduct::withTrashed()->find($row->product_id);
        $episode = InventoryNotificationEpisode::query()->find($row->episode_id);
        $user = User::find($row->recipient_id);
        if (! $product || ! $episode || ! $user) {
            self::fence($row, InventoryNotificationDelivery::STATUS_FAILED, 'missing');

            return false;
        }
        $facts = InventoryConditions::forProduct($product);
        if (! self::stillEligible($user, $family, $product, $episode, $facts)) {
            self::fence($row, InventoryNotificationDelivery::STATUS_FAILED, 'ineligible');

            return false;
        }
        $claimed = self::claim($product, $episode, $user, $row->identity);
        if (! $claimed || $claimed->status === InventoryNotificationDelivery::STATUS_SENT) {
            return false;
        }
        if ($claimed->claim_token !== $row->claim_token && $claimed->status === InventoryNotificationDelivery::STATUS_CLAIMED && (int) $claimed->attempts === (int) $row->attempts) {
            return false;
        }

        return self::send($claimed, $user, $product, $episode, $facts);
    }

    /**
     * @param  array{condition:?string,usable:?string,expired:string,expiringBatches:int,expiredBatches:int,unit:?string}  $facts
     */
    private static function stillEligible(User $user, Family $family, InventoryProduct $product, InventoryNotificationEpisode $episode, array $facts): bool
    {
        if ($episode->closed_at !== null) {
            return false;
        }
        if (! app(ModuleRegistry::class)->isEnabled('inventory', (int) $family->id)) {
            return false;
        }
        $member = $family->members()->where('users.id', $user->id)->first();
        if (! $member || ($member->pivot->role ?? '') === 'teen') {
            return false;
        }
        if (! $user->wantsPush('inventory')) {
            return false;
        }
        $settings = InventorySetting::current((int) $family->id);
        if (! $settings->notifies($episode->condition)) {
            return false;
        }
        if ($product->trashed() || $product->archived_at !== null) {
            return false;
        }

        return InventoryConditions::notifyCondition($product, $settings) === $episode->condition;
    }

    private static function fence(InventoryNotificationDelivery $row, string $status, ?string $error, bool $sent = false, ?ChannelDeliveryResult $result = null): void
    {
        InventoryNotificationDelivery::query()
            ->where('id', $row->id)
            ->where('claim_token', $row->claim_token)
            ->update([
                'status' => $status,
                'sent_at' => $sent ? now() : $row->sent_at,
                'last_error' => $error,
            ] + ($result ? ChannelLedger::stamp($result) : []));
    }

    /**
     * @param  array{condition:?string,usable:?string,expired:string,expiringBatches:int,expiredBatches:int,unit:?string}  $facts
     * @return array{0:string,1:string}
     */
    public static function message(InventoryProduct $product, string $condition, array $facts, string $locale): array
    {
        $usable = $facts['usable'] === null ? '' : ExactQty::trimScale(ExactQty::normalize($facts['usable']), 6);
        $title = Translations::get('inventory.notify_'.$condition.'_title', $locale);
        $count = $condition === 'expired' ? (int) $facts['expiredBatches'] : (int) $facts['expiringBatches'];
        $template = in_array($condition, ['expired', 'expiring'], true)
            ? Translations::choice('inventory.notify_'.$condition.'_body', $count, $locale)
            : Translations::get('inventory.notify_'.$condition.'_body', $locale);
        $body = strtr($template, [
            ':name' => $product->name,
            ':quantity' => $usable,
            ':unit' => (string) ($facts['unit'] ?? ''),
            ':expired' => (string) $facts['expiredBatches'],
            ':expiring' => (string) $facts['expiringBatches'],
            ':count' => (string) $count,
            ':days' => (string) InventoryConditions::STALE_AFTER_DAYS,
        ]);

        return [$title, $body];
    }
}
