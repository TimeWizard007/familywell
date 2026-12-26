<?php

namespace Modules\Vehicles;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One fuel fill-up (V1.1) — litres, optional cost, the odometer at the fill and whether the tank was
 * filled to full. Litres are ALWAYS stored metric (like distance in km); the family's unit_system only
 * changes how they're displayed (litres vs gallons, L/100km vs mpg — see VehicleUnits / lib/vehicles.ts).
 *
 * `is_full_tank` is the key to consumption: L/100km is measured between consecutive FULL-tank fills, so a
 * partial fill still records its litres but doesn't itself close a measurement segment (see FuelStats).
 */
class VehicleFuelEntry extends Model
{
    use BelongsToFamily;

    // 30-day trash (VehiclesTrash). Its mirrored Spend stays either way; the expense link's fuel_entry_id
    // only nulls out (FK) once trash:purge erases the fill.
    use SoftDeletes;

    protected $table = 'vehicles_fuel_entries';

    protected $fillable = [
        'vehicle_id', 'fuel_card_id', 'funding_source', 'filled_on', 'liters',
        'volume_unit', 'volume_quantity', 'volume_nl', 'cost', 'currency', 'cost_minor',
        'settled_money_minor', 'fx_rate', 'fx_status', 'operating_minor', 'operating_currency',
        'operating_fx_status', 'period_starts_on', 'mileage', 'is_full_tank',
        'station', 'note', 'created_by', 'family_id', 'idempotency_key', 'payload_hash',
    ];

    protected $casts = [
        'filled_on' => 'date',
        'liters' => 'float',
        'cost' => 'float',
        'mileage' => 'integer',
        'is_full_tank' => 'boolean',
        'volume_nl' => 'integer',
        'cost_minor' => 'integer',
        'settled_money_minor' => 'integer',
        'operating_minor' => 'integer',
        'period_starts_on' => 'date',
    ];

    public const FUNDING_PERSONAL_CASH = 'personal_cash';

    public const FUNDING_PERSONAL_CARD = 'personal_card';

    public const FUNDING_PERSONAL_FUEL_CARD = 'personal_fuel_card';

    public const FUNDING_EMPLOYER_FUEL_CARD = 'employer_fuel_card';

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function fuelCard(): BelongsTo
    {
        return $this->belongsTo(FuelCard::class, 'fuel_card_id');
    }

    public function expenseLink(): HasOne
    {
        return $this->hasOne(VehicleExpenseLink::class, 'fuel_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'vehicleId' => $this->vehicle_id,
            'filledOn' => optional($this->filled_on)->toDateString(),
            'liters' => $this->liters,
            'cost' => $this->cost,
            'mileage' => $this->mileage,
            'isFullTank' => $this->is_full_tank,
            'station' => $this->station,
            'note' => $this->note,
            'createdBy' => $this->created_by,
            'fuelCardId' => $this->fuel_card_id,
            'fundingSource' => $this->funding_source,
            'volumeUnit' => $this->volume_unit,
            'volumeQuantity' => $this->volume_quantity,
            'currency' => $this->currency,
            'costMinor' => $this->cost_minor,
            'settledMoneyMinor' => $this->settled_money_minor,
            'fxRate' => $this->fx_rate,
            'fxStatus' => $this->fx_status,
            'operatingMinor' => $this->operating_minor,
            'operatingCurrency' => $this->operating_currency,
            'operatingFxStatus' => $this->operating_fx_status,
        ];
    }
}
