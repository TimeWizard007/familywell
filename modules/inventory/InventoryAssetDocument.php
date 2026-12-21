<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryAssetDocument extends Model
{
    use BelongsToFamily;

    public const CATEGORIES = [
        'invoice', 'receipt', 'warranty', 'manual', 'service_report', 'purchase_agreement', 'insurance', 'other',
    ];

    protected $table = 'inventory_asset_documents';

    protected $fillable = [
        'family_id', 'asset_id', 'maintenance_id', 'public_id', 'category', 'title', 'original_name',
        'storage_name', 'mime', 'byte_size', 'sha256', 'document_on', 'notes', 'uploaded_by',
    ];

    protected $casts = [
        'document_on' => 'date',
        'byte_size' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $document) {
            $document->public_id ??= InventoryPublicId::make();
        });
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(InventoryAsset::class, 'asset_id');
    }
}
