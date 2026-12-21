<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryMovementAsset extends Model
{
    use BelongsToFamily;

    public $timestamps = false;

    protected $table = 'inventory_movement_assets';

    protected $fillable = [
        'family_id', 'movement_id', 'from_line_id', 'to_line_id', 'asset_id', 'product_id',
        'action', 'from_status', 'to_status', 'from_location_id', 'to_location_id', 'created_at',
    ];

    public function asset(): BelongsTo
    {
        return $this->belongsTo(InventoryAsset::class, 'asset_id');
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'movement_id');
    }
}
