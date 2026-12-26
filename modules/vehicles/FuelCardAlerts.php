<?php

namespace Modules\Vehicles;

use App\Models\Family;
use App\Models\User;
use App\Support\Modules\ModuleRegistry;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Tenancy\FamilyClock;
use App\Support\Translations;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Notifications\ChannelLedger;
use Modules\Notifications\Notify;

/**
 * Durable fuel-card allowance alerts. Ledger identities are consumed once per card, period,
 * recipient and axis. Device delivery is best-effort; a failed claim can retry.
 */
final class FuelCardAlerts
{
    public const CLAIM_TTL_MINUTES = 10;

    public static function afterUsageChange(?FuelCard $card): void
    {
        if (! $card || $card->isArchived() || ! $card->notify_enabled) {
            return;
        }
        $period = FuelCardPeriods::ensureCurrent($card);
        self::evaluatePeriod($card->fresh(), $period);
    }

    public static function tick(?string $today = null): int
    {
        $sent = 0;
        $cards = FuelCard::withoutGlobalScopes()->whereNull('archived_at')->get();
        foreach ($cards as $card) {
            if (! app(ModuleRegistry::class)->isEnabled('vehicles', (int) $card->family_id)) {
                continue;
            }
            CurrentFamily::set((int) $card->family_id);
            $asOf = $today ?? FamilyClock::today((int) $card->family_id);
            $period = FuelCardPeriods::ensureCurrent($card, $asOf);
            $sent += self::evaluatePeriod($card->fresh(), $period, $asOf);
            $sent += self::retryAbandoned($card);
        }

        return $sent;
    }

    public static function evaluatePeriod(FuelCard $card, FuelCardPeriod $period, ?string $today = null): int
    {
        if (! $card->notify_enabled) {
            return 0;
        }
        $today ??= FamilyClock::today((int) $card->family_id);
        $payload = $period->toPayload($card);
        $money = self::axisState($card, $payload, 'money');
        $volume = self::axisState($card, $payload, 'volume');
        $sent = 0;

        foreach (self::recipients($card) as $user) {
            $moneyIds = self::identitiesToConsume($money, $card, 'money');
            $volumeIds = self::identitiesToConsume($volume, $card, 'volume');
            $notifyMoney = self::highestEnabled($money, $card, 'money');
            $notifyVolume = self::highestEnabled($volume, $card, 'volume');

            $notifyIds = array_values(array_filter([
                $notifyMoney ? "money:{$notifyMoney}" : null,
                $notifyVolume ? "volume:{$notifyVolume}" : null,
            ]));
            foreach ([...$moneyIds, ...$volumeIds] as $identity) {
                $row = self::claim($card, $period, $user, $identity);
                // Lower crossed thresholds are consumed without a device push, so a later retry
                // cannot turn them into extra notifications.
                if ($row && $row->status === FuelCardAlert::STATUS_CLAIMED && ! in_array($identity, $notifyIds, true)) {
                    $row->update([
                        'status' => FuelCardAlert::STATUS_SENT,
                        'sent_at' => now(),
                        'last_error' => null,
                    ]);
                }
            }

            if ($notifyMoney || $notifyVolume) {
                $sent += self::deliverUsage($card, $period, $user, $payload, $notifyMoney, $notifyVolume) ? 1 : 0;
            }

            $renewal = $period->starts_on->toDateString();
            if ($card->notify_renewed && $today === $renewal) {
                $sent += self::deliverOnce($card, $period, $user, 'renewal', 'vehicles.fuel_card_notify_renewed_title', 'vehicles.fuel_card_notify_renewed_body', $payload) ? 1 : 0;
            }
            $pre = Carbon::parse($period->ends_on->toDateString())->addDay()->subDays(3)->toDateString();
            if ($card->notify_pre_renewal && $today === $pre) {
                $sent += self::deliverOnce($card, $period, $user, 'pre_renewal', 'vehicles.fuel_card_notify_pre_title', 'vehicles.fuel_card_notify_pre_body', $payload) ? 1 : 0;
            }
        }

        return $sent;
    }

