<?php

namespace Modules\Spending;

use App\Support\Tenancy\BelongsToFamily;
use App\Support\Tenancy\CurrentFamily;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// A family-definable expense category. Spends reference a category by its `key` string (not a FK), so
// a category can be seeded, added or removed without ever orphaning a spend — an unknown key still
// renders via the client's fallback icon/colour/label. Defaults are seeded per family on first read.
class SpendCategory extends Model
{
    use BelongsToFamily;

    protected $table = 'spending_categories';

    protected $fillable = ['key', 'name', 'name_key', 'icon', 'color', 'is_default', 'position', 'archived_at'];

    protected $casts = ['is_default' => 'boolean', 'archived_at' => 'datetime'];

    protected static function booted(): void
    {
        static::saving(function (self $category) {
            if ($category->name === null || $category->name === '') {
                return;
            }
            if ($category->name_key === null || $category->isDirty('name')) {
                $category->name = self::displayName($category->name);
                $category->name_key = self::nameKey($category->name);
            }
        });
    }

    public const NAME_MAX = 40;

    /** Colours a category may use. Hex only, from the palette the charts already use. */
    public const COLORS = [
        '#B5623C', '#2F6B44', '#C99A3A', '#4F7A6B', '#8A6D9A', '#3E6E8E', '#B04A57', '#9A8C7A',
        '#6B7A99', '#7A9A80', '#B0894F', '#5E8A8A', '#9A6B7A',
    ];

    /**
     * The built-in categories every family starts with, in display order. Icons are lucide-react
     * component names; colours match the earthy palette the stats/analytics charts already use. The
     * label shown to users comes from i18n (spending.category_<key>) for these, so `name` is only the
     * English fallback. `education` and `health` are newer additions but seed for every family.
     *
     * @var list<array{key:string,name:string,icon:string,color:string}>
     */
    public const DEFAULTS = [
        ['key' => 'food', 'name' => 'Food', 'icon' => 'Utensils', 'color' => '#B5623C'],
        ['key' => 'transport', 'name' => 'Transport', 'icon' => 'Car', 'color' => '#2F6B44'],
        ['key' => 'lodging', 'name' => 'Lodging', 'icon' => 'BedDouble', 'color' => '#C99A3A'],
        ['key' => 'activities', 'name' => 'Activities', 'icon' => 'Ticket', 'color' => '#4F7A6B'],
        ['key' => 'shopping', 'name' => 'Shopping', 'icon' => 'ShoppingBag', 'color' => '#8A6D9A'],
        ['key' => 'education', 'name' => 'Education', 'icon' => 'GraduationCap', 'color' => '#3E6E8E'],
        ['key' => 'health', 'name' => 'Health', 'icon' => 'HeartPulse', 'color' => '#B04A57'],
        ['key' => 'other', 'name' => 'Other', 'icon' => 'MoreHorizontal', 'color' => '#9A8C7A'],
    ];

    // Fallback icon + a small colour cycle for admin-created custom categories. A custom category keeps
    // this generic tag until the admin picks one via the IconPicker. It is a kebab-case lucide KEY (not a
    // PascalCase component name like the DEFAULTS above): custom icons are chosen with the IconPicker and
    // rendered by the dynamic lucide renderer, which addresses icons by their kebab-case key.
    public const CUSTOM_ICON = 'tag';

    public const CUSTOM_COLORS = ['#6B7A99', '#8A6D9A', '#7A9A80', '#B0894F', '#5E8A8A', '#9A6B7A'];

