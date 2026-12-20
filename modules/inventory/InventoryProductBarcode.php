<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryProductBarcode extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_product_barcodes';

    protected $fillable = [
        'family_id', 'product_id', 'package_id', 'code_raw', 'format', 'gtin14',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(InventoryProduct::class, 'product_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(InventoryProductPackage::class, 'package_id');
    }
}
