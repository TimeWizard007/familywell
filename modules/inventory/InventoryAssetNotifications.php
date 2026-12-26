<?php

namespace Modules\Inventory;

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Notifications\ChannelDeliveryResult;
use Modules\Notifications\ChannelLedger;
use Modules\Notifications\Notify;

/**
 * Warranty and maintenance reminder delivery. Reuses claim/send/stamp with a durable identity.
 * Catch-up is bounded to seven family-local days. Overdue maintenance repeats at most once per ISO week.
 * Device delivery is best-effort: a crash between push and stamp can retry.
 */
final class InventoryAssetNotifications
{
    public const CLAIM_TTL_MINUTES = 10;

    public const CATCH_UP_DAYS = 7;

    /** @var array{sent:int,failed:int,retried:int,suppressed:int} */
    public static array $stats = ['sent' => 0, 'failed' => 0, 'retried' => 0, 'suppressed' => 0];

    public static function resetStats(): void
    {
        self::$stats = ['sent' => 0, 'failed' => 0, 'retried' => 0, 'suppressed' => 0];
    }

    public static function evaluateFamily(int $familyId): int
    {
        if (! InventoryAssetCare::schemaReady() || ! app(ModuleRegistry::class)->isEnabled('inventory', $familyId)) {
            return 0;
        }
        CurrentFamily::set($familyId);
        $family = Family::find($familyId);
        if (! $family) {
            return 0;
        }
        InventoryAssetReminders::seedFamily($familyId);
        self::seedOverdue($familyId);
        $today = FamilyClock::today($familyId);
        $catch = CarbonImmutable::parse($today)->subDays(self::CATCH_UP_DAYS)->toDateString();
        $sent = 0;
        $reminders = InventoryAssetReminder::query()->where('family_id', $familyId)->orderBy('id')->get();
        foreach ($reminders as $reminder) {
            $fire = CarbonImmutable::parse(optional($reminder->due_on)->toDateString())->subDays((int) $reminder->offset_days)->toDateString();
            if ((int) $reminder->offset_days >= 0 && ($fire > $today || $fire < $catch)) {
                continue;
            }
            $sent += self::deliverReminder($reminder, $family, $today);
        }

        return $sent;
    }

    public static function retryFamily(int $familyId): int
    {
        if (! self::schemaReady() || ! app(ModuleRegistry::class)->isEnabled('inventory', $familyId)) {
            return 0;
        }
        CurrentFamily::set($familyId);
        $family = Family::find($familyId);
        if (! $family) {
            return 0;
        }
        $cutoff = now()->subMinutes(self::CLAIM_TTL_MINUTES);
        $rows = InventoryAssetNotificationDelivery::query()
            ->where(function ($q) use ($cutoff) {
                $q->where('status', InventoryAssetNotificationDelivery::STATUS_FAILED)
                    ->orWhere(fn ($q) => $q->where('status', InventoryAssetNotificationDelivery::STATUS_CLAIMED)->where('claimed_at', '<', $cutoff));
            })
            ->get();
        $sent = 0;
        foreach ($rows as $row) {
            if (self::retryDelivery($row, $family)) {
                $sent++;
                self::$stats['retried']++;
            }
        }

        return $sent;
    }

    public static function retryAll(): int
    {
        if (! self::schemaReady()) {
            return 0;
        }
        $sent = 0;
        $familyIds = InventoryAssetNotificationDelivery::withoutGlobalScopes()
            ->whereIn('status', [InventoryAssetNotificationDelivery::STATUS_FAILED, InventoryAssetNotificationDelivery::STATUS_CLAIMED])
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

        return $sent;
    }

    public static function identity(InventoryAssetReminder $reminder): string
    {
        return $reminder->kind.':'.$reminder->subject_id.':'.$reminder->offset_days.':'.optional($reminder->due_on)->toDateString();
    }

    private static function seedOverdue(int $familyId): void
    {
        $settings = InventorySetting::current($familyId);
        if (! $settings->maintenance_remind_overdue || ! $settings->notify_maintenance) {
            return;
        }
        $today = FamilyClock::today($familyId);
        $week = CarbonImmutable::parse($today)->isoWeekYear.'-W'.str_pad((string) CarbonImmutable::parse($today)->isoWeek, 2, '0', STR_PAD_LEFT);
        InventoryAssetPlan::query()
            ->where('family_id', $familyId)
            ->whereNull('completed_at')
            ->whereDate('due_on', '<', $today)
            ->orderBy('id')
            ->each(function (InventoryAssetPlan $plan) use ($week, $today) {
                $asset = InventoryAsset::query()->find($plan->asset_id);
                if (! $asset || ! $asset->possessed()) {
                    return;
                }
                $subject = 'plan-'.$plan->id.'-'.$week;
                $existing = InventoryAssetReminder::query()
                    ->where('family_id', $plan->family_id)
                    ->where('kind', 'maintenance')
                    ->where('subject_id', $subject)
                    ->where('offset_days', -1)
                    ->whereDate('due_on', optional($plan->due_on)->toDateString())
                    ->first();
                if ($existing) {
                    return;
                }
                try {
                    InventoryAssetReminder::query()->create([
                        'family_id' => $plan->family_id,
                        'kind' => 'maintenance',
                        'subject_id' => $subject,
                        'offset_days' => -1,
                        'due_on' => optional($plan->due_on)->toDateString(),
                        'asset_id' => $asset->id,
                        'seeded_on' => $today,
                    ]);
                } catch (UniqueConstraintViolationException) {
                }
            });
    }

