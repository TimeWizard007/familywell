<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

class InventoryAssetReminder extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_asset_reminders';

    protected $fillable = [
        'family_id', 'asset_id', 'kind', 'subject_id', 'due_on', 'offset_days', 'seeded_on', 'delivered_at',
    ];

    protected $casts = [
        'due_on' => 'date',
        'seeded_on' => 'date',
        'delivered_at' => 'datetime',
        'offset_days' => 'integer',
    ];
}
