<?php

namespace Modules\Vehicles;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Spending\Spend;

class FuelConversion extends Model
{
    use BelongsToFamily;

    protected $table = 'vehicles_fuel_conversions';

    protected $fillable = [
        'family_id', 'spend_id', 'fuel_entry_id', 'fuel_card_id', 'vehicle_id', 'actor_id',
        'created_fill', 'spend_was_household_excluded', 'spend_count_in_monthly_was_null',
        'spend_count_in_monthly_before', 'status', 'reversed_at',
    ];

    protected $casts = [
        'created_fill' => 'boolean',
        'spend_was_household_excluded' => 'boolean',
        'spend_count_in_monthly_was_null' => 'boolean',
        'spend_count_in_monthly_before' => 'boolean',
        'reversed_at' => 'datetime',
    ];

    public function spend(): BelongsTo
    {
        return $this->belongsTo(Spend::class, 'spend_id')->withoutGlobalScope('household');
    }

    public function fuelEntry(): BelongsTo
    {
        return $this->belongsTo(VehicleFuelEntry::class, 'fuel_entry_id');
    }
}
