<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

// A family-definable storage location (Kitchen, Pantry, Fridge, …). Same key-referenced, lazily-seeded
// shape as InventoryCategory — an item stores a location KEY, never an FK, so a location can come and go
// without orphaning items. After P2 every location belongs to a warehouse.
class InventoryLocation extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_locations';

    protected $fillable = ['key', 'name', 'icon', 'is_default', 'position', 'family_id', 'parent_id', 'depth', 'public_id', 'archived_at', 'warehouse_id'];

    protected $casts = ['is_default' => 'boolean', 'archived_at' => 'datetime', 'depth' => 'integer'];

    protected static function booted(): void
    {
        static::creating(function (self $location) {
            $location->public_id ??= InventoryPublicId::make();
            $location->depth ??= 1;
            if (! $location->warehouse_id && InventoryWarehouse::schemaReady()) {
                $location->warehouse_id = InventoryWarehouse::defaultId((int) $location->family_id);
            }
        });
    }

    /**
     * Invite.11 built-in locations. Fresh P2 installs seed the nested Home tree instead.
     *
     * @var list<array{key:string,name:string,icon:string}>
     */
    public const DEFAULTS = [
        ['key' => 'kitchen', 'name' => 'Kitchen', 'icon' => 'cooking-pot'],
        ['key' => 'pantry', 'name' => 'Pantry', 'icon' => 'archive'],
        ['key' => 'fridge', 'name' => 'Fridge', 'icon' => 'refrigerator'],
        ['key' => 'freezer', 'name' => 'Freezer', 'icon' => 'snowflake'],
        ['key' => 'bathroom', 'name' => 'Bathroom', 'icon' => 'bath'],
        ['key' => 'garage', 'name' => 'Garage', 'icon' => 'warehouse'],
        ['key' => 'other', 'name' => 'Other', 'icon' => 'map-pin'],
    ];

    public const CUSTOM_ICON = 'map-pin';

    /**
     * Ensure the current (or given) family has its default locations. Idempotent; only seeds when the
     * family has none (see InventoryCategory::ensureDefaults for the reasoning).
     */
    public static function ensureDefaults(?int $familyId = null): void
    {
        $familyId ??= (int) CurrentFamily::id();
        if (! $familyId) {
            return;
        }

        if (InventoryWarehouse::schemaReady()) {
            InventoryWarehouseCatalog::ensure($familyId);
            if (static::withoutGlobalScopes()->where('family_id', $familyId)->whereNull('warehouse_id')->exists()) {
                InventoryWarehouseCatalog::migrateFamily($familyId);
            }

            return;
        }

        if (static::withoutGlobalScopes()->where('family_id', $familyId)->exists()) {
            return;
        }

        $now = now();
        $rows = [];
        foreach (self::DEFAULTS as $i => $d) {
            $rows[] = [...$d, 'family_id' => $familyId, 'is_default' => true, 'position' => $i, 'depth' => 1, 'public_id' => InventoryPublicId::make(), 'created_at' => $now, 'updated_at' => $now];
        }
        static::withoutGlobalScopes()->insertOrIgnore($rows);
    }

    /** The family's locations in display order, seeding defaults first if it has none. */
    public static function forFamily(?int $familyId = null): Collection
    {
        self::ensureDefaults($familyId);

        return static::query()->orderBy('position')->orderBy('id')->get();
    }

    /** Just the valid location keys for the family (for `in:` validation rules). */
    public static function keysFor(?int $familyId = null): array
    {
        return self::forFamily($familyId)->pluck('key')->all();
    }

    /**
     * @return array{key:string,name:string,icon:string,isDefault:bool,id?:int,publicId:?string,parentId:?int,depth:int,archived:bool,warehouseId:?int}
     */
    public function toPayload(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'icon' => $this->icon,
            'isDefault' => $this->is_default,
            'publicId' => $this->public_id,
            'parentId' => $this->parent_id,
            'depth' => (int) ($this->depth ?? 1),
            'archived' => $this->archived_at !== null,
            'warehouseId' => $this->warehouse_id ? (int) $this->warehouse_id : null,
        ];
    }

    /** @return array<int, array{key:string,name:string,icon:string,isDefault:bool}> */
    public static function payloadFor(?int $familyId = null): array
    {
        return self::forFamily($familyId)->map(fn (self $l) => [...$l->toPayload(), 'id' => $l->id])->values()->all();
    }

    /** Unique, stable slug key for a family from an admin-entered display name. */
    public static function makeKey(string $name, int $familyId): string
    {
        $base = Str::slug($name, '_') ?: 'location';
        $key = $base;
        $existing = static::withoutGlobalScopes()->where('family_id', $familyId)->pluck('key')->all();
        $n = 2;
        while (in_array($key, $existing, true)) {
            $key = $base.'_'.$n++;
        }

        return $key;
    }

    /**
     * Turn a location value into a stored key: pass an existing key straight through, and mint a custom
     * location when the user typed a new name. Slug-matching first means typing "Food" reuses the
     * built-in `food` rather than creating a duplicate. Lives on the model (moved from the controller) so
     * the web forms and the MCP tools resolve a typed location exactly the same way.
     */
    public static function resolve(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $keys = self::keysFor();                            // also seeds the family's defaults
        if (in_array($value, $keys, true)) {
            return $value;                                  // already a key
        }
        $slug = Str::slug($value, '_');
        if ($slug !== '' && in_array($slug, $keys, true)) {
            return $slug;                                   // typed name maps onto an existing key
        }

        $existing = self::forFamily();
        static::create([
            'key' => $key = self::makeKey($value, (int) CurrentFamily::id()),
            'name' => $value,
            'icon' => self::CUSTOM_ICON,
            'is_default' => false,
            'position' => ($existing->max('position') ?? 0) + 1,
            'depth' => 1,
            'warehouse_id' => InventoryWarehouse::schemaReady() ? InventoryWarehouse::defaultId() : null,
        ]);

        return $key;
    }

    public function warehouse()
    {
        return $this->belongsTo(InventoryWarehouse::class, 'warehouse_id');
    }
}
