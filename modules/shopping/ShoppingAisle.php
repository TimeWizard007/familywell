<?php

namespace Modules\Shopping;

use App\Support\Tenancy\BelongsToFamily;
use Illuminate\Database\Eloquent\Model;

class ShoppingAisle extends Model
{
    use BelongsToFamily;

    protected $table = 'shopping_aisles';

    protected $fillable = ['store', 'slug', 'name', 'icon', 'position', 'catalog_slug'];

    /**
     * A shop's aisles as {slug,name,icon,archived} in walk order. The slug is the value stored on
     * an item. Name and icon are the shop's own label. Archived comes from the family catalog.
     * A shop with no rows uses the family's grocery departments, or the Grocery template when the
     * family has none yet. Takes the family explicitly so it also works from deferred callbacks.
     *
     * @return list<array{slug: string, name: string, icon: string, archived: bool}>
     */
    public static function resolve(?string $store, int $familyId): array
    {
        $rows = static::withoutGlobalScope('family')->where('family_id', $familyId)
            ->where('store', (string) $store)->orderBy('position')->orderBy('id')->get();
        if ($rows->isNotEmpty()) {
            $slugs = $rows->pluck('catalog_slug')->filter()->unique()->all();
            $depts = $slugs === []
                ? collect()
                : ShoppingDepartment::withoutGlobalScope('family')->where('family_id', $familyId)->whereIn('slug', $slugs)->get()->keyBy('slug');

            return $rows->map(function (self $a) use ($depts) {
                $dept = $a->catalog_slug ? $depts->get($a->catalog_slug) : null;

                return [
                    'slug' => $a->slug,
                    'name' => $a->name,
                    'icon' => $a->icon,
                    'archived' => $dept?->archived_at !== null,
                ];
            })->all();
        }

        return DepartmentCatalog::fallback($familyId);
    }
}
