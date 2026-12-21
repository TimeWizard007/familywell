<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;
use Modules\Shopping\Quantity;

class InventoryWarehouse extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_warehouses';

    protected $fillable = [
        'family_id', 'public_id', 'key', 'name', 'name_key', 'description', 'icon', 'color',
        'position', 'is_default', 'archived_at',
    ];

    protected $casts = [
        'is_default' => 'boolean',
        'archived_at' => 'datetime',
        'position' => 'integer',
    ];

    public const CUSTOM_ICON = 'warehouse';

    public const DEFAULT_COLOR = '#5E8A8A';

    protected static function booted(): void
    {
        static::creating(function (self $warehouse) {
            $warehouse->public_id ??= InventoryPublicId::make();
            $warehouse->name_key = self::nameKey((string) $warehouse->name);
            $warehouse->icon ??= self::CUSTOM_ICON;
        });
        static::updating(function (self $warehouse) {
            if ($warehouse->isDirty('name')) {
                $warehouse->name_key = self::nameKey((string) $warehouse->name);
            }
        });
    }

    public static function nameKey(string $name): string
    {
        return Quantity::nameKey(trim($name));
    }

    public static function schemaReady(): bool
    {
        return Schema::hasTable('inventory_warehouses') && Schema::hasColumn('inventory_locations', 'warehouse_id');
    }

    public function locations(): HasMany
    {
        return $this->hasMany(InventoryLocation::class, 'warehouse_id');
    }

    /** @return Collection<int, self> */
    public static function forFamily(?int $familyId = null, bool $includeArchived = false): Collection
    {
        InventoryWarehouseCatalog::ensure($familyId);

        $query = static::query()->orderBy('position')->orderBy('id');
        if (! $includeArchived) {
            $query->whereNull('archived_at');
        }

        return $query->get();
    }

    public static function defaultId(?int $familyId = null): ?int
    {
        InventoryWarehouseCatalog::ensure($familyId);
        $id = static::query()->where('is_default', true)->whereNull('archived_at')->value('id');

        return $id ? (int) $id : null;
    }

    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'publicId' => $this->public_id,
            'key' => $this->key,
            'name' => $this->name,
            'description' => $this->description,
            'icon' => $this->icon ?: self::CUSTOM_ICON,
            'color' => $this->color ?: self::DEFAULT_COLOR,
            'isDefault' => (bool) $this->is_default,
            'archived' => $this->archived_at !== null,
            'position' => (int) $this->position,
            'href' => '/m/inventory/w/'.$this->public_id,
            'qrUrl' => InventoryQr::warehouseUrl((string) $this->public_id),
        ];
    }

    public static function payloadFor(?int $familyId = null, bool $includeArchived = false): array
    {
        return self::forFamily($familyId, $includeArchived)->map->toPayload()->values()->all();
    }

    public static function currentFamilyId(?int $familyId = null): int
    {
        return $familyId ?? (int) CurrentFamily::id();
    }
}
