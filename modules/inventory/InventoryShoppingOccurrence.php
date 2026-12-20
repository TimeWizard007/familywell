<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryShoppingOccurrence extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_shopping_occurrences';

    protected $fillable = [
        'family_id', 'shopping_item_id', 'product_id', 'occurrence_no', 'bought_at',
        'purchased_quantity', 'purchased_unit', 'package_id', 'conversion_quantity',
        'purchased_stock_quantity', 'confirmed_stock_quantity', 'received_stock_quantity',
        'status', 'auto_pending',
    ];

    protected $casts = [
        'bought_at' => 'datetime',
        'conversion_quantity' => 'string',
        'purchased_stock_quantity' => 'string',
        'confirmed_stock_quantity' => 'string',
        'received_stock_quantity' => 'string',
        'auto_pending' => 'boolean',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(InventoryProduct::class, 'product_id');
    }

    public function receipts(): HasMany
    {
        return $this->hasMany(InventoryReceipt::class, 'occurrence_id');
    }

    public function limitQuantity(): ?string
    {
        $confirmed = ExactQty::fromDb($this->confirmed_stock_quantity);
        if ($confirmed !== null) {
            return $confirmed;
        }

        return ExactQty::fromDb($this->purchased_stock_quantity);
    }

    public function remainingQuantity(): ?string
    {
        $limit = $this->limitQuantity();
        if ($limit === null) {
            return null;
        }
        $received = ExactQty::fromDb($this->received_stock_quantity) ?? '0';
        $remaining = ExactQty::sub($limit, $received);

        return ExactQty::isNegative($remaining) ? '0' : $remaining;
    }
}
