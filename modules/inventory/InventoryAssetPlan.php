<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryAssetPlan extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_asset_plans';

    protected $fillable = [
        'family_id', 'asset_id', 'public_id', 'due_on', 'type', 'title', 'notes',
        'completed_at', 'completed_maintenance_id', 'created_by',
    ];

    protected $casts = [
        'due_on' => 'date',
        'completed_at' => 'datetime',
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
