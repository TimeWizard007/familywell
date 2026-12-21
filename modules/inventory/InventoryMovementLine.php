<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryMovementLine extends Model
{
    use BelongsToFamily;

    public $timestamps = false;

    protected $table = 'inventory_movement_lines';

    protected $fillable = [
        'family_id', 'movement_id', 'product_id', 'location_id', 'warehouse_id', 'batch_id', 'delta', 'ordinal',
    ];

    protected $casts = [
        'delta' => 'string',
        'ordinal' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(function () {
            throw new \RuntimeException('Posted inventory movement lines are immutable.');
        });
        static::deleting(function () {
            throw new \RuntimeException('Posted inventory movement lines cannot be deleted.');
        });
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(InventoryMovement::class, 'movement_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(InventoryBatch::class, 'batch_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'location_id');
    }
}
