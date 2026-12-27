<?php

namespace Modules\Vehicles;

/**
 * Period usage from standalone card usages and tagged vehicle fills. A linked usage/fill pair is
 * counted once, from the usage row. Original litres/cost stay on the source record. Unresolved
 * foreign-currency money is counted separately and is not treated as zero spend.
 */
final class FuelCardUsage
{
    /**
     * @return array{moneyUsedMinor:int, volumeUsedNl:int, unresolvedMoney:int}
     */
    public static function forPeriod(FuelCard $card, FuelCardPeriod $period): array
    {
        $start = $period->starts_on->toDateString();
        $end = $period->ends_on->toDateString();

        $usages = FuelCardUsageEntry::query()
            ->where('fuel_card_id', $card->id)
            ->whereBetween('used_on', [$start, $end])
            ->get(['volume_nl', 'cost_minor', 'currency', 'settled_money_minor', 'fx_rate', 'fx_status']);

        $linkedFillIds = FuelCardUsageEntry::query()
            ->where('fuel_card_id', $card->id)
            ->whereNotNull('fuel_entry_id')
            ->pluck('fuel_entry_id');

        $fills = VehicleFuelEntry::query()
            ->where('fuel_card_id', $card->id)
            ->whereBetween('filled_on', [$start, $end])
            ->when($linkedFillIds->isNotEmpty(), fn ($q) => $q->whereNotIn('id', $linkedFillIds))
            ->get(['volume_nl', 'cost_minor', 'currency', 'settled_money_minor', 'fx_rate', 'fx_status']);

        $money = 0;
        $volume = 0;
        $unresolved = 0;

        foreach ($usages as $usage) {
            if ($usage->volume_nl !== null) {
                $volume += (int) $usage->volume_nl;
            }
            $resolved = self::moneyMinorUsage($usage, $period->currency);
            if ($resolved === null) {
                if ($usage->cost_minor !== null || $usage->settled_money_minor !== null) {
                    $unresolved++;
                }

                continue;
            }
            $money += $resolved;
        }

        foreach ($fills as $fill) {
            if ($fill->volume_nl !== null) {
                $volume += (int) $fill->volume_nl;
            }

            $resolved = self::moneyMinor($fill, $period->currency);
            if ($resolved === null) {
                if ($fill->cost_minor !== null || $fill->settled_money_minor !== null) {
                    $unresolved++;
                }

                continue;
            }
            $money += $resolved;
        }

        return [
            'moneyUsedMinor' => $money,
            'volumeUsedNl' => $volume,
            'unresolvedMoney' => $unresolved,
        ];
    }

    public static function moneyMinor(VehicleFuelEntry $fill, string $cardCurrency): ?int
    {
        if ($fill->fx_status === FuelFx::STATUS_UNRESOLVED) {
            return null;
        }
        if ($fill->settled_money_minor !== null) {
            return (int) $fill->settled_money_minor;
        }
        if ($fill->cost_minor === null) {
            return 0;
        }
        if ($fill->currency === null || strtoupper((string) $fill->currency) === strtoupper($cardCurrency)) {
            return (int) $fill->cost_minor;
        }
        if ($fill->fx_status === FuelFx::STATUS_VERIFIED && $fill->fx_rate) {
            return FuelMoney::convertMinor((int) $fill->cost_minor, (string) $fill->fx_rate);
        }

        return null;
    }

    public static function moneyMinorUsage(FuelCardUsageEntry $usage, string $cardCurrency): ?int
    {
        if ($usage->cost_minor === null && $usage->settled_money_minor === null) {
            return 0;
        }
        if ($usage->fx_status === FuelFx::STATUS_UNRESOLVED) {
            return null;
        }
        if ($usage->settled_money_minor !== null) {
            return (int) $usage->settled_money_minor;
        }
        if ($usage->cost_minor === null) {
            return 0;
        }
        if ($usage->currency === null || strtoupper((string) $usage->currency) === strtoupper($cardCurrency)) {
            return (int) $usage->cost_minor;
        }
        if ($usage->fx_status === FuelFx::STATUS_VERIFIED && $usage->fx_rate) {
            return FuelMoney::convertMinor((int) $usage->cost_minor, (string) $usage->fx_rate);
        }

        return null;
    }
}