    /**
     * Ensure the current (or given) family has its default categories. Idempotent: uses the
     * (family_id, key) unique index via insertOrIgnore, so concurrent first-loads can't double-seed and
     * re-running never disturbs existing (incl. custom) rows. Only seeds when the family has none, so an
     * admin who deletes a default doesn't get it silently recreated on the next page load.
     */
    public static function ensureDefaults(?int $familyId = null): void
    {
        $familyId ??= (int) CurrentFamily::id();
        if (! $familyId) {
            return;
        }

        // Cheap guard: if the family already has any category rows, leave them alone.
        if (static::withoutGlobalScopes()->where('family_id', $familyId)->exists()) {
            return;
        }

        $now = now();
        $rows = [];
        foreach (self::DEFAULTS as $i => $d) {
            $rows[] = [
                ...$d,
                'name_key' => self::nameKey(self::displayName($d['name'])),
                'family_id' => $familyId,
                'is_default' => true,
                'position' => $i,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        static::withoutGlobalScopes()->insertOrIgnore($rows);
    }

    /** The family's categories in display order, seeding defaults first if it has none. */
    public static function forFamily(?int $familyId = null): Collection
    {
        self::ensureDefaults($familyId);

        return static::query()->orderBy('position')->orderBy('id')->get();
    }

    /** Keys that can be chosen for a new expense. Archived categories stay on old expenses only. */
    public static function keysFor(?int $familyId = null): array
    {
        return self::forFamily($familyId)->whereNull('archived_at')->pluck('key')->all();
    }

    /** Every key, including archived, so a historical report can still name the category. */
    public static function allKeys(?int $familyId = null): array
    {
        return self::forFamily($familyId)->pluck('key')->all();
    }

    /**
     * The wire shape the client uses to render a category everywhere (picker, spend log, charts). The
     * label itself is resolved client-side: defaults via i18n, custom ones use `name`.
     *
     * @return array{key:string,name:string,icon:string,color:string,isDefault:bool,archived:bool}
     */
    public function toPayload(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'icon' => $this->icon,
            'color' => $this->color,
            'isDefault' => $this->is_default,
            'archived' => $this->archived_at !== null,
        ];
    }

    /** Trim, collapse whitespace, NFC. The casing the person typed is kept. */
    public static function displayName(string $raw): string
    {
        $name = preg_replace('/\s+/u', ' ', trim($raw)) ?? '';
        if (! class_exists(\Normalizer::class)) {
            throw new \RuntimeException('The intl extension is required to normalize category names.');
        }
        $normalized = \Normalizer::normalize($name, \Normalizer::FORM_C);
        if (! is_string($normalized)) {
            throw new \RuntimeException('The intl extension could not normalize this category name.');
        }

        return $normalized;
    }

    public static function nameKey(string $displayName): string
    {
        return mb_strtolower($displayName, 'UTF-8');
    }

    /**
     * A later row that normalizes to a name already kept. The earliest row is not renamed.
     * The suffix is " 2", then " 3". The base is shortened only when the result would pass 40 characters.
     *
     * @param  array<string, true>  $usedKeys
     * @return array{0: string, 1: string}
     */
    public static function suffixedName(string $display, array $usedKeys): array
    {
        $display = $display === '' ? 'Category' : $display;
        for ($n = 2; $n < 1000; $n++) {
            $suffix = ' '.$n;
            $room = self::NAME_MAX - mb_strlen($suffix);
            if ($room < 1) {
                break;
            }
            $base = mb_strlen($display) > $room ? rtrim(mb_substr($display, 0, $room)) : $display;
            if ($base === '') {
                break;
            }
            $candidate = $base.$suffix;
            $key = self::nameKey($candidate);
            if (! isset($usedKeys[$key])) {
                return [$candidate, $key];
            }
        }

        throw new \RuntimeException('No unique category name suffix is available.');
    }

    /**
     * Fill name_key from each stored name. The earliest row in a family keeps its name.
     * A later row that normalizes to the same key gets a suffix. Keys, icons, colours, and expenses stay.
     */
    public static function backfillNameKeys(): void
    {
        $used = [];
        $rows = DB::table('spending_categories')->orderBy('family_id')->orderBy('id')->get();
        foreach ($rows as $row) {
            $display = self::displayName((string) $row->name);
            $key = self::nameKey($display);
            $name = (string) $row->name;
            $familyId = (int) $row->family_id;
            if (isset($used[$familyId][$key])) {
                [$name, $key] = self::suffixedName($display, $used[$familyId]);
            }
            $used[$familyId][$key] = true;
            DB::table('spending_categories')->where('id', $row->id)->update([
                'name' => $name,
                'name_key' => $key,
            ]);
        }
    }

    /** @return array<int, array{key:string,name:string,icon:string,color:string,isDefault:bool}> */
    public static function payloadFor(?int $familyId = null): array
    {
        return self::forFamily($familyId)->map(fn (self $c) => $c->toPayload())->values()->all();
    }

    /**
     * Turn an admin-entered display name into a unique, stable slug key for the family. Falls back to a
     * generic base when a name slugifies to nothing (e.g. emoji-only), and de-dupes with a numeric
     * suffix so two custom categories never collide on key.
     */
    public static function makeKey(string $name, int $familyId): string
    {
        $base = Str::slug($name, '_') ?: 'category';
        $key = $base;
        $existing = static::withoutGlobalScopes()->where('family_id', $familyId)->pluck('key')->all();
        $n = 2;
        while (in_array($key, $existing, true)) {
            $key = $base.'_'.$n++;
        }

        return $key;
    }
}
