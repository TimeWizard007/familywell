<?php

namespace Modules\Vehicles;

use App\Models\User;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Spending\Currencies;
use Modules\Spending\Spend;

/**
 * Create, edit and delete standalone card usage. A linked vehicle fill is created only when a
 * vehicle, a valid volume and a valid mileage are all present. Optional measures stay null.
 */
final class FuelCardUsageService
{
    public static function create(FuelCard $card, array $data, User $actor): FuelCardUsageEntry
    {
        $entry = DB::transaction(function () use ($card, $data, $actor) {
            FuelRefuel::lockCards([(int) $card->id]);
            $payload = self::normalize($card, $data, null, $actor);
            $usage = FuelCardUsageEntry::query()->create($payload['row'] + FuelCardUsageIdempotencyContext::fields() + [
                'created_by' => $actor->id,
                'family_id' => (int) CurrentFamily::id(),
            ]);
            self::syncLinkAndSpend($usage->fresh(['card', 'vehicle']), $actor, $payload['create_expense'], $data);
            FuelRefuel::replayCards([(int) $card->id]);

            return $usage->fresh(['card', 'vehicle', 'fuelEntry']);
        });
        FuelCardAlerts::afterUsageChange($card->fresh());

        return $entry;
    }

    public static function update(FuelCardUsageEntry $usage, array $data, User $actor): FuelCardUsageEntry
    {
        $cardId = (int) $usage->fuel_card_id;
        $updated = DB::transaction(function () use ($usage, $data, $actor, $cardId) {
            FuelRefuel::lockCards([$cardId]);
            $usage = FuelCardUsageEntry::query()->whereKey($usage->id)->lockForUpdate()->firstOrFail();
            $card = FuelCard::query()->findOrFail($cardId);
            $payload = self::normalize($card, $data, $usage, $actor);
            $usage->update($payload['row']);
            self::syncLinkAndSpend($usage->fresh(['card', 'vehicle', 'fuelEntry']), $actor, $payload['create_expense'], $data);
            FuelRefuel::replayCards([$cardId]);

            return $usage->fresh(['card', 'vehicle', 'fuelEntry']);
        });
        FuelCardAlerts::afterUsageChange(FuelCard::query()->find($cardId));

        return $updated;
    }

    public static function delete(FuelCardUsageEntry $usage): void
    {
        $cardId = (int) $usage->fuel_card_id;
        DB::transaction(function () use ($usage, $cardId) {
            FuelRefuel::lockCards([$cardId]);
            $usage = FuelCardUsageEntry::query()->whereKey($usage->id)->lockForUpdate()->firstOrFail();
            $fillId = $usage->fuel_entry_id;
            $spendId = $usage->spend_id;
            $usage->delete();
            if ($fillId) {
                $fill = VehicleFuelEntry::query()->find($fillId);
                if ($fill) {
                    FuelRefuel::delete($fill, fromUsage: true);
                }
            } elseif ($spendId) {
                Spend::withoutGlobalScope('household')->whereKey($spendId)->first()?->delete();
            }
            FuelRefuel::replayCards([$cardId]);
        });
        FuelCardAlerts::afterUsageChange(FuelCard::query()->find($cardId));
    }

    public static function restore(FuelCardUsageEntry $usage): void
    {
        DB::transaction(function () use ($usage) {
            FuelRefuel::lockCards([(int) $usage->fuel_card_id]);
            $usage = FuelCardUsageEntry::withTrashed()->whereKey($usage->id)->lockForUpdate()->firstOrFail();
            $usage->restore();
            if ($usage->fuel_entry_id) {
                $fill = VehicleFuelEntry::withTrashed()->find($usage->fuel_entry_id);
                if ($fill?->trashed()) {
                    FuelRefuel::restore($fill, fromUsage: true);
                }
            } elseif ($usage->spend_id) {
                Spend::withoutGlobalScope('household')->onlyTrashed()->whereKey($usage->spend_id)->first()?->restore();
            }
            FuelRefuel::replayCards([(int) $usage->fuel_card_id]);
        });
    }

