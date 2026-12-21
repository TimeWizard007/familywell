<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Shopping\DepartmentCatalog;
use Modules\Shopping\Quantity;
use Modules\Shopping\SharedProductCategories;
use Modules\Shopping\ShoppingDepartment;
use Modules\Shopping\StoreTemplates;

/**
 * Compatibility projection of the family product taxonomy.
 *
 * Canonical rows live in shopping_departments. This model is kept so existing Inventory screens,
 * MCP payloads and item keys continue to work. Writes go through the shared catalog.
 */
class InventoryCategory extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_categories';

    protected $fillable = ['key', 'name', 'icon', 'color', 'is_default', 'position', 'family_id', 'archived_at'];

    protected $casts = ['is_default' => 'boolean', 'archived_at' => 'datetime'];

    /**
     * Invite.11 inventory defaults, kept for migration identity only. Fresh installs do not seed these.
     *
     * @var list<array{key:string,name:string,icon:string,color:string}>
     */
    public const DEFAULTS = [
        ['key' => 'food', 'name' => 'Food', 'icon' => 'utensils', 'color' => '#B5623C'],
        ['key' => 'drinks', 'name' => 'Drinks', 'icon' => 'cup-soda', 'color' => '#3E6E8E'],
        ['key' => 'cleaning', 'name' => 'Cleaning', 'icon' => 'spray-can', 'color' => '#4F7A6B'],
        ['key' => 'bathroom', 'name' => 'Bathroom', 'icon' => 'shower-head', 'color' => '#8A6D9A'],
        ['key' => 'laundry', 'name' => 'Laundry', 'icon' => 'washing-machine', 'color' => '#5E8A8A'],
        ['key' => 'household', 'name' => 'Household', 'icon' => 'house', 'color' => '#C99A3A'],
        ['key' => 'other', 'name' => 'Other', 'icon' => 'package', 'color' => '#9A8C7A'],
    ];

    public const CUSTOM_ICON = 'tag';

    public const CUSTOM_COLORS = ['#6B7A99', '#8A6D9A', '#7A9A80', '#B0894F', '#5E8A8A', '#9A6B7A'];

    public static function colorFor(string $key): string
    {
        foreach (self::DEFAULTS as $default) {
            if ($default['key'] === $key) {
                return $default['color'];
            }
        }
        $index = abs(crc32($key)) % count(self::CUSTOM_COLORS);

        return self::CUSTOM_COLORS[$index];
    }

    public static function ensureDefaults(?int $familyId = null): void
    {
        $familyId ??= (int) CurrentFamily::id();
        if (! $familyId) {
            return;
        }
        SharedProductCategories::ensure($familyId);
    }

    public static function forFamily(?int $familyId = null): Collection
    {
        self::ensureDefaults($familyId);

        return static::query()->orderBy('position')->orderBy('id')->get();
    }

    public static function keysFor(?int $familyId = null): array
    {
        $familyId ??= (int) CurrentFamily::id();
        $keys = self::forFamily($familyId)->pluck('key')->all();
        $aliases = array_keys(SharedProductCategories::aliases((int) $familyId, 'inventory'));

        return array_values(array_unique([...$keys, ...$aliases]));
    }

    /**
     * @return array{key:string,name:string,label:string,icon:string,color:string,isDefault:bool,archived:bool}
     */
    public function toPayload(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'label' => StoreTemplates::displayName($this->key, $this->name),
            'icon' => $this->icon,
            'color' => $this->color,
            'isDefault' => $this->is_default,
            'archived' => Schema::hasColumn($this->table, 'archived_at') && $this->archived_at !== null,
        ];
    }

    /** @return array<int, array{key:string,name:string,label:string,icon:string,color:string,isDefault:bool,archived:bool}> */
    public static function payloadFor(?int $familyId = null): array
    {
        return self::forFamily($familyId)->map(fn (self $c) => $c->toPayload())->values()->all();
    }

    public static function makeKey(string $name, int $familyId): string
    {
        return DepartmentCatalog::nextFreeSlug($familyId, $name);
    }

    public static function resolve(?string $value, ?string $contract = null): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $familyId = (int) CurrentFamily::id();
        self::ensureDefaults($familyId);

        $canonical = SharedProductCategories::canonicalKey($familyId, $value, 'inventory', $contract);
        if ($canonical) {
            return $canonical;
        }

        $name = Quantity::displayName($value);
        $byName = ShoppingDepartment::withoutGlobalScope('family')
            ->where('family_id', $familyId)
            ->where('name_key', Quantity::nameKey($name))
            ->first();
        if ($byName) {
            return $byName->slug;
        }

        foreach (ShoppingDepartment::withoutGlobalScope('family')->where('family_id', $familyId)->get() as $dept) {
            if (Quantity::nameKey(StoreTemplates::displayName($dept->slug, $dept->name)) === Quantity::nameKey($name)) {
                return $dept->slug;
            }
        }

        $created = DepartmentCatalog::provision($familyId, $name, self::CUSTOM_ICON, true);

        return $created->slug;
    }

    public static function department(string $key, ?int $familyId = null): ?ShoppingDepartment
    {
        $familyId ??= (int) CurrentFamily::id();
        self::ensureDefaults($familyId);
        $contract = SharedProductCategories::migrationCompleted($familyId) ? 'canonical' : null;
        $canonical = SharedProductCategories::canonicalKey($familyId, $key, 'inventory', $contract) ?? $key;

        return ShoppingDepartment::withoutGlobalScope('family')
            ->where('family_id', $familyId)
            ->where('slug', $canonical)
            ->first();
    }

    public static function archiveByProjection(self $cat): void
    {
        $dept = self::department($cat->key, (int) $cat->family_id);
        if (! $dept) {
            throw ValidationException::withMessages(['category' => Translations::get('inventory.category_missing')]);
        }
        DepartmentCatalog::archive($dept);
        SharedProductCategories::syncProjection((int) $cat->family_id);
    }

    public static function restoreByProjection(self $cat): void
    {
        $dept = self::department($cat->key, (int) $cat->family_id);
        if (! $dept) {
            throw ValidationException::withMessages(['category' => Translations::get('inventory.category_missing')]);
        }
        $dept->restore();
        SharedProductCategories::syncProjection((int) $cat->family_id);
    }
}
