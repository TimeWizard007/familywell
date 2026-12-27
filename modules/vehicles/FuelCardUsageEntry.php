<?php

namespace Modules\Vehicles;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Spending\Spend;

/**
 * One recorded fuel-card usage. Distinct from a vehicle fill-up: vehicle, mileage, volume and
 * amount may be omitted when the card type allows it. Missing optional measures stay null.
 */
class FuelCardUsageEntry extends Model
{
    use BelongsToFamily;
    use SoftDeletes;

    protected $table = 'vehicles_fuel_card_usages';

    protected $fillable = [
        'family_id', 'fuel_card_id', 'used_on', 'cost', 'currency', 'cost_minor',
        'settled_money_minor', 'fx_rate', 'fx_status', 'volume_unit', 'volume_quantity',
        'volume_nl', 'liters', 'vehicle_id', 'mileage', 'station', 'note', 'funding_source',
        'period_starts_on', 'fuel_entry_id', 'spend_id', 'created_by',
        'idempotency_key', 'payload_hash',
    ];

    protected $casts = [
        'used_on' => 'date',
        'cost' => 'float',
        'cost_minor' => 'integer',
        'settled_money_minor' => 'integer',
        'volume_nl' => 'integer',
        'liters' => 'float',
        'mileage' => 'integer',
        'period_starts_on' => 'date',
    ];

    public function card(): BelongsTo
    {
        return $this->belongsTo(FuelCard::class, 'fuel_card_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function fuelEntry(): BelongsTo
    {
        return $this->belongsTo(VehicleFuelEntry::class, 'fuel_entry_id');
    }

    public function spend(): BelongsTo
    {
        return $this->belongsTo(Spend::class, 'spend_id')->withoutGlobalScope('household');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isLinkedRefuel(): bool
    {
        return $this->fuel_entry_id !== null;
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        $vehicleName = $this->vehicle
            ? trim(($this->vehicle->make ?? '').' '.($this->vehicle->model ?? ''))
            : null;

        return [
            'id' => $this->id,
            'kind' => $this->isLinkedRefuel() ? 'linked' : 'usage',
            'fuelCardId' => $this->fuel_card_id,
            'usedOn' => optional($this->used_on)->toDateString(),
            'filledOn' => optional($this->used_on)->toDateString(),
            'cost' => $this->cost,
            'costMinor' => $this->cost_minor,
            'currency' => $this->currency,
            'settledMoneyMinor' => $this->settled_money_minor,
            'fxRate' => $this->fx_rate,
            'fxStatus' => $this->fx_status,
            'volumeUnit' => $this->volume_unit,
            'volumeQuantity' => $this->volume_quantity,
            'volumeNl' => $this->volume_nl,
            'liters' => $this->liters,
            'vehicleId' => $this->vehicle_id,
            'vehicleName' => $vehicleName !== '' ? $vehicleName : null,
            'mileage' => $this->mileage,
            'isFullTank' => $this->isLinkedRefuel() ? (bool) $this->fuelEntry?->is_full_tank : null,
            'station' => $this->station,
            'note' => $this->note,
            'fundingSource' => $this->funding_source,
            'fuelEntryId' => $this->fuel_entry_id,
            'createdBy' => $this->created_by,
        ];
    }
}