    public static function syncFromFill(VehicleFuelEntry $fill): void
    {
        $usage = FuelCardUsageEntry::query()->where('fuel_entry_id', $fill->id)->first();
        if (! $usage) {
            return;
        }
        $usage->update([
            'used_on' => $fill->filled_on?->toDateString(),
            'cost' => $fill->cost,
            'currency' => $fill->currency,
            'cost_minor' => $fill->cost_minor,
            'settled_money_minor' => $fill->settled_money_minor,
            'fx_rate' => $fill->fx_rate,
            'fx_status' => $fill->fx_status,
            'volume_unit' => $fill->volume_unit,
            'volume_quantity' => $fill->volume_quantity,
            'volume_nl' => $fill->volume_nl,
            'liters' => $fill->liters,
            'vehicle_id' => $fill->vehicle_id,
            'mileage' => $fill->mileage,
            'station' => $fill->station,
            'note' => $fill->note,
            'funding_source' => $fill->funding_source,
            'period_starts_on' => $fill->period_starts_on?->toDateString(),
        ]);
    }

    public static function deleteFromFill(VehicleFuelEntry $fill): void
    {
        $usage = FuelCardUsageEntry::query()->where('fuel_entry_id', $fill->id)->first();
        $usage?->delete();
    }

    public static function restoreFromFill(VehicleFuelEntry $fill): void
    {
        $usage = FuelCardUsageEntry::withTrashed()->where('fuel_entry_id', $fill->id)->first();
        $usage?->restore();
    }

