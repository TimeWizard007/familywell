<?php

namespace Modules\Vehicles;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FuelCard extends Model
{
    use BelongsToFamily;

    public const FUNDING = ['personal', 'employer'];

    public const VISIBILITIES = FuelCardAccess::VISIBILITIES;

    protected $table = 'vehicles_fuel_cards';

    protected $fillable = [
        'name', 'description', 'icon', 'color', 'assigned_user_id', 'vehicle_id', 'archived_at',
        'currency', 'volume_unit', 'funding_source', 'billing_start_day',
        'money_limit_minor', 'volume_limit_nl', 'rollover_money', 'rollover_volume',
        'notify_enabled', 'notify_80', 'notify_90', 'notify_100', 'notify_exceeded',
        'notify_renewed', 'notify_pre_renewal',
        'created_by', 'family_id', 'visibility',
    ];

    protected $casts = [
        'archived_at' => 'datetime',
        'billing_start_day' => 'integer',
        'money_limit_minor' => 'integer',
        'volume_limit_nl' => 'integer',
        'rollover_money' => 'boolean',
        'rollover_volume' => 'boolean',
        'notify_enabled' => 'boolean',
        'notify_80' => 'boolean',
        'notify_90' => 'boolean',
        'notify_100' => 'boolean',
        'notify_exceeded' => 'boolean',
        'notify_renewed' => 'boolean',
        'notify_pre_renewal' => 'boolean',
    ];

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class, 'vehicle_id');
    }

    public function periods(): HasMany
    {
        return $this->hasMany(FuelCardPeriod::class, 'fuel_card_id')->orderBy('starts_on');
    }

    public function adjustments(): HasMany
    {
        return $this->hasMany(FuelCardAdjustment::class, 'fuel_card_id')->latest('id');
    }

    public function fills(): HasMany
    {
        return $this->hasMany(VehicleFuelEntry::class, 'fuel_card_id');
    }

    public function usages(): HasMany
    {
        return $this->hasMany(FuelCardUsageEntry::class, 'fuel_card_id');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /** @return array<string, mixed> */
    public function snapshotConfig(): array
    {
        return [
            'billing_start_day' => (int) $this->billing_start_day,
            'money_limit_minor' => $this->money_limit_minor,
            'volume_limit_nl' => $this->volume_limit_nl,
            'rollover_money' => (bool) $this->rollover_money,
            'rollover_volume' => (bool) $this->rollover_volume,
            'currency' => $this->currency,
            'volume_unit' => $this->volume_unit,
            'funding_source' => $this->funding_source,
        ];
    }

    /** @return array<string, mixed> */
    public function toPayload(?FuelCardPeriod $period = null): array
    {
        $payload = [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'icon' => $this->icon,
            'color' => $this->color,
            'assignedUserId' => $this->assigned_user_id,
            'vehicleId' => $this->vehicle_id,
            'archived' => $this->isArchived(),
            'visibility' => $this->visibility ?: FuelCardAccess::PRIVATE,
            'currency' => $this->currency,
            'volumeUnit' => $this->volume_unit,
            'fundingSource' => $this->funding_source,
            'billingStartDay' => (int) $this->billing_start_day,
            'moneyLimitMinor' => $this->money_limit_minor,
            'volumeLimitNl' => $this->volume_limit_nl,
            'rolloverMoney' => (bool) $this->rollover_money,
            'rolloverVolume' => (bool) $this->rollover_volume,
            'notifyEnabled' => (bool) $this->notify_enabled,
            'notify80' => (bool) $this->notify_80,
            'notify90' => (bool) $this->notify_90,
            'notify100' => (bool) $this->notify_100,
            'notifyExceeded' => (bool) $this->notify_exceeded,
            'notifyRenewed' => (bool) $this->notify_renewed,
            'notifyPreRenewal' => (bool) $this->notify_pre_renewal,
        ];

        if ($period) {
            $payload['currentPeriod'] = $period->toPayload($this);
        }

        return $payload;
    }
}
