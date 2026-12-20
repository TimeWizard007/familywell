<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryProductPackage extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_product_packages';

    protected $fillable = [
        'family_id', 'product_id', 'name', 'purchase_unit_id', 'stock_quantity', 'locked_at',
    ];

    protected $casts = [
        'stock_quantity' => 'string',
        'locked_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(InventoryProduct::class, 'product_id');
    }

    public function purchaseUnit(): BelongsTo
    {
        return $this->belongsTo(InventoryUnit::class, 'purchase_unit_id');
    }

    public function barcodes(): HasMany
    {
        return $this->hasMany(InventoryProductBarcode::class, 'package_id');
    }
}