    /**
     * @return array{row: array<string, mixed>, create_expense: bool}
     */
    public static function normalize(FuelCard $card, array $data, ?FuelCardUsageEntry $existing, User $actor): array
    {
        if (! FuelCardAccess::canUse($actor, $card)) {
            throw ValidationException::withMessages(['fuel_card_id' => 'Fuel card not found.']);
        }
        if ($card->isArchived()) {
            throw ValidationException::withMessages(['fuel_card_id' => 'Archived cards cannot record usage.']);
        }

        $usedOn = (string) $data['used_on'];
        $period = FuelCardPeriods::ensureContaining($card, $usedOn, (bool) ($data['confirm_historical'] ?? false));
        $moneyRequired = $period->money_limit_minor !== null;
        $volumeRequired = $period->volume_limit_nl !== null;
        $unlimited = ! $moneyRequired && ! $volumeRequired;

        $costMinor = self::optionalMinor($data['cost'] ?? null);
        $quantity = self::optionalQuantity($data['volume_quantity'] ?? $data['volume'] ?? null);
        if ($moneyRequired && $costMinor === null) {
            throw ValidationException::withMessages(['cost' => 'Amount is required for this card.']);
        }
        if ($volumeRequired && $quantity === null) {
            throw ValidationException::withMessages(['volume_quantity' => 'Volume is required for this card.']);
        }
        if ($unlimited && $costMinor === null && $quantity === null) {
            throw ValidationException::withMessages(['cost' => 'Enter an amount, a volume, or both.']);
        }

        $unit = $data['volume_unit'] ?? $existing?->volume_unit ?? $card->volume_unit ?? 'l';
        if ($quantity !== null && ! in_array($unit, FuelVolume::UNITS, true)) {
            throw ValidationException::withMessages(['volume_unit' => 'Unknown volume unit.']);
        }

        $volumeNl = null;
        $liters = null;
        $volumeUnit = null;
        $volumeQuantity = null;
        if ($quantity !== null) {
            $volumeNl = FuelVolume::toNanolitres($quantity, $unit);
            $liters = FuelVolume::fromNanolitres($volumeNl, 'l', 3);
            $volumeUnit = $unit;
            $volumeQuantity = $quantity;
        }

        $currency = null;
        $settled = null;
        $fxStatus = null;
        $fxRate = null;
        if ($costMinor !== null) {
            $currency = strtoupper((string) ($data['currency'] ?? $existing?->currency ?? $card->currency));
            if (! in_array($currency, Currencies::ALL, true)) {
                throw ValidationException::withMessages(['currency' => 'Unknown currency.']);
            }
            $manual = isset($data['settled_amount']) && $data['settled_amount'] !== '' && $data['settled_amount'] !== null
                ? FuelMoney::toMinor((string) $data['settled_amount'])
                : null;
            $resolved = FuelFx::resolve($costMinor, $currency, $card->currency, $usedOn, $manual);
            $fxStatus = $resolved['status'];
            $fxRate = $resolved['rate'];
            $settled = $resolved['money_minor'];
            if ($card->money_limit_minor !== null && $fxStatus === FuelFx::STATUS_UNRESOLVED) {
                throw ValidationException::withMessages([
                    'settled_amount' => 'A verified conversion or a settled amount in the card currency is required before this usage can be saved.',
                ]);
            }
        }

        $vehicle = null;
        $vehicleId = $data['vehicle_id'] ?? $existing?->vehicle_id ?? null;
        if ($vehicleId !== null && $vehicleId !== '') {
            $vehicle = Vehicle::query()->find((int) $vehicleId);
            if (! $vehicle) {
                throw ValidationException::withMessages(['vehicle_id' => 'Vehicle must belong to this family.']);
            }
        }

        $mileage = null;
        if ($vehicle && array_key_exists('mileage', $data) && $data['mileage'] !== null && $data['mileage'] !== '') {
            $mileage = (int) $data['mileage'];
            if ($mileage < 0) {
                throw ValidationException::withMessages(['mileage' => 'Mileage must be zero or positive.']);
            }
        } elseif ($vehicle && $existing && ! array_key_exists('mileage', $data)) {
            $mileage = $existing->mileage;
        }

        $funding = $card->funding_source === 'employer'
            ? VehicleFuelEntry::FUNDING_EMPLOYER_FUEL_CARD
            : VehicleFuelEntry::FUNDING_PERSONAL_FUEL_CARD;

        return [
            'create_expense' => self::wantsExpense($card, $data, $existing),
            'row' => [
                'fuel_card_id' => $card->id,
                'used_on' => $usedOn,
                'cost' => $costMinor !== null ? ((float) FuelMoney::fromMinor($costMinor)) : null,
                'currency' => $currency,
                'cost_minor' => $costMinor,
                'settled_money_minor' => $settled,
                'fx_rate' => $fxRate,
                'fx_status' => $fxStatus,
                'volume_unit' => $volumeUnit,
                'volume_quantity' => $volumeQuantity,
                'volume_nl' => $volumeNl,
                'liters' => $liters,
                'vehicle_id' => $vehicle?->id,
                'mileage' => $mileage,
                'station' => self::optionalText($data['station'] ?? null, 120),
                'note' => self::optionalText($data['note'] ?? null, 255),
                'funding_source' => $funding,
                'period_starts_on' => $period->starts_on->toDateString(),
            ],
        ];
    }

    public static function canLink(?int $vehicleId, mixed $volumeNl, mixed $mileage): bool
    {
        return $vehicleId !== null && $volumeNl !== null && (int) $volumeNl > 0 && $mileage !== null && $mileage !== '';
    }

