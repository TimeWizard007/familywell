<?php

namespace Modules\Vehicles;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Spending\Currencies;
use Modules\Spending\Spend;

/**
 * Card-aware refuel lifecycle. Legacy no-card fills keep the previous write path.
 */
final class FuelRefuel
{
    public static function create(Vehicle $vehicle, array $data, User $actor): VehicleFuelEntry
    {
        $entry = DB::transaction(function () use ($vehicle, $data, $actor) {
            self::lockCards([(int) ($data['fuel_card_id'] ?? 0)]);
            $payload = self::normalize($vehicle, $data, null, $actor);
            $entry = $vehicle->fuelEntries()->create($payload['row'] + FuelFillIdempotencyContext::fields() + [
                'created_by' => $actor->id,
            ]);
            $vehicle->bumpMileage((int) $entry->mileage, $actor);
            if (empty($data['skip_spend_sync'])) {
                self::syncSpend($vehicle, $entry, $actor, $payload['create_expense']);
            }
            self::replayCards(array_filter([$entry->fuel_card_id]));

            return $entry->fresh();
        });
        if ($entry->fuel_card_id) {
            FuelCardAlerts::afterUsageChange(FuelCard::query()->find($entry->fuel_card_id));
        }

        return $entry;
    }

    public static function update(Vehicle $vehicle, VehicleFuelEntry $entry, array $data, User $actor): VehicleFuelEntry
    {
        if ($entry->fuel_card_id) {
            $existingCard = FuelCard::query()->find($entry->fuel_card_id);
            if ($existingCard && ! FuelCardAccess::canUse($actor, $existingCard)) {
                $data['fuel_card_id'] = $entry->fuel_card_id;
            }
        }
        $legacy = empty($data['fuel_card_id']) && ! $entry->fuel_card_id;
        if ($legacy) {
            $entry->update([
                'filled_on' => $data['filled_on'],
                'liters' => $data['liters'],
                'cost' => $data['cost'] ?? null,
                'mileage' => $data['mileage'],
                'is_full_tank' => $data['is_full_tank'] ?? true,
                'station' => $data['station'] ?? null,
                'note' => $data['note'] ?? null,
            ]);

            return $entry->fresh();
        }

        $beforeCards = array_filter([(int) $entry->fuel_card_id]);
        $updated = DB::transaction(function () use ($vehicle, $entry, $data, $actor, $beforeCards) {
            $afterCard = array_key_exists('fuel_card_id', $data)
                ? (int) ($data['fuel_card_id'] ?? 0)
                : (int) $entry->fuel_card_id;
            self::lockCards([...$beforeCards, $afterCard]);
            $entry = VehicleFuelEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $payload = self::normalize($vehicle, $data, $entry, $actor);
            $entry->update($payload['row']);
            if (empty($data['skip_spend_sync'])) {
                self::syncSpend($vehicle, $entry->fresh(), $actor, $payload['create_expense']);
            }
            self::replayCards(array_unique([...$beforeCards, (int) $entry->fuel_card_id]));
            FuelCardUsageService::syncFromFill($entry->fresh());

            return $entry->fresh();
        });
        foreach (array_unique([...$beforeCards, (int) $updated->fuel_card_id]) as $cardId) {
            if ($cardId) {
                FuelCardAlerts::afterUsageChange(FuelCard::query()->find($cardId));
            }
        }

        return $updated;
    }

    public static function delete(VehicleFuelEntry $entry, bool $fromUsage = false): void
    {
        DB::transaction(function () use ($entry, $fromUsage) {
            self::lockCards([(int) $entry->fuel_card_id]);
            $entry = VehicleFuelEntry::query()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $cardId = $entry->fuel_card_id;
            $link = VehicleExpenseLink::query()->where('fuel_entry_id', $entry->id)->first();
            $conversion = FuelConversion::query()->where('fuel_entry_id', $entry->id)->where('status', 'converted')->first();
            if (! $fromUsage) {
                FuelCardUsageService::deleteFromFill($entry);
            }
            $entry->delete();
            if ($link && ! $conversion) {
                Spend::withoutGlobalScope('household')->whereKey($link->spend_id)->first()?->delete();
            }
            self::replayCards(array_filter([(int) $cardId]));
        });
    }

    public static function restore(VehicleFuelEntry $entry, bool $fromUsage = false): void
    {
        DB::transaction(function () use ($entry, $fromUsage) {
            self::lockCards([(int) $entry->fuel_card_id]);
            $entry = VehicleFuelEntry::withTrashed()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $entry->restore();
            $link = VehicleExpenseLink::query()->where('fuel_entry_id', $entry->id)->first();
            $conversion = FuelConversion::query()->where('fuel_entry_id', $entry->id)->where('status', 'converted')->first();
            if ($link && ! $conversion) {
                Spend::withoutGlobalScope('household')->onlyTrashed()->whereKey($link->spend_id)->first()?->restore();
            }
            if (! $fromUsage) {
                FuelCardUsageService::restoreFromFill($entry);
            }
            self::replayCards(array_filter([(int) $entry->fuel_card_id]));
        });
    }

