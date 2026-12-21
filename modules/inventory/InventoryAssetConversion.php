<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

class InventoryAssetConversion extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_asset_conversions';

    protected $fillable = ['family_id', 'asset_id', 'spend_id', 'idempotency_key', 'created_by'];
}
