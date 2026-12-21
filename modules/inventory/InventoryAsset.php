<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryAsset extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_assets';

    protected $fillable = [
        'family_id', 'product_id', 'public_id', 'name', 'asset_tag', 'asset_tag_normalized',
        'serial_number', 'serial_normalized', 'condition', 'status', 'location_id', 'notes', 'archived_at',
        'purchased_on', 'purchase_amount', 'purchase_currency', 'seller', 'invoice_number', 'purchase_notes', 'purchase_reference',
        'warranty_provider', 'warranty_starts_on', 'warranty_expires_on', 'warranty_reference', 'warranty_notes',
        'closed_on', 'close_reason', 'close_notes', 'sale_amount', 'sale_currency', 'sale_recipient',
    ];

    protected $casts = [
        'archived_at' => 'datetime',
        'purchased_on' => 'date',
        'warranty_starts_on' => 'date',
        'warranty_expires_on' => 'date',
        'closed_on' => 'date',
        'purchase_amount' => 'integer',
        'sale_amount' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $asset) {
            $asset->public_id ??= InventoryPublicId::make();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(InventoryProduct::class, 'product_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'location_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovementAsset::class, 'asset_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(InventoryAssetDocument::class, 'asset_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(InventoryAssetPhoto::class, 'asset_id');
    }

    public function maintenance(): HasMany
    {
        return $this->hasMany(InventoryAssetMaintenance::class, 'asset_id');
    }

    public function plans(): HasMany
    {
        return $this->hasMany(InventoryAssetPlan::class, 'asset_id');
    }

    public function possessed(): bool
    {
        return $this->archived_at === null && InventoryTracking::possessed((string) $this->status);
    }
}