    private static function deliverReminder(InventoryAssetReminder $reminder, Family $family, string $today): int
    {
        $asset = InventoryAsset::query()->find($reminder->asset_id);
        if (! $asset || ! self::reminderCurrent($reminder, $asset, $today)) {
            self::$stats['suppressed']++;

            return 0;
        }
        $sent = 0;
        $identity = self::identity($reminder);
        foreach (InventoryNotifications::recipients($family) as $user) {
            if (! self::stillEligible($user, $family, $asset, $reminder, $today)) {
                continue;
            }
            $row = self::claim($reminder, $asset, $user, $identity);
            if (! $row || $row->status === InventoryAssetNotificationDelivery::STATUS_SENT) {
                continue;
            }
            if ($row->status === InventoryAssetNotificationDelivery::STATUS_SUPPRESSED) {
                continue;
            }
            if ($row->status === InventoryAssetNotificationDelivery::STATUS_CLAIMED
                && $row->claimed_at
                && $row->claimed_at->gt(now()->subMinutes(self::CLAIM_TTL_MINUTES))
                && (int) $row->attempts > 1) {
                continue;
            }
            if (self::send($row, $user, $asset, $reminder)) {
                $sent++;
            }
        }

        return $sent;
    }

    private static function reminderCurrent(InventoryAssetReminder $reminder, InventoryAsset $asset, string $today): bool
    {
        unset($today);
        if (! $asset->possessed()) {
            return false;
        }
        $settings = InventorySetting::current((int) $asset->family_id);
        if ($reminder->kind === 'warranty') {
            if (! $settings->notify_warranty) {
                return false;
            }
            $due = optional($asset->warranty_expires_on)->toDateString();

            return $due !== null && $due === optional($reminder->due_on)->toDateString();
        }
        if (! $settings->notify_maintenance) {
            return false;
        }
        if ((int) $reminder->offset_days === -1) {
            if (! $settings->maintenance_remind_overdue) {
                return false;
            }
            $planId = (int) preg_replace('/\D+/', '', explode('-', (string) $reminder->subject_id)[1] ?? '0');
            $plan = InventoryAssetPlan::query()->find($planId);

            return $plan && $plan->completed_at === null && optional($plan->due_on)->toDateString() === optional($reminder->due_on)->toDateString();
        }
        $planId = (int) str_replace('plan-', '', (string) $reminder->subject_id);
        $plan = InventoryAssetPlan::query()->find($planId);

        return $plan && $plan->completed_at === null && optional($plan->due_on)->toDateString() === optional($reminder->due_on)->toDateString();
    }

    private static function stillEligible(User $user, Family $family, InventoryAsset $asset, InventoryAssetReminder $reminder, string $today): bool
    {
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

        return self::reminderCurrent($reminder, $asset->fresh() ?? $asset, $today);
    }

    private static function claim(InventoryAssetReminder $reminder, InventoryAsset $asset, User $user, string $identity): ?InventoryAssetNotificationDelivery
    {
        $token = (string) Str::uuid();
        $existing = InventoryAssetNotificationDelivery::query()
            ->where('recipient_id', $user->id)
            ->where('identity', $identity)
            ->first();
        if ($existing) {
            return self::reclaim($existing, $token);
        }
        try {
            return DB::transaction(fn () => InventoryAssetNotificationDelivery::query()->create([
                'family_id' => $asset->family_id,
                'asset_id' => $asset->id,
                'reminder_id' => $reminder->id,
                'recipient_id' => $user->id,
                'kind' => $reminder->kind,
                'identity' => $identity,
                'status' => InventoryAssetNotificationDelivery::STATUS_CLAIMED,
                'claim_token' => $token,
                'attempts' => 1,
                'claimed_at' => now(),
            ]));
        } catch (QueryException) {
            $row = InventoryAssetNotificationDelivery::query()
                ->where('recipient_id', $user->id)
                ->where('identity', $identity)
                ->first();

            return $row ? self::reclaim($row, $token) : null;
        }
    }

