<?php

namespace Modules\Inventory;

use App\Support\Tenancy\BelongsToFamily;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Database\Eloquent\Model;

class InventoryUnit extends Model
{
    use BelongsToFamily;

    protected $table = 'inventory_units';

    protected $fillable = [
        'family_id', 'key', 'name', 'kind', 'scale', 'dimension', 'canonical_factor', 'is_builtin', 'archived_at',
    ];

    protected $casts = [
        'scale' => 'integer',
        'is_builtin' => 'boolean',
        'canonical_factor' => 'string',
        'archived_at' => 'datetime',
    ];

    /** Built-in units matching the legacy InventoryItem::UNITS vocabulary. */
    public const BUILTIN = [
        ['key' => 'pieces', 'name' => 'pieces', 'kind' => 'count', 'scale' => 0, 'dimension' => 'count', 'canonical_factor' => '1'],
        ['key' => 'packs', 'name' => 'packs', 'kind' => 'count', 'scale' => 0, 'dimension' => 'count', 'canonical_factor' => '1'],
        ['key' => 'bottles', 'name' => 'bottles', 'kind' => 'count', 'scale' => 0, 'dimension' => 'count', 'canonical_factor' => '1'],
        ['key' => 'boxes', 'name' => 'boxes', 'kind' => 'count', 'scale' => 0, 'dimension' => 'count', 'canonical_factor' => '1'],
        ['key' => 'g', 'name' => 'g', 'kind' => 'fraction', 'scale' => 6, 'dimension' => 'mass', 'canonical_factor' => '1'],
        ['key' => 'kg', 'name' => 'kg', 'kind' => 'fraction', 'scale' => 6, 'dimension' => 'mass', 'canonical_factor' => '1000'],
        ['key' => 'ml', 'name' => 'ml', 'kind' => 'fraction', 'scale' => 6, 'dimension' => 'volume', 'canonical_factor' => '1'],
        ['key' => 'L', 'name' => 'L', 'kind' => 'fraction', 'scale' => 6, 'dimension' => 'volume', 'canonical_factor' => '1000'],
    ];

    public const COUNT_KEYS = ['pieces', 'packs', 'bottles', 'boxes'];

    public static function ensureDefaults(?int $familyId = null): void
    {
        $familyId ??= (int) CurrentFamily::id();
        if (! $familyId) {
            return;
        }
        if (static::withoutGlobalScopes()->where('family_id', $familyId)->exists()) {
            return;
        }
        $now = now();
        $rows = [];
        foreach (self::BUILTIN as $unit) {
            $rows[] = [...$unit, 'family_id' => $familyId, 'is_builtin' => true, 'created_at' => $now, 'updated_at' => $now];
        }
        static::withoutGlobalScopes()->insertOrIgnore($rows);
    }

    public static function forKey(string $key, ?int $familyId = null): self
    {
        self::ensureDefaults($familyId);
        $query = static::query();
        if ($familyId) {
            $query = static::withoutGlobalScopes()->where('family_id', $familyId);
        }

        return $query->where('key', $key)->firstOrFail();
    }

    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'name' => $this->name,
            'kind' => $this->kind,
            'scale' => $this->scale,
            'dimension' => $this->dimension,
            'canonicalFactor' => $this->canonical_factor,
        ];
    }
}
