<?php

namespace Modules\Shopping;

use App\Support\Translations;

// Starter aisle sets for a shop. Each aisle is [slug, name, icon] where icon is a slug from the
// frontend AISLE_ICONS pack. The 'grocery' template is also the fallback for shops with no custom
// rows, so its slugs MUST match the legacy item department slugs (produce, dairy, ...).
class StoreTemplates
{
    /** @var array<string, list<array{0:string,1:string,2:string}>> */
    public const TEMPLATES = [
        'grocery' => [
            ['produce', 'Fruit & Vegetables', 'carrot'],
            ['dairy', 'Dairy & Eggs', 'milk'],
            ['bakery', 'Bakery', 'croissant'],
            ['meat', 'Meat & Cold Cuts', 'beef'],
            ['fish', 'Fish & Seafood', 'fish'],
            ['pantry', 'Dry Goods', 'package'],
            ['canned', 'Canned & Preserved Foods', 'box'],
            ['ready', 'Ready Meals', 'cookie'],
            ['spices', 'Spices & Sauces', 'leaf'],
            ['sweets', 'Sweets & Snacks', 'candy'],
            ['beverages', 'Beverages', 'cup-soda'],
            ['coffee', 'Coffee & Tea', 'coffee'],
            ['frozen', 'Frozen Foods', 'snowflake'],
            ['baby', 'Baby & Children', 'baby'],
            ['personal-care', 'Personal Care & Cosmetics', 'sparkles'],
            ['household', 'Household Cleaning', 'spray-can'],
            ['supplies', 'Household Supplies', 'home'],
            ['pet', 'Pet Supplies', 'dog'],
            ['other', 'Other', 'basket'],
        ],
        'bricolage' => [
            ['hand-tools', 'Hand tools', 'wrench'],
            ['power-tools', 'Power tools', 'drill'],
            ['gardening', 'Gardening', 'sprout'],
            ['plumbing', 'Plumbing', 'droplets'],
            ['electrical', 'Electrical', 'zap'],
            ['paint', 'Paint', 'paint-roller'],
            ['hardware', 'Hardware', 'bolt'],
            ['other', 'Other', 'basket'],
        ],
        'pharmacy' => [
            ['medicine', 'Medicine', 'pill'],
            ['personal-care', 'Personal care', 'sparkles'],
            ['baby', 'Baby', 'baby'],
            ['vitamins', 'Vitamins', 'tablets'],
            ['household', 'Household', 'spray-can'],
            ['other', 'Other', 'basket'],
        ],
        'blank' => [
            ['other', 'Other', 'basket'],
        ],
    ];

    /**
     * English names that older templates stored for a slug. A row that still has one of these is the
     * built-in department, shown with the current translation. A name the family typed is not in this list.
     *
     * @var array<string, list<string>>
     */
    public const LEGACY_NAMES = [
        'produce' => ['Produce'],
        'meat' => ['Meat'],
        'pantry' => ['Pantry'],
        'frozen' => ['Frozen'],
        'household' => ['Household'],
    ];

    // Shown in the editor's "Start from a template" picker.
    public const LABELS = [
        'grocery' => 'Grocery',
        'bricolage' => 'Bricolage / DIY',
        'pharmacy' => 'Pharmacy',
        'blank' => 'Blank',
    ];

    // DIY and pharmacy chains from resources/shop-brands.json; the rest guess from words in the name.
    private const BRAND_TEMPLATE = [
        'dedeman' => 'bricolage', 'hornbach' => 'bricolage', 'leroy-merlin' => 'bricolage', 'brico-depot' => 'bricolage',
        'bauhaus' => 'bricolage', 'obi' => 'bricolage', 'toom' => 'bricolage', 'home-depot' => 'bricolage',
        'farmacia-tei' => 'pharmacy', 'catena' => 'pharmacy', 'sensiblu' => 'pharmacy', 'help-net' => 'pharmacy',
        'cvs' => 'pharmacy', 'walgreens' => 'pharmacy', 'boots' => 'pharmacy', 'apotek-hjartat' => 'pharmacy',
    ];

    /** The starting set to suggest for a shop (design S1g): its brand's kind, else words in its name, else Grocery. */
    public static function guess(string $name, ?string $brand = null): string
    {
        if ($brand && isset(self::BRAND_TEMPLATE[$brand])) {
            return self::BRAND_TEMPLATE[$brand];
        }
        $n = mb_strtolower($name);
        if (preg_match('/farmac|pharm|apotek|apothek|drug|chemist/u', $n)) {
            return 'pharmacy';
        }
        if (preg_match('/brico|diy|hardware|baumarkt|bau|depot|tools|scule/u', $n)) {
            return 'bricolage';
        }

        return 'grocery';
    }

