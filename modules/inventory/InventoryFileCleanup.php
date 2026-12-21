<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

class InventoryFileCleanup extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_file_cleanups';

    protected $fillable = [
        'family_id', 'asset_id', 'kind', 'storage_name', 'last_error', 'attempts',
    ];

    protected $casts = [
        'attempts' => 'integer',
    ];
}