    /**
     * @return array{row: array<string, mixed>, create_expense: bool}
     */
    public static function normalize(Vehicle $vehicle, array $data, ?VehicleFuelEntry $existing, ?User $actor = null): array
    {
        $card = null;
        $cardId = array_key_exists('fuel_card_id', $data)
            ? $data['fuel_card_id']
            : $existing?->fuel_card_id;
        if (! empty($cardId)) {
            $card = FuelCard::query()->find($cardId);
            if (! $card) {
                throw ValidationException::withMessages(['fuel_card_id' => 'Fuel card not found.']);
            }
            $keepingExisting = $existing && (int) $existing->fuel_card_id === (int) $card->id;
            if ($actor && ! FuelCardAccess::canUse($actor, $card) && ! $keepingExisting) {
                throw ValidationException::withMessages(['fuel_card_id' => 'Fuel card not found.']);
            }
            if ($card->isArchived() && (! $existing || (int) $existing->fuel_card_id !== (int) $card->id)) {
                throw ValidationException::withMessages(['fuel_card_id' => 'Archived cards cannot be selected for refueling.']);
            }
        }

        $unit = $data['volume_unit'] ?? $card?->volume_unit ?? 'l';
        if (! in_array($unit, FuelVolume::UNITS, true)) {
            throw ValidationException::withMessages(['volume_unit' => 'Unknown volume unit.']);
        }
        $quantity = isset($data['volume_quantity']) && $data['volume_quantity'] !== ''
            ? (string) $data['volume_quantity']
            : (string) ($data['liters'] ?? $existing?->volume_quantity ?? $existing?->liters ?? '');
        if ($quantity === '' || (float) $quantity <= 0) {
            throw ValidationException::withMessages(['liters' => 'Fuel quantity must be greater than zero.']);
        }
        if (! isset($data['volume_quantity']) && ! isset($data['volume_unit'])) {
            $unit = 'l';
            $quantity = (string) $data['liters'];
        }

        $volumeNl = FuelVolume::toNanolitres($quantity, $unit);
        $liters = FuelVolume::fromNanolitres($volumeNl, 'l', 3);

        $carCurrency = VehicleExpenses::currency((int) $vehicle->family_id);
        $currency = strtoupper((string) ($data['currency'] ?? $card?->currency ?? $existing?->currency ?? $carCurrency));
        if (! in_array($currency, Currencies::ALL, true)) {
            throw ValidationException::withMessages(['currency' => 'Unknown currency.']);
        }

        $costMinor = null;
        $costMajor = $data['cost'] ?? null;
        if ($costMajor !== null && $costMajor !== '') {
            $costMinor = FuelMoney::toMinor((string) $costMajor);
        }

        $funding = $card
            ? ($card->funding_source === 'employer' ? VehicleFuelEntry::FUNDING_EMPLOYER_FUEL_CARD : VehicleFuelEntry::FUNDING_PERSONAL_FUEL_CARD)
            : ($data['funding_source'] ?? $existing?->funding_source);

        $settled = null;
        $fxStatus = null;
        $fxRate = null;
        if ($card && $costMinor !== null) {
            $manual = isset($data['settled_amount']) && $data['settled_amount'] !== ''
                ? FuelMoney::toMinor((string) $data['settled_amount'])
                : null;
            $resolved = FuelFx::resolve($costMinor, $currency, $card->currency, $data['filled_on'], $manual);
            $fxStatus = $resolved['status'];
            $fxRate = $resolved['rate'];
            $settled = $resolved['money_minor'];
            if ($card->money_limit_minor !== null && $fxStatus === FuelFx::STATUS_UNRESOLVED) {
                throw ValidationException::withMessages([
                    'settled_amount' => 'A verified conversion or a settled amount in the card currency is required before this fill can be saved.',
                ]);
            }
        } elseif ($costMinor !== null) {
            $settled = $currency === $carCurrency ? $costMinor : null;
            $fxStatus = $currency === $carCurrency ? FuelFx::STATUS_SAME : FuelFx::STATUS_UNRESOLVED;
        }

        $operating = self::operatingAmount($settled ?? $costMinor, $card?->currency ?? $currency, $carCurrency, $data['filled_on']);

        $periodStarts = null;
        if ($card) {
            $period = FuelCardPeriods::ensureContaining($card, $data['filled_on'], (bool) ($data['confirm_historical'] ?? false));
            $periodStarts = $period->starts_on->toDateString();
        }

        $createExpense = self::wantsExpense($card, $data, $existing);

        return [
            'create_expense' => $createExpense,
            'row' => [
                'filled_on' => $data['filled_on'],
                'liters' => $liters,
                'volume_unit' => $unit,
                'volume_quantity' => $quantity,
                'volume_nl' => $volumeNl,
                'cost' => $costMinor !== null ? ((float) FuelMoney::fromMinor($costMinor)) : null,
                'currency' => $costMinor !== null ? $currency : null,
                'cost_minor' => $costMinor,
                'settled_money_minor' => $settled,
                'fx_rate' => $fxRate,
                'fx_status' => $fxStatus,
                'operating_minor' => $operating['minor'],
                'operating_currency' => $operating['currency'],
                'operating_fx_status' => $operating['status'],
                'mileage' => $data['mileage'],
                'is_full_tank' => $data['is_full_tank'] ?? true,
                'station' => $data['station'] ?? null,
                'note' => $data['note'] ?? null,
                'fuel_card_id' => $card?->id,
                'funding_source' => $funding,
                'period_starts_on' => $periodStarts,
            ],
        ];
    }