    /** The aisle set a shop with no custom rows uses (keeps legacy grocery lists grouping). */
    public static function default(): array
    {
        return self::TEMPLATES['grocery'];
    }

    /** @return list<array{key:string,label:string}> for the template picker */
    public static function options(): array
    {
        $out = [];
        foreach (array_keys(self::LABELS) as $key) {
            $out[] = ['key' => $key, 'label' => Translations::get("shopping.template_{$key}")];
        }

        return $out;
    }

    /**
     * English labels that still mean the built-in department for this slug, including older template names.
     * A name the family typed is shown as stored. The slug on the item does not change.
     */
    public static function builtinNames(string $slug): array
    {
        $names = [];
        foreach (self::TEMPLATES as $rows) {
            foreach ($rows as [$templateSlug, $templateName]) {
                if ($templateSlug === $slug) {
                    $names[$templateName] = true;
                }
            }
        }
        foreach (self::LEGACY_NAMES[$slug] ?? [] as $legacy) {
            $names[$legacy] = true;
        }
        $shared = SharedProductCategories::englishName($slug);
        if ($shared) {
            $names[$shared] = true;
        }

        return array_keys($names);
    }

    /**
     * The label to show. A pharmacy or bricolage row keeps that template's meaning. A grocery row,
     * including an older grocery English such as "Produce", follows the grocery translation.
     * The same stored word "Household" is grocery wording unless the shop template says pharmacy.
     */
    public static function displayName(string $slug, string $name, ?string $template = null): string
    {
        $key = self::labelKey($slug, $name, $template);
        if ($key === null) {
            return $name;
        }
        $translated = Translations::get($key);

        return $translated === $key ? $name : $translated;
    }

    public static function labelKey(string $slug, string $name, ?string $template = null): ?string
    {
        if (is_string($template) && $template !== 'grocery' && self::templateName($template, $slug) === $name) {
            return self::templateKey($template, $slug);
        }
        $grocery = self::grocerySlugFor($name);
        if ($grocery !== null && ($template === null || $template === 'grocery' || $grocery === $slug || self::templateName('grocery', $slug) === $name)) {
            return self::templateKey('grocery', $grocery);
        }
        $other = self::nonGroceryTemplate($slug, $name);
        if ($other !== null) {
            return self::templateKey($other, $slug);
        }
        $shared = SharedProductCategories::labelKey($slug, $name);
        if ($shared !== null) {
            return $shared;
        }

        return null;
    }

    /** True when this exact English is the current name of a pharmacy, bricolage, or blank aisle. */
    public static function nonGroceryName(string $slug, string $name): bool
    {
        return self::nonGroceryTemplate($slug, $name) !== null;
    }

    public static function templateName(string $template, string $slug): ?string
    {
        foreach (self::TEMPLATES[$template] ?? [] as [$templateSlug, $templateName]) {
            if ($templateSlug === $slug) {
                return $templateName;
            }
        }

        return null;
    }

    private static function grocerySlugFor(string $name): ?string
    {
        foreach (self::TEMPLATES['grocery'] as [$slug, $templateName]) {
            if ($name === $templateName || in_array($name, self::LEGACY_NAMES[$slug] ?? [], true)) {
                return $slug;
            }
        }

        return null;
    }

    private static function nonGroceryTemplate(string $slug, string $name): ?string
    {
        foreach (self::TEMPLATES as $template => $rows) {
            if ($template === 'grocery') {
                continue;
            }
            foreach ($rows as [$templateSlug, $templateName]) {
                if ($templateSlug === $slug && $templateName === $name) {
                    return $template;
                }
            }
        }

        return null;
    }

    private static function templateKey(string $template, string $slug): string
    {
        $piece = str_replace('-', '_', $slug);
        // These slugs exist in grocery and in pharmacy, with different English. Everything else
        // keeps the slug's existing translation, including bricolage and the rest of pharmacy.
        if ($template !== 'grocery' && in_array($slug, ['household', 'baby', 'personal-care'], true)) {
            return 'shopping.aisle_'.$template.'_'.$piece;
        }

        return 'shopping.aisle_'.$piece;
    }
}
