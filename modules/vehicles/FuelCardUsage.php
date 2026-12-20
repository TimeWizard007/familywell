<?php

namespace Modules\Vehicles;

/**
 * Period usage from non-trashed fills tagged with the card. Original litres/cost stay on the
 * fill; allowance math reads the integer columns when present. Unresolved foreign-currency
 * money is counted separately and is not treated as zero spend.
 */
final class FuelCardUsage
{
    /**
     * @return array{moneyUsedMinor:int, volumeUsedNl:int, unresolvedMoney:int}
     */
    public static function forPeriod(FuelCard $card, FuelCardPeriod $period): array
    {
        $fills = VehicleFuelEntry::query()
            ->where('fuel_card_id', $card->id)
            ->whereBetween('filled_on', [$period->starts_on->toDateString(), $period->ends_on->toDateString()])
            ->get(['volume_nl', 'cost_minor', 'currency', 'settled_money_minor', 'fx_rate', 'fx_status']);

        $money = 0;
        $volume = 0;
        $unresolved = 0;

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
}
