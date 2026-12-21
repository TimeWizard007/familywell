<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryAssetPhoto extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_asset_photos';

    protected $fillable = [
        'family_id', 'asset_id', 'public_id', 'title', 'original_name', 'storage_name',
        'mime', 'byte_size', 'width', 'height', 'sha256', 'uploaded_by',
    ];

    protected $casts = [
        'byte_size' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $photo) {
            $photo->public_id ??= InventoryPublicId::make();
        });
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(InventoryAsset::class, 'asset_id');
    }
}
