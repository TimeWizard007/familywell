<?php

namespace Modules\Inventory;

use App\Support\Media\StoredImage;
use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Shopping\DepartmentCatalog;

class InventoryProduct extends Model
{
    use BelongsToFamily;
    use SoftDeletes;

    protected $table = 'inventory_products';

    protected $fillable = [
        'family_id', 'legacy_item_id', 'public_id', 'name', 'name_key', 'description', 'brand', 'notes',
        'category', 'image_path', 'stock_unit_id', 'default_purchase_unit_id', 'default_package_id',
        'purchase_to_stock', 'default_location_id', 'min_quantity', 'target_quantity', 'auto_replenish',
        'shop', 'stock_state', 'legacy_fractional_count', 'units_locked_at', 'archived_at',
        'off_accepted_at', 'off_gtin14', 'off_source_url', 'off_attribution', 'image_license', 'image_attribution',
        'tracking_mode', 'model',
    ];

    protected $casts = [
        'min_quantity' => 'string',
        'target_quantity' => 'string',
        'purchase_to_stock' => 'string',
        'auto_replenish' => 'boolean',
        'legacy_fractional_count' => 'boolean',
        'units_locked_at' => 'datetime',
        'archived_at' => 'datetime',
        'off_accepted_at' => 'datetime',
    ];

    public function save(array $options = [])
    {
        if ($this->isDirty('category') || ! $this->exists) {
            return DepartmentCatalog::guardReference($this->category, fn () => parent::save($options));
        }

        return parent::save($options);
    }

    protected static function booted(): void
    {
        static::creating(function (self $product) {
            $product->public_id ??= InventoryPublicId::make();
            $product->name_key = self::nameKey((string) $product->name);
            $product->tracking_mode ??= 'consumable';
        });
        static::updating(function (self $product) {
            if ($product->isDirty('name')) {
                $product->name_key = self::nameKey((string) $product->name);
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public static function nameKey(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    public function stockUnit(): BelongsTo
    {
        return $this->belongsTo(InventoryUnit::class, 'stock_unit_id');
    }

    public function purchaseUnit(): BelongsTo
    {
        return $this->belongsTo(InventoryUnit::class, 'default_purchase_unit_id');
    }

    public function defaultPackage(): BelongsTo
    {
        return $this->belongsTo(InventoryProductPackage::class, 'default_package_id');
    }

    public function defaultLocation(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'default_location_id');
    }

    public function packages(): HasMany
    {
        return $this->hasMany(InventoryProductPackage::class, 'product_id');
    }

    public function barcodes(): HasMany
    {
        return $this->hasMany(InventoryProductBarcode::class, 'product_id');
    }

    public function legacyItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'legacy_item_id');
    }

    public function photoUrl(bool $thumb = false): ?string
    {
        return $this->image_path
            ? StoredImage::url('inventory.products.photo', $this->public_id, $this->image_path, $thumb)
            : null;
    }
}
