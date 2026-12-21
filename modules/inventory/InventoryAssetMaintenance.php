<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryAssetMaintenance extends Model
{
    use BelongsToFamily;

    public const TYPES = ['inspection', 'preventive', 'repair', 'replacement', 'cleaning', 'upgrade', 'other'];

    protected $table = 'inventory_asset_maintenance';

    protected $fillable = [
        'family_id', 'asset_id', 'plan_id', 'public_id', 'serviced_on', 'type', 'title', 'description',
        'provider', 'cost_amount', 'cost_currency', 'next_service_on', 'notes', 'created_by',
    ];

    protected $casts = [
        'serviced_on' => 'date',
        'next_service_on' => 'date',
        'cost_amount' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $row) {
            $row->public_id ??= InventoryPublicId::make();
        });
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(InventoryAsset::class, 'asset_id');
    }
}