    /** @return array{minor:?int, currency:string, status:?string} */
    public static function operatingAmount(?int $minor, string $from, string $to, string $date): array
    {
        if ($minor === null) {
            return ['minor' => null, 'currency' => $to, 'status' => null];
        }
        $resolved = FuelFx::resolve($minor, $from, $to, $date);
        if ($resolved['status'] === FuelFx::STATUS_UNRESOLVED) {
            return ['minor' => null, 'currency' => $to, 'status' => FuelFx::STATUS_UNRESOLVED];
        }

        return ['minor' => $resolved['money_minor'], 'currency' => $to, 'status' => $resolved['status']];
    }

    private static function wantsExpense(?FuelCard $card, array $data, ?VehicleFuelEntry $existing): bool
    {
        if ($card?->funding_source === 'employer') {
            return false;
        }
        if ($card?->funding_source === 'personal') {
            if (array_key_exists('create_expense', $data) && $data['create_expense'] !== null) {
                return (bool) $data['create_expense'];
            }

            return true;
        }

        return (bool) ($data['create_expense'] ?? false);
    }

    private static function syncSpend(Vehicle $vehicle, VehicleFuelEntry $entry, User $actor, bool $createExpense): void
    {
        $conversion = FuelConversion::query()->where('fuel_entry_id', $entry->id)->where('status', 'converted')->first();
        $link = VehicleExpenseLink::query()->where('fuel_entry_id', $entry->id)->first();

        if ($conversion) {
            $spend = Spend::withoutGlobalScope('household')->find($conversion->spend_id);
            if ($spend) {
                $exclude = $entry->funding_source === VehicleFuelEntry::FUNDING_EMPLOYER_FUEL_CARD;
                $spend->forceFill(['household_excluded' => $exclude])->save();
            }

            return;
        }

        if (! $createExpense || ! $entry->cost_minor) {
            if ($link) {
                Spend::withoutGlobalScope('household')->whereKey($link->spend_id)->first()?->delete();
            }

            return;
        }

        $amountMinor = $entry->settled_money_minor ?? $entry->cost_minor;
        $currency = $entry->fuel_card_id ? ($entry->fuelCard?->currency ?? $entry->currency) : ($entry->currency ?? VehicleExpenses::currency((int) $vehicle->family_id));
        $where = $entry->station ?: trim("{$vehicle->make} {$vehicle->model}");
        $note = trim('Fuel — '.$where);

        if ($link) {
            $spend = Spend::withoutGlobalScope('household')->withTrashed()->find($link->spend_id);
            if ($spend) {
                if ($spend->trashed()) {
                    $spend->restore();
                }
                $event = $spend->event;
                $spend->update($event->buildSpend([
                    'amount' => ((float) FuelMoney::fromMinor((int) $amountMinor)),
                    'currency' => $currency,
                    'spent_at' => $entry->filled_on->toDateString(),
                    'category' => 'transport',
                    'note' => $note,
                ]));

                return;
            }
        }

        VehicleExpenses::record(
            $vehicle,
            $actor,
            (float) FuelMoney::fromMinor((int) $amountMinor),
            $note,
            $entry->filled_on->toDateString(),
            null,
            null,
            $entry->id,
            null,
            $currency,
        );
    }

    /** @param  list<int>  $cardIds */
    public static function lockCards(array $cardIds): void
    {
        $ids = array_values(array_unique(array_filter($cardIds)));
        sort($ids);
        foreach ($ids as $id) {
            FuelCard::withoutGlobalScopes()->whereKey($id)->lockForUpdate()->first();
        }
    }

    /** @param  list<int>  $cardIds */
    public static function replayCards(array $cardIds): void
    {
        $ids = array_values(array_unique(array_filter($cardIds)));
        sort($ids);
        foreach ($ids as $id) {
            $card = FuelCard::withoutGlobalScopes()->find($id);
            if ($card) {
                FuelCardPeriods::replayRollover($card);
            }
        }
    }
}
