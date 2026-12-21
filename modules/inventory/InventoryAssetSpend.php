<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryAssetSpend extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_asset_spends';

    protected $fillable = ['family_id', 'asset_id', 'spend_id', 'allocated_amount', 'created_by'];

    protected $casts = ['allocated_amount' => 'integer'];

    public function asset(): BelongsTo
    {
        return $this->belongsTo(InventoryAsset::class, 'asset_id');
    }
}
