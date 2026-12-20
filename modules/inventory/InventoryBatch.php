<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryBatch extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_batches';

    protected $fillable = [
        'family_id', 'product_id', 'kind', 'expires_on', 'received_on', 'lot_code',
    ];

    protected $casts = [
        'expires_on' => 'date',
        'received_on' => 'date',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(InventoryProduct::class, 'product_id');
    }

    public function balances(): HasMany
    {
        return $this->hasMany(InventoryBalance::class, 'batch_id');
    }
}