    /** @return list<User> */
    public static function recipients(FuelCard $card): array
    {
        $family = Family::find($card->family_id);
        if (! $family) {
            return [];
        }
        $adults = $family->members()->wherePivot('role', '!=', 'teen')->get()
            ->filter(fn (User $user) => FuelCardAccess::canView($user, $card))
            ->values();
        if ($card->assigned_user_id) {
            $assigned = $adults->first(fn (User $user) => (int) $user->id === (int) $card->assigned_user_id);
            if ($assigned) {
                return [$assigned];
            }
        }

        return $adults->all();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{pct:?float, over:bool, used:int, remaining:?int, available:?int}
     */
    private static function axisState(FuelCard $card, array $payload, string $axis): array
    {
        if ($axis === 'money') {
            $available = $payload['moneyAvailableMinor'];
            $used = (int) $payload['moneyUsedMinor'];
            $remaining = $payload['moneyRemainingMinor'];
            $over = (int) $payload['moneyOverspendMinor'] > 0;
        } else {
            $available = $payload['volumeAvailableNl'];
            $used = (int) $payload['volumeUsedNl'];
            $remaining = $payload['volumeRemainingNl'];
            $over = (int) $payload['volumeOverspendNl'] > 0;
        }
        $pct = ($available !== null && $available > 0) ? ($used / $available) * 100 : null;

        return compact('pct', 'over', 'used', 'remaining', 'available');
    }

    /** @param  array{pct:?float, over:bool}  $state @return list<string> */
    private static function identitiesToConsume(array $state, FuelCard $card, string $axis): array
    {
        if ($state['pct'] === null) {
            return [];
        }
        $ids = [];
        if ($state['pct'] >= 80) {
            $ids[] = "{$axis}:80";
        }
        if ($state['pct'] >= 90) {
            $ids[] = "{$axis}:90";
        }
        if ($state['pct'] >= 100) {
            $ids[] = "{$axis}:100";
        }
        if ($state['over']) {
            $ids[] = "{$axis}:exceeded";
        }

        return $ids;
    }

    /** @param  array{pct:?float, over:bool}  $state */
    private static function highestEnabled(array $state, FuelCard $card, string $axis): ?string
    {
        if ($state['pct'] === null) {
            return null;
        }
        $candidates = [];
        if ($state['over'] && $card->notify_exceeded) {
            $candidates[] = 'exceeded';
        }
        if ($state['pct'] >= 100 && $card->notify_100) {
            $candidates[] = '100';
        }
        if ($state['pct'] >= 90 && $card->notify_90) {
            $candidates[] = '90';
        }
        if ($state['pct'] >= 80 && $card->notify_80) {
            $candidates[] = '80';
        }

        return $candidates[0] ?? null;
    }

    private static function claim(FuelCard $card, FuelCardPeriod $period, User $user, string $identity): ?FuelCardAlert
    {
        try {
            return DB::transaction(fn () => FuelCardAlert::withoutGlobalScopes()->create([
                'family_id' => $card->family_id,
                'fuel_card_id' => $card->id,
                'period_id' => $period->id,
                'recipient_id' => $user->id,
                'identity' => $identity,
                'status' => FuelCardAlert::STATUS_CLAIMED,
                'attempts' => 1,
                'claimed_at' => now(),
            ]));
        } catch (QueryException) {
            return FuelCardAlert::withoutGlobalScopes()
                ->where('fuel_card_id', $card->id)
                ->where('period_id', $period->id)
                ->where('recipient_id', $user->id)
                ->where('identity', $identity)
                ->first();
        }
    }

    private static function deliverUsage(FuelCard $card, FuelCardPeriod $period, User $user, array $payload, ?string $money, ?string $volume): bool
    {
        $pending = [];
        foreach (['money' => $money, 'volume' => $volume] as $axis => $level) {
            if (! $level) {
                continue;
            }
            $row = FuelCardAlert::withoutGlobalScopes()
                ->where('fuel_card_id', $card->id)
                ->where('period_id', $period->id)
                ->where('recipient_id', $user->id)
                ->where('identity', "{$axis}:{$level}")
                ->first();
            if ($row && $row->status !== FuelCardAlert::STATUS_SENT) {
                $pending[] = $row;
            }
        }
        if ($pending === []) {
            return false;
        }

        return self::sendUsageRows($card, $period, $user, $payload, $money, $volume, $pending);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<FuelCardAlert>  $rows
     */
    private static function sendUsageRows(FuelCard $card, FuelCardPeriod $period, User $user, array $payload, ?string $money, ?string $volume, array $rows): bool
    {
        $locale = $user->locale ?: 'en';
        $renewal = self::localizedDate(Carbon::parse($period->ends_on->toDateString())->addDay()->toDateString(), $locale);
        $parts = [];
        if ($money) {
            $parts[] = self::axisText($card, $payload, 'money', $money, $locale);
        }
        if ($volume) {
            $parts[] = self::axisText($card, $payload, 'volume', $volume, $locale);
        }
        $titleKey = ($money && $volume) ? 'vehicles.fuel_card_notify_combined_title' : 'vehicles.fuel_card_notify_title';
        $title = strtr(Translations::get($titleKey, $locale), [':card' => $card->name]);
        $body = implode(' ', $parts).' '.strtr(Translations::get('vehicles.fuel_card_notify_renewal', $locale), [':date' => $renewal]);

        return self::sendRows($rows, $user, $title, $body, '/m/vehicles/fuel-cards/'.$card->id);
    }

    private static function deliverOnce(FuelCard $card, FuelCardPeriod $period, User $user, string $identity, string $titleKey, string $bodyKey, array $payload): bool
    {
        $row = self::claim($card, $period, $user, $identity);
        if (! $row || $row->status === FuelCardAlert::STATUS_SENT) {
            return false;
        }

        return self::sendOnceRows($card, $period, $user, [$row], $titleKey, $bodyKey);
    }

    /** @param  list<FuelCardAlert>  $rows */
    private static function sendOnceRows(FuelCard $card, FuelCardPeriod $period, User $user, array $rows, string $titleKey, string $bodyKey): bool
    {
        $locale = $user->locale ?: 'en';
        $renewal = self::localizedDate(Carbon::parse($period->ends_on->toDateString())->addDay()->toDateString(), $locale);
        $title = strtr(Translations::get($titleKey, $locale), [':card' => $card->name]);
        $body = strtr(Translations::get($bodyKey, $locale), [
            ':card' => $card->name,
            ':date' => $renewal,
        ]);

        return self::sendRows($rows, $user, $title, $body, '/m/vehicles/fuel-cards/'.$card->id);
    }

    /** @param  list<FuelCardAlert>  $rows */
    private static function sendRows(array $rows, User $user, string $title, string $body, string $url): bool
    {
        $fresh = FuelCard::withoutGlobalScopes()->find($rows[0]->fuel_card_id ?? 0);
        if (! $fresh || ! FuelCardAccess::canView($user, $fresh)) {
            foreach ($rows as $row) {
                $row->update([
                    'status' => FuelCardAlert::STATUS_SENT,
                    'sent_at' => now(),
                    'last_error' => 'unauthorized_suppressed',
                ]);
            }

            return false;
        }
        $prior = ChannelLedger::prior($rows[0]);
        if (! ChannelLedger::due($rows[0])) {
            return false;
        }
        $result = Notify::deliver($user, 'fuel_cards', $title, $body, $url, prior: $prior);
        $ok = $result->stopped();
        foreach ($rows as $row) {
            $row->update([
                'status' => $ok ? FuelCardAlert::STATUS_SENT : FuelCardAlert::STATUS_FAILED,
                'sent_at' => $ok ? now() : null,
                'attempts' => (int) $row->attempts + 1,
                'last_error' => $ok ? ($result->pushStatus === 'accepted' ? null : $result->lastPushError) : ($result->lastPushError ?: 'delivery_failed'),
            ] + ChannelLedger::stamp($result));
        }

        return $ok;
    }

    private static function retryAbandoned(FuelCard $card): int
    {
        $cutoff = now()->subMinutes(self::CLAIM_TTL_MINUTES);
        $rows = FuelCardAlert::withoutGlobalScopes()
            ->where('fuel_card_id', $card->id)
            ->where(function ($q) use ($cutoff) {
                $q->where('status', FuelCardAlert::STATUS_FAILED)
                    ->orWhere(fn ($q) => $q->where('status', FuelCardAlert::STATUS_CLAIMED)->where('claimed_at', '<', $cutoff));
            })
            ->get();
        $eligible = collect(self::recipients($card))->keyBy('id');
        $sent = 0;
        foreach ($rows->groupBy(fn (FuelCardAlert $row) => $row->recipient_id.'|'.$row->period_id) as $group) {
            $first = $group->first();
            $user = $eligible->get($first->recipient_id);
            $period = FuelCardPeriod::withoutGlobalScopes()->find($first->period_id);
            if (! $user || ! $period || (int) $period->fuel_card_id !== (int) $card->id || (int) $period->family_id !== (int) $card->family_id) {
                continue;
            }
            $payload = $period->toPayload($card);
            $usage = [];
            $money = null;
            $volume = null;
            foreach ($group as $row) {
                if (str_starts_with($row->identity, 'money:')) {
                    $money = substr($row->identity, 6);
                    $usage[] = $row;
                } elseif (str_starts_with($row->identity, 'volume:')) {
                    $volume = substr($row->identity, 7);
                    $usage[] = $row;
                }
            }
            if ($usage !== []) {
                $sent += self::sendUsageRows($card, $period, $user, $payload, $money, $volume, $usage) ? 1 : 0;
            }
            foreach ($group as $row) {
                $once = match ($row->identity) {
                    'renewal' => ['vehicles.fuel_card_notify_renewed_title', 'vehicles.fuel_card_notify_renewed_body'],
                    'pre_renewal' => ['vehicles.fuel_card_notify_pre_title', 'vehicles.fuel_card_notify_pre_body'],
                    default => null,
                };
                if ($once) {
                    $sent += self::sendOnceRows($card, $period, $user, [$row], $once[0], $once[1]) ? 1 : 0;
                }
            }
        }

        return $sent;
    }

    private static function axisText(FuelCard $card, array $payload, string $axis, string $level, string $locale): string
    {
        if ($axis === 'money') {
            $used = self::moneyText((int) $payload['moneyUsedMinor'], $card->currency, $locale);
            $remain = $payload['moneyRemainingMinor'] === null ? '' : self::moneyText((int) $payload['moneyRemainingMinor'], $card->currency, $locale);
            $over = self::moneyText((int) $payload['moneyOverspendMinor'], $card->currency, $locale);
        } else {
            $unit = $card->volume_unit;
            $unitKey = $unit === 'us_gal' ? 'vehicles.fuel_card_unit_us' : ($unit === 'imp_gal' ? 'vehicles.fuel_card_unit_imp' : 'vehicles.fuel_card_unit_l');
            $unitLabel = Translations::get($unitKey, $locale);
            $used = self::volumeText((int) $payload['volumeUsedNl'], $unit, $locale).' '.$unitLabel;
            $remain = $payload['volumeRemainingNl'] === null ? '' : self::volumeText((int) $payload['volumeRemainingNl'], $unit, $locale).' '.$unitLabel;
            $over = self::volumeText((int) $payload['volumeOverspendNl'], $unit, $locale).' '.$unitLabel;
        }
        $key = $level === 'exceeded' ? 'vehicles.fuel_card_notify_exceeded' : 'vehicles.fuel_card_notify_threshold';

        return strtr(Translations::get($key, $locale), [
            ':axis' => Translations::get('vehicles.fuel_card_axis_'.$axis, $locale),
            ':level' => $level === 'exceeded' ? '' : $level.'%',
            ':used' => $used,
            ':remaining' => $remain,
            ':over' => $over,
        ]);
    }

    private static function moneyText(int $minor, string $currency, string $locale): string
    {
        $formatted = (new \NumberFormatter($locale, \NumberFormatter::CURRENCY))->formatCurrency($minor / 100, $currency);

        return is_string($formatted) ? $formatted : FuelMoney::fromMinor($minor).' '.$currency;
    }

    private static function volumeText(int $nl, string $unit, string $locale): string
    {
        $fmt = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
        $fmt->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, 0);
        $fmt->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 2);
        $formatted = $fmt->format((float) FuelVolume::fromNanolitres($nl, $unit, 2));

        return is_string($formatted) ? $formatted : FuelVolume::fromNanolitres($nl, $unit, 2);
    }

    private static function localizedDate(string $date, string $locale): string
    {
        return Carbon::parse($date)->locale($locale)->isoFormat('LL');
    }
}