    private static function reclaim(InventoryAssetNotificationDelivery $row, string $token): ?InventoryAssetNotificationDelivery
    {
        if (in_array($row->status, [InventoryAssetNotificationDelivery::STATUS_SENT, InventoryAssetNotificationDelivery::STATUS_SUPPRESSED], true)) {
            return $row;
        }
        $stale = $row->status === InventoryAssetNotificationDelivery::STATUS_FAILED
            || ($row->status === InventoryAssetNotificationDelivery::STATUS_CLAIMED && $row->claimed_at && $row->claimed_at->lt(now()->subMinutes(self::CLAIM_TTL_MINUTES)));
        if (! $stale) {
            return null;
        }
        InventoryAssetNotificationDelivery::query()
            ->where('id', $row->id)
            ->where('claim_token', $row->claim_token)
            ->where('status', $row->status)
            ->update([
                'status' => InventoryAssetNotificationDelivery::STATUS_CLAIMED,
                'claim_token' => $token,
                'attempts' => (int) $row->attempts + 1,
                'claimed_at' => now(),
                'last_error' => null,
            ]);

        return $row->fresh();
    }

    private static function send(InventoryAssetNotificationDelivery $row, User $user, InventoryAsset $asset, InventoryAssetReminder $reminder): bool
    {
        $family = Family::find($asset->family_id);
        $today = FamilyClock::today((int) $asset->family_id);
        if (! $family || ! self::stillEligible($user, $family, $asset->fresh() ?? $asset, $reminder->fresh() ?? $reminder, $today)) {
            self::fence($row, InventoryAssetNotificationDelivery::STATUS_SUPPRESSED, 'ineligible');
            self::$stats['suppressed']++;

            return false;
        }
        $locale = $user->locale ?: 'en';
        [$title, $body] = self::message($asset, $reminder, $locale);
        if (! ChannelLedger::due($row)) {
            return false;
        }
        $result = Notify::deliver($user, 'inventory', $title, $body, '/m/inventory/assets/'.$asset->public_id, prior: ChannelLedger::prior($row));
        $ok = $result->stopped();
        self::fence(
            $row,
            $ok ? InventoryAssetNotificationDelivery::STATUS_SENT : InventoryAssetNotificationDelivery::STATUS_FAILED,
            $ok ? ($result->pushStatus === 'accepted' ? null : $result->lastPushError) : ($result->lastPushError ?: 'delivery_failed'),
            $ok,
            $result,
        );
        self::$stats[$ok ? 'sent' : 'failed']++;

        return $ok;
    }

    private static function retryDelivery(InventoryAssetNotificationDelivery $row, Family $family): bool
    {
        $asset = InventoryAsset::query()->find($row->asset_id);
        $reminder = $row->reminder_id ? InventoryAssetReminder::query()->find($row->reminder_id) : null;
        $user = User::find($row->recipient_id);
        $today = FamilyClock::today((int) $family->id);
        if (! $asset || ! $reminder || ! $user || ! self::stillEligible($user, $family, $asset, $reminder, $today)) {
            self::fence($row, InventoryAssetNotificationDelivery::STATUS_SUPPRESSED, $asset && $user ? 'ineligible' : 'missing');
            self::$stats['suppressed']++;

            return false;
        }
        $claimed = self::claim($reminder, $asset, $user, $row->identity);
        if (! $claimed || in_array($claimed->status, [InventoryAssetNotificationDelivery::STATUS_SENT, InventoryAssetNotificationDelivery::STATUS_SUPPRESSED], true)) {
            return false;
        }

        return self::send($claimed, $user, $asset, $reminder);
    }

    private static function fence(InventoryAssetNotificationDelivery $row, string $status, ?string $error, bool $sent = false, ?ChannelDeliveryResult $result = null): void
    {
        InventoryAssetNotificationDelivery::query()
            ->where('id', $row->id)
            ->where('claim_token', $row->claim_token)
            ->update([
                'status' => $status,
                'sent_at' => $sent ? now() : $row->sent_at,
                'last_error' => $error,
            ] + ($result ? ChannelLedger::stamp($result) : []));
    }

    /** @return array{0:string,1:string} */
    public static function message(InventoryAsset $asset, InventoryAssetReminder $reminder, string $locale): array
    {
        $name = $asset->name ?: ($asset->product?->name ?: Translations::get('inventory.assets_title', $locale));
        if ($reminder->kind === 'warranty') {
            $title = Translations::get('inventory.notify_warranty_title', $locale);
            $body = strtr(Translations::get('inventory.notify_warranty_body', $locale), [
                ':name' => $name,
                ':date' => optional($reminder->due_on)->toDateString() ?? '',
                ':days' => (string) $reminder->offset_days,
            ]);

            return [$title, $body];
        }
        $overdue = (int) $reminder->offset_days === -1;
        $title = Translations::get($overdue ? 'inventory.notify_maintenance_overdue_title' : 'inventory.notify_maintenance_title', $locale);
        $body = strtr(Translations::get($overdue ? 'inventory.notify_maintenance_overdue_body' : 'inventory.notify_maintenance_body', $locale), [
            ':name' => $name,
            ':date' => optional($reminder->due_on)->toDateString() ?? '',
            ':days' => (string) max(0, (int) $reminder->offset_days),
        ]);

        return [$title, $body];
    }

    public static function schemaReady(): bool
    {
        return Schema::hasTable('inventory_asset_notification_deliveries');
    }
}
