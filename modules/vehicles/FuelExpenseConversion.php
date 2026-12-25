<?php

namespace Modules\Vehicles;

use App\Models\User;
use App\Support\Sharing\ShareAccess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Spending\Spend;
use Modules\Spending\SpendEvent;

final class FuelExpenseConversion
{
    /** @return array<string, mixed> */
    public static function preview(array $data, User $actor): array
    {
        [$spend, $vehicle, $card] = self::resolve($data, $actor);
        $existingFill = self::existingFill($spend);
        $already = FuelConversion::query()->where('spend_id', $spend->id)->where('status', 'converted')->first();
        $period = $card->isArchived() ? null : FuelCardPeriods::ensureCurrent($card);
        $usage = $period?->toPayload($card);
        $quantity = $data['volume_quantity'] ?? $data['liters'] ?? $existingFill?->volume_quantity ?? $existingFill?->liters;
        $unit = $data['volume_unit'] ?? $existingFill?->volume_unit ?? $card->volume_unit;
        $addNl = $quantity ? FuelVolume::toNanolitres((string) $quantity, (string) $unit) : 0;
        $employer = $card->funding_source === 'employer';
        $addMinor = 0;
        $moneyFxUnresolved = false;
        if ($spend->currency === $card->currency) {
            $addMinor = (int) $spend->amount;
        } elseif (isset($data['settled_amount']) && $data['settled_amount'] !== '' && $data['settled_amount'] !== null) {
            $addMinor = FuelMoney::toMinor((string) $data['settled_amount']);
        } else {
            $moneyFxUnresolved = true;
        }

        return [
            'spend' => [
                'id' => $spend->id,
                'amount' => $spend->amount,
                'currency' => $spend->currency,
                'baseAmount' => $spend->base_amount,
                'date' => $spend->spent_at->toDateString(),
                'note' => $spend->note,
                'store' => $spend->store,
            ],
            'resultingFill' => [
                'vehicleId' => $vehicle->id,
                'fuelCardId' => $card->id,
                'filledOn' => $data['filled_on'] ?? $spend->spent_at->toDateString(),
                'volumeQuantity' => $quantity,
                'volumeUnit' => $unit,
                'createsFill' => $existingFill === null,
                'existingFillId' => $existingFill?->id,
            ],
            'allowance' => $usage ? [
                'moneyUsedMinor' => $usage['moneyUsedMinor'],
                'volumeUsedNl' => $usage['volumeUsedNl'],
                'moneyAvailableMinor' => $usage['moneyAvailableMinor'],
                'volumeAvailableNl' => $usage['volumeAvailableNl'],
                'projectedVolumeUsedNl' => $usage['volumeUsedNl'] + $addNl,
                'projectedMoneyUsedMinor' => $moneyFxUnresolved ? $usage['moneyUsedMinor'] : $usage['moneyUsedMinor'] + $addMinor,
                'moneyFxUnresolved' => $moneyFxUnresolved,
                'currency' => $card->currency,
            ] : null,
            'householdSpending' => [
                'currentlyExcluded' => (bool) $spend->household_excluded,
                'excludedAfter' => $employer,
                'amount' => $spend->amount,
                'currency' => $spend->currency,
            ],
            'vehicleId' => $vehicle->id,
            'fuelCardId' => $card->id,
            'fundingSource' => $card->funding_source,
            'alreadyConverted' => (bool) $already,
            'existingFillId' => $existingFill?->id,
            'createsFill' => $existingFill === null,
            'householdExcludedAfter' => $employer,
        ];
    }

