<?php

namespace Modules\Inventory;

use App\Support\Tenancy\FamilyClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Warranty and maintenance reminder foundation.
 *
 * P4 seeds reminder rows from family-local dates and preference intervals.
 * It does not deliver push notifications. Delivery, retry and concurrency stay in P5.
 * Seeding never sends a catch-up flood for dates that already passed at migration time.
 */
final class InventoryAssetReminders
{
    public static function seedFamily(int $familyId): int
    {
        if (! InventoryAssetCare::schemaReady()) {
            return 0;
        }
        $count = 0;
        InventoryAsset::query()->where('family_id', $familyId)->whereNull('archived_at')->orderBy('id')->each(function (InventoryAsset $asset) use (&$count) {
            $count += self::seedAsset($asset);
        });

        return $count;
    }

    public static function seedAsset(InventoryAsset $asset): int
    {
        if (! InventoryAssetCare::schemaReady()) {
            return 0;
        }
        $settings = InventorySetting::current((int) $asset->family_id);
        $today = FamilyClock::today($asset->family_id);
        $owned = $asset->archived_at === null && InventoryTracking::possessed((string) $asset->status);
        $created = 0;
        if ($owned && $asset->warranty_expires_on) {
            foreach (self::offsets((string) $settings->warranty_remind_days, [30, 7]) as $days) {
                $created += self::remember($asset, 'warranty', 'asset-'.$asset->id, optional($asset->warranty_expires_on)->toDateString(), $days, $today);
            }
            if ($settings->warranty_remind_expiry_day) {
                $created += self::remember($asset, 'warranty', 'asset-'.$asset->id, optional($asset->warranty_expires_on)->toDateString(), 0, $today);
            }
        }
        if ($owned) {
            $plans = InventoryAssetPlan::query()->where('asset_id', $asset->id)->whereNull('completed_at')->get();
            foreach ($plans as $plan) {
                foreach (self::offsets((string) $settings->maintenance_remind_days, [7, 0]) as $days) {
                    $created += self::remember($asset, 'maintenance', 'plan-'.$plan->id, optional($plan->due_on)->toDateString(), $days, $today);
                }
            }
        }

        return $created;
    }

    /** @return list<int> */
    public static function offsets(string $raw, array $fallback): array
    {
        $parts = array_values(array_filter(array_map('intval', explode(',', $raw)), fn ($n) => $n >= 0 && $n <= 365));

        return $parts !== [] ? $parts : $fallback;
    }

    private static function remember(InventoryAsset $asset, string $kind, string $subject, ?string $due, int $offset, string $today): int
    {
        if (! $due) {
            return 0;
        }
        $fire = CarbonImmutable::parse($due)->subDays($offset)->toDateString();
        $catch = CarbonImmutable::parse($today)->subDays(7)->toDateString();
        if ($fire < $catch) {
            return 0;
        }
        $existing = InventoryAssetReminder::query()
            ->where('family_id', $asset->family_id)
            ->where('kind', $kind)
            ->where('subject_id', $subject)
            ->where('offset_days', $offset)
            ->whereDate('due_on', $due)
            ->first();
        if ($existing) {
            return 0;
        }
        try {
            InventoryAssetReminder::query()->create([
                'family_id' => $asset->family_id,
                'kind' => $kind,
                'subject_id' => $subject,
                'offset_days' => $offset,
                'due_on' => $due,
                'asset_id' => $asset->id,
                'seeded_on' => $today,
            ]);
        } catch (UniqueConstraintViolationException) {
            return 0;
        }

        return 1;
    }
}
