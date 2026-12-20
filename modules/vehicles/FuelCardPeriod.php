<?php

namespace Modules\Vehicles;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FuelCardPeriod extends Model
{
    use BelongsToFamily;

    protected $table = 'vehicles_fuel_card_periods';

    protected $fillable = [
        'family_id', 'fuel_card_id', 'starts_on', 'ends_on',
        'billing_start_day', 'money_limit_minor', 'volume_limit_nl',
        'rollover_money', 'rollover_volume', 'currency', 'volume_unit', 'funding_source',
        'rollover_in_money_minor', 'rollover_in_volume_nl', 'closed_at',
    ];

    protected $casts = [
        'starts_on' => 'date',
        'ends_on' => 'date',
        'billing_start_day' => 'integer',
        'money_limit_minor' => 'integer',
        'volume_limit_nl' => 'integer',
        'rollover_money' => 'boolean',
        'rollover_volume' => 'boolean',
        'rollover_in_money_minor' => 'integer',
        'rollover_in_volume_nl' => 'integer',
        'closed_at' => 'datetime',
    ];

    public function card(): BelongsTo
    {
        return $this->belongsTo(FuelCard::class, 'fuel_card_id');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(FuelCardAdjustment::class, 'period_id')->orderBy('id');
    }

    public function containsDate(string $date): bool
    {
        $starts = $this->starts_on->toDateString();
        $ends = $this->ends_on->toDateString();

        return $date >= $starts && $date <= $ends;
    }

    /** @return array<string, mixed> */
    public function toPayload(?FuelCard $card = null): array
    {
        $card ??= $this->card;
        $usage = $card ? FuelCardUsage::forPeriod($card, $this) : [
            'moneyUsedMinor' => 0, 'volumeUsedNl' => 0, 'unresolvedMoney' => 0,
        ];
        $moneyAvailable = FuelCardRollover::available($this->money_limit_minor, (int) $this->rollover_in_money_minor);
        $volumeAvailable = FuelCardRollover::available($this->volume_limit_nl, (int) $this->rollover_in_volume_nl);

        return [
            'id' => $this->id,
            'startsOn' => $this->starts_on->toDateString(),
            'endsOn' => $this->ends_on->toDateString(),
            'billingStartDay' => (int) $this->billing_start_day,
            'currency' => $this->currency,
            'volumeUnit' => $this->volume_unit,
            'fundingSource' => $this->funding_source,
            'moneyLimitMinor' => $this->money_limit_minor,
            'volumeLimitNl' => $this->volume_limit_nl,
            'rolloverMoney' => (bool) $this->rollover_money,
            'rolloverVolume' => (bool) $this->rollover_volume,
            'rolloverInMoneyMinor' => (int) $this->rollover_in_money_minor,
            'rolloverInVolumeNl' => (int) $this->rollover_in_volume_nl,
            'moneyAvailableMinor' => $moneyAvailable,
            'volumeAvailableNl' => $volumeAvailable,
            'moneyUsedMinor' => $usage['moneyUsedMinor'],
            'volumeUsedNl' => $usage['volumeUsedNl'],
            'moneyRemainingMinor' => $moneyAvailable === null ? null : $moneyAvailable - $usage['moneyUsedMinor'],
            'volumeRemainingNl' => $volumeAvailable === null ? null : $volumeAvailable - $usage['volumeUsedNl'],
            'moneyOverspendMinor' => FuelCardRollover::overspend($moneyAvailable, $usage['moneyUsedMinor']),
            'volumeOverspendNl' => FuelCardRollover::overspend($volumeAvailable, $usage['volumeUsedNl']),
            'unresolvedMoney' => $usage['unresolvedMoney'],
            'closed' => $this->closed_at !== null,
        ];
    }
}