    /** @param  array<string, mixed>  $data */
    private static function syncLinkAndSpend(FuelCardUsageEntry $usage, User $actor, bool $createExpense, array $data): void
    {
        $shouldLink = self::canLink($usage->vehicle_id, $usage->volume_nl, $usage->mileage);
        $fill = $usage->fuel_entry_id ? VehicleFuelEntry::query()->find($usage->fuel_entry_id) : null;

        if ($shouldLink) {
            $vehicle = Vehicle::query()->findOrFail($usage->vehicle_id);
            $fillData = [
                'filled_on' => $usage->used_on->toDateString(),
                'volume_quantity' => $usage->volume_quantity,
                'volume_unit' => $usage->volume_unit,
                'liters' => $usage->liters,
                'cost' => $usage->cost,
                'currency' => $usage->currency,
                'settled_amount' => $usage->settled_money_minor !== null ? FuelMoney::fromMinor((int) $usage->settled_money_minor) : null,
                'fuel_card_id' => $usage->fuel_card_id,
                'mileage' => $usage->mileage,
                'is_full_tank' => array_key_exists('is_full_tank', $data) ? (bool) $data['is_full_tank'] : ($fill?->is_full_tank ?? true),
                'station' => $usage->station,
                'note' => $usage->note,
                'create_expense' => $createExpense,
                'confirm_historical' => (bool) ($data['confirm_historical'] ?? false),
                'skip_spend_sync' => false,
            ];
            if ($fill && (int) $fill->vehicle_id === (int) $vehicle->id) {
                FuelRefuel::update($vehicle, $fill, $fillData, $actor);
            } else {
                if ($fill) {
                    FuelRefuel::delete($fill, fromUsage: true);
                }
                if ($usage->spend_id) {
                    Spend::withoutGlobalScope('household')->whereKey($usage->spend_id)->first()?->delete();
                    $usage->update(['spend_id' => null]);
                }
                $created = FuelRefuel::create($vehicle, $fillData, $actor);
                $usage->update(['fuel_entry_id' => $created->id]);
            }
            if ($usage->spend_id) {
                Spend::withoutGlobalScope('household')->whereKey($usage->spend_id)->first()?->delete();
                $usage->update(['spend_id' => null]);
            }

            return;
        }

        if ($fill) {
            FuelRefuel::delete($fill, fromUsage: true);
            $usage->update(['fuel_entry_id' => null]);
        }

        self::syncStandaloneSpend($usage->fresh(), $actor, $createExpense);
    }

    private static function syncStandaloneSpend(FuelCardUsageEntry $usage, User $actor, bool $createExpense): void
    {
        if (! $createExpense || ! $usage->cost_minor) {
            if ($usage->spend_id) {
                Spend::withoutGlobalScope('household')->whereKey($usage->spend_id)->first()?->delete();
                $usage->update(['spend_id' => null]);
            }

            return;
        }

        $amountMinor = $usage->settled_money_minor ?? $usage->cost_minor;
        $currency = $usage->card?->currency ?? $usage->currency;
        $where = $usage->station ?: ($usage->card?->name ?? 'Fuel');
        $note = trim('Fuel — '.$where);
        $amount = (float) FuelMoney::fromMinor((int) $amountMinor);
        $spentAt = $usage->used_on->toDateString();

        if ($usage->spend_id) {
            $spend = Spend::withoutGlobalScope('household')->withTrashed()->find($usage->spend_id);
            if ($spend) {
                if ($spend->trashed()) {
                    $spend->restore();
                }
                $event = $spend->event;
                $spend->update($event->buildSpend([
                    'amount' => $amount,
                    'currency' => $currency,
                    'spent_at' => $spentAt,
                    'category' => 'transport',
                    'note' => $note,
                ]));

                return;
            }
        }

        $spend = VehicleExpenses::recordCardUsage($actor, $amount, $note, $spentAt, $currency);
        if ($spend) {
            $usage->update(['spend_id' => $spend->id]);
        }
    }

    private static function wantsExpense(FuelCard $card, array $data, ?FuelCardUsageEntry $existing): bool
    {
        if ($card->funding_source === 'employer') {
            return false;
        }
        if (array_key_exists('create_expense', $data) && $data['create_expense'] !== null) {
            return (bool) $data['create_expense'];
        }
        if ($existing) {
            if ($existing->spend_id) {
                return true;
            }
            if ($existing->fuel_entry_id) {
                return VehicleExpenseLink::query()->where('fuel_entry_id', $existing->fuel_entry_id)->exists();
            }

            return false;
        }

        return $card->funding_source === 'personal';
    }

    private static function optionalMinor(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return FuelMoney::toMinor(str_replace(',', '.', (string) $value));
    }

    private static function optionalQuantity(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $quantity = FuelVolume::normalizeDecimal(str_replace(',', '.', (string) $value));
        if ((float) $quantity <= 0) {
            throw ValidationException::withMessages(['volume_quantity' => 'Fuel quantity must be greater than zero.']);
        }

        return $quantity;
    }

    private static function optionalText(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
