<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryReceipt extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_receipts';

    protected $fillable = [
        'family_id', 'occurrence_id', 'movement_id', 'quantity_stock', 'idempotency_key', 'payload_hash', 'reversed_at',
    ];

    protected $casts = [
        'quantity_stock' => 'string',
        'reversed_at' => 'datetime',
    ];

    public function occurrence(): BelongsTo
    {
        return $this->belongsTo(InventoryShoppingOccurrence::class, 'occurrence_id');
    }
}
