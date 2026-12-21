<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

class InventoryAssetEvent extends Model
{
    use BelongsToFamily;

    public $timestamps = false;

    protected $table = 'inventory_asset_events';

    protected $fillable = ['family_id', 'asset_id', 'kind', 'event_on', 'payload', 'created_by', 'created_at'];

    protected $casts = [
        'event_on' => 'date',
        'payload' => 'array',
        'created_at' => 'datetime',
    ];
}