    public static function convert(array $data, User $actor): FuelConversion
    {
        return DB::transaction(function () use ($data, $actor) {
            [$spend, $vehicle, $card] = self::resolve($data, $actor, lock: true, write: true);
            FuelRefuel::lockCards([(int) $card->id]);
            $existing = FuelConversion::query()->where('spend_id', $spend->id)->lockForUpdate()->first();
            if ($existing && $existing->status === 'converted') {
                return $existing;
            }

            $fill = self::existingFill($spend);
            $createdFill = false;
            if (! $fill && empty($data['mileage'])) {
                throw ValidationException::withMessages(['mileage' => 'Odometer is required to record the fill.']);
            }
            if (! $fill && empty($data['liters']) && empty($data['volume_quantity'])) {
                throw ValidationException::withMessages(['liters' => 'Fuel quantity is required to record the fill.']);
            }
            if (! $fill) {
                $fill = FuelRefuel::create($vehicle, [
                    'filled_on' => $data['filled_on'] ?? $spend->spent_at->toDateString(),
                    'liters' => $data['liters'] ?? null,
                    'volume_quantity' => $data['volume_quantity'] ?? $data['liters'] ?? null,
                    'volume_unit' => $data['volume_unit'] ?? 'l',
                    'cost' => FuelMoney::fromMinor((int) $spend->amount),
                    'currency' => $spend->currency,
                    'settled_amount' => $data['settled_amount'] ?? null,
                    'mileage' => $data['mileage'],
                    'is_full_tank' => $data['is_full_tank'] ?? true,
                    'station' => $data['station'] ?? $spend->store,
                    'note' => $spend->note,
                    'fuel_card_id' => $card->id,
                    'create_expense' => false,
                    'skip_spend_sync' => true,
                    'confirm_historical' => $data['confirm_historical'] ?? false,
                ], $actor);
                $createdFill = true;
            } else {
                FuelRefuel::update($vehicle, $fill, [
                    'filled_on' => $fill->filled_on->toDateString(),
                    'liters' => $fill->liters,
                    'volume_quantity' => $fill->volume_quantity ?? (string) $fill->liters,
                    'volume_unit' => $fill->volume_unit ?? 'l',
                    'cost' => $fill->cost,
                    'currency' => $fill->currency ?? $spend->currency,
                    'settled_amount' => $data['settled_amount'] ?? null,
                    'mileage' => $fill->mileage,
                    'is_full_tank' => $fill->is_full_tank,
                    'station' => $fill->station,
                    'note' => $fill->note,
                    'fuel_card_id' => $card->id,
                    'create_expense' => false,
                    'skip_spend_sync' => true,
                    'confirm_historical' => $data['confirm_historical'] ?? false,
                ], $actor);
                $fill = $fill->fresh();
            }

            $link = VehicleExpenseLink::query()->where('spend_id', $spend->id)->first();
            if ($link) {
                $link->update(['fuel_entry_id' => $fill->id, 'vehicle_id' => $vehicle->id]);
            } else {
                VehicleExpenseLink::create([
                    'vehicle_id' => $vehicle->id,
                    'spend_id' => $spend->id,
                    'fuel_entry_id' => $fill->id,
                ]);
            }

            $beforeExcluded = (bool) $spend->household_excluded;
            $beforeMonthlyNull = $spend->count_in_monthly === null;
            $beforeMonthly = $spend->count_in_monthly;
            if ($card->funding_source === 'employer') {
                $spend->forceFill(['household_excluded' => true])->save();
            }

            try {
                $row = $existing ?? new FuelConversion;
                $row->fill([
                    'family_id' => $spend->family_id,
                    'spend_id' => $spend->id,
                    'fuel_entry_id' => $fill->id,
                    'fuel_card_id' => $card->id,
                    'vehicle_id' => $vehicle->id,
                    'actor_id' => $actor->id,
                    'created_fill' => $createdFill,
                    'spend_was_household_excluded' => $beforeExcluded,
                    'spend_count_in_monthly_was_null' => $beforeMonthlyNull,
                    'spend_count_in_monthly_before' => $beforeMonthly,
                    'status' => 'converted',
                    'reversed_at' => null,
                ]);
                $row->save();
            } catch (QueryException $e) {
                $winner = FuelConversion::query()->where('spend_id', $spend->id)->first();
                if ($winner) {
                    return $winner;
                }
                throw $e;
            }

            FuelRefuel::replayCards([(int) $card->id]);

            return $row->fresh();
        });
    }

    public static function reverse(FuelConversion $conversion, User $actor): FuelConversion
    {
        return DB::transaction(function () use ($conversion, $actor) {
            $conversion = FuelConversion::query()->whereKey($conversion->id)->lockForUpdate()->firstOrFail();
            if ($conversion->status === 'reversed') {
                return $conversion;
            }

            $spend = Spend::withoutGlobalScope('household')->whereKey($conversion->spend_id)->firstOrFail();
            self::assertSpendAccess($spend, $actor, write: true);
            $card = FuelCard::query()->find($conversion->fuel_card_id);
            if ($card && ! FuelCardAccess::canUse($actor, $card)) {
                throw ValidationException::withMessages(['fuel_card_id' => 'Select an active fuel card.']);
            }
            $spend->forceFill([
                'household_excluded' => $conversion->spend_was_household_excluded,
                'count_in_monthly' => $conversion->spend_count_in_monthly_was_null ? null : $conversion->spend_count_in_monthly_before,
            ])->save();

            $fill = VehicleFuelEntry::withTrashed()->find($conversion->fuel_entry_id);
            if ($conversion->created_fill && $fill && ! $fill->trashed()) {
                FuelRefuel::delete($fill);
            } elseif ($fill) {
                $fill->update(['fuel_card_id' => null, 'funding_source' => null, 'period_starts_on' => null]);
                VehicleExpenseLink::query()->where('spend_id', $spend->id)->update(['fuel_entry_id' => $fill->id]);
            }

            $conversion->update(['status' => 'reversed', 'reversed_at' => now()]);
            FuelRefuel::replayCards([(int) $conversion->fuel_card_id]);

            return $conversion->fresh();
        });
    }

    /** @return array{0:Spend,1:Vehicle,2:FuelCard} */
    private static function resolve(array $data, User $actor, bool $lock = false, bool $write = false): array
    {
        $spendQuery = Spend::withoutGlobalScope('household')->whereKey($data['spend_id']);
        $spend = ($lock ? $spendQuery->lockForUpdate() : $spendQuery)->first();
        if (! $spend) {
            throw ValidationException::withMessages(['spend_id' => 'Expense not found.']);
        }
        self::assertSpendAccess($spend, $actor, $write);
        $vehicle = Vehicle::query()->find($data['vehicle_id']);
        if (! $vehicle) {
            throw ValidationException::withMessages(['vehicle_id' => 'Vehicle not found.']);
        }
        $card = FuelCard::query()->find($data['fuel_card_id']);
        if (! $card || $card->isArchived() || ! FuelCardAccess::canUse($actor, $card)) {
            throw ValidationException::withMessages(['fuel_card_id' => 'Select an active fuel card.']);
        }

        return [$spend, $vehicle, $card];
    }

    private static function assertSpendAccess(Spend $spend, User $actor, bool $write): void
    {
        $event = SpendEvent::query()->find($spend->spend_event_id);
        $access = app(ShareAccess::class);
        $allowed = $event && ($write ? $access->canEdit($actor, $event) : $access->canView($actor, $event));
        if (! $allowed) {
            throw ValidationException::withMessages(['spend_id' => 'Expense not found.']);
        }
    }

    private static function existingFill(Spend $spend): ?VehicleFuelEntry
    {
        $link = VehicleExpenseLink::query()->where('spend_id', $spend->id)->first();
        if ($link?->fuel_entry_id) {
            return VehicleFuelEntry::query()->find($link->fuel_entry_id);
        }

        return null;
    }
}
