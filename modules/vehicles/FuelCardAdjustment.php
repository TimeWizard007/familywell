<?php

namespace Modules\Vehicles;

use App\Models\User;
use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FuelCardAdjustment extends Model
{
    use BelongsToFamily;

    protected $table = 'vehicles_fuel_card_adjustments';

    protected $fillable = [
        'family_id', 'fuel_card_id', 'period_id', 'actor_id',
        'money_limit_minor_before', 'money_limit_minor_after',
        'volume_limit_nl_before', 'volume_limit_nl_after', 'reason',
    ];

    protected $casts = [
        'money_limit_minor_before' => 'integer',
        'money_limit_minor_after' => 'integer',
        'volume_limit_nl_before' => 'integer',
        'volume_limit_nl_after' => 'integer',
    ];

    public function period(): BelongsTo
    {
        return $this->belongsTo(FuelCardPeriod::class, 'period_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return array<string, mixed> */
    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'periodId' => $this->period_id,
            'actorId' => $this->actor_id,
            'moneyLimitMinorBefore' => $this->money_limit_minor_before,
            'moneyLimitMinorAfter' => $this->money_limit_minor_after,
            'volumeLimitNlBefore' => $this->volume_limit_nl_before,
            'volumeLimitNlAfter' => $this->volume_limit_nl_after,
            'reason' => $this->reason,
            'createdAt' => optional($this->created_at)?->toIso8601String(),
        ];
    }
}
