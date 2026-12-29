<?php

namespace Modules\Wallet;

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;
use Modules\Notifications\ChannelLedger;
use Modules\Notifications\Notify;

final class WalletReminders
{
    public const OFFSETS = [7, 1];

    public const SEND_FROM_HOUR = 8;

    public static function schemaReady(): bool
    {
        return Schema::hasTable('wallet_card_reminders') && Schema::hasColumn('wallet_cards', 'remind_expiry');
    }

    public static function sweep(bool $retryOnly = false): int
    {
        if (! self::schemaReady()) {
            return 0;
        }
        $sent = 0;
        $modules = app(ModuleRegistry::class);
        $prior = CurrentFamily::id();
        try {
            foreach (Family::query()->orderBy('id')->get() as $family) {
                if (! $modules->isEnabled('wallet', (int) $family->id)) {
                    continue;
                }
                CurrentFamily::set((int) $family->id);
                $sent += $retryOnly ? self::retryFamily($family) : self::notifyFamily($family);
            }
        } finally {
            if ($prior) {
                CurrentFamily::set((int) $prior);
            } else {
                CurrentFamily::forget();
            }
        }

        return $sent;
    }

    public static function notifyFamily(Family $family): int
    {
        if (FamilyClock::now((int) $family->id)->hour < self::SEND_FROM_HOUR) {
            return 0;
        }
        $today = FamilyClock::today((int) $family->id);
        $sent = 0;
        $cards = WalletCard::query()->whereNotNull('expires_on')->where('remind_expiry', true)->orderBy('id')->get();
        foreach ($cards as $card) {
            if (! self::stillOpen($card, $today)) {
                continue;
            }
            foreach (self::OFFSETS as $days) {
                $fire = CarbonImmutable::parse($card->expires_on->toDateString())->subDays($days)->toDateString();
                if ($fire !== $today) {
                    continue;
                }
                foreach (self::recipients($card) as $user) {
                    $sent += self::deliver($family, $card, $user, $days, false) ? 1 : 0;
                }
            }
        }

        return $sent + self::retryFamily($family);
    }

    public static function retryFamily(Family $family): int
    {
        $sent = 0;
        $rows = WalletCardReminder::query()
            ->where(function ($q) {
                $q->where('in_app_status', 'failed')
                    ->orWhere(function ($q) {
                        $q->where('push_status', 'temporary_failure')
                            ->where(function ($q) {
                                $q->whereNull('last_push_error')->orWhere('last_push_error', '!=', 'retry_exhausted');
                            });
                    });
            })
            ->orderBy('id')
            ->get();
        foreach ($rows as $row) {
            if (! ChannelLedger::due($row)) {
                continue;
            }
            $card = WalletCard::query()->find($row->wallet_card_id);
            $user = User::query()->find($row->user_id);
            if (! $card || ! $user) {
                $row->forceFill(['push_status' => 'skipped', 'last_push_error' => 'obsolete'])->save();

                continue;
            }
            $sent += self::deliver($family, $card, $user, (int) $row->days_before, true, $row) ? 1 : 0;
        }

        return $sent;
    }

    private static function deliver(Family $family, WalletCard $card, User $user, int $days, bool $retry, ?WalletCardReminder $existing = null): bool
    {
        $today = FamilyClock::today((int) $family->id);
        if (! self::eligible($family, $card, $user, $days, $today)) {
            if ($existing) {
                $existing->forceFill(['push_status' => 'skipped', 'last_push_error' => 'obsolete', 'sent_at' => $existing->sent_at ?? now()])->save();
            }

            return false;
        }

        $expires = $card->expires_on->toDateString();
        $row = $existing ?? WalletCardReminder::query()
            ->where('wallet_card_id', $card->id)
            ->where('user_id', $user->id)
            ->where('days_before', $days)
            ->whereDate('expires_on', $expires)
            ->first();
        if (! $row) {
            try {
                $row = WalletCardReminder::query()->create([
                    'wallet_card_id' => $card->id,
                    'user_id' => $user->id,
                    'days_before' => $days,
                    'expires_on' => $expires,
                    'family_id' => $family->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                $row = WalletCardReminder::query()
                    ->where('wallet_card_id', $card->id)
                    ->where('user_id', $user->id)
                    ->where('days_before', $days)
                    ->whereDate('expires_on', $expires)
                    ->firstOrFail();
            }
        }
        if (! $retry && $row->sent_at && $row->in_app_status === 'persisted' && $row->push_status !== 'temporary_failure') {
            return false;
        }

        $freshCard = WalletCard::query()->find($card->id);
        $freshUser = User::query()->find($user->id);
        if (! $freshCard || ! $freshUser || ! self::eligible($family, $freshCard, $freshUser, $days, $today)) {
            $row->forceFill(['push_status' => 'skipped', 'last_push_error' => 'obsolete'])->save();

            return false;
        }

        $locale = $freshUser->locale ?: 'en';
        $result = Notify::deliver(
            $freshUser,
            'wallet',
            Translations::get('wallet.reminder_title', $locale),
            Translations::get($days === 1 ? 'wallet.reminder_body_one' : 'wallet.reminder_body_week', $locale),
            '/m/wallet/'.$freshCard->id,
            prior: ChannelLedger::prior($row),
        );
        $row->forceFill(['sent_at' => now()] + ChannelLedger::stamp($result))->save();

        return $result->inAppPersisted();
    }

    /** @return list<User> */
    private static function recipients(WalletCard $card): array
    {
        $family = Family::query()->find($card->family_id);
        if (! $family) {
            return [];
        }

        return $family->members->filter(fn (User $user) => WalletCardAccess::canView($user, $card))->values()->all();
    }

    private static function eligible(Family $family, WalletCard $card, User $user, int $days, string $today): bool
    {
        if ((int) $card->family_id !== (int) $family->id) {
            return false;
        }
        if (! $family->members()->where('users.id', $user->id)->exists()) {
            return false;
        }
        if (! WalletCardAccess::canView($user, $card)) {
            return false;
        }
        if (! $card->remind_expiry || ! $card->expires_on) {
            return false;
        }
        if (! self::stillOpen($card, $today)) {
            return false;
        }
        $fire = CarbonImmutable::parse($card->expires_on->toDateString())->subDays($days)->toDateString();

        return $fire === $today || $fire < $today;
    }

    private static function stillOpen(WalletCard $card, string $today): bool
    {
        if ($card->trashed()) {
            return false;
        }
        if (in_array($card->status, ['redeemed', 'depleted'], true)) {
            return false;
        }

        return ! $card->isExpired($today);
    }
}
