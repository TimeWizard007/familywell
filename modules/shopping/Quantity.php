<?php

namespace Modules\Shopping;

use App\Support\Tenancy\CurrentFamily;
use App\Support\Translations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

// Structured amount and unit, and the rules that keep them in step with the legacy quantity string.
// Amounts are decimal strings. This class never casts them to float.
class Quantity
{
    public const STRUCTURED = 'structured';

    public const TEXT = 'text';

    public const DEFAULT_AMOUNT = '1';

    public const DEFAULT_UNIT = 'pcs';

    /** Stable key => symbol written into the legacy quantity string. Not a translated label. */
    public const BUILTIN = [
        'pcs' => 'pcs',
        'pkg' => 'pkg',
        'multipack' => 'multipack',
        'kg' => 'kg',
        'g' => 'g',
        'l' => 'l',
        'ml' => 'ml',
        'bottle' => 'bottle',
        'can' => 'can',
        'jar' => 'jar',
        'carton' => 'carton',
        'bunch' => 'bunch',
        'roll' => 'roll',
        'pair' => 'pair',
        'bag' => 'bag',
        'sachet' => 'sachet',
        'tray' => 'tray',
        'tube' => 'tube',
        'set' => 'set',
        'portion' => 'portion',
    ];

    public static function isBuiltin(string $key): bool
    {
        return array_key_exists($key, self::BUILTIN);
    }

    /**
     * Canonical amount ("1,50" → "1.50"), or null when the text is empty or not a safe decimal.
     * Scale is kept as typed, up to 6 places. No float.
     */
    public static function canonicalAmount(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        if (! preg_match('/^(\d{1,12})(?:[.,](\d{1,6}))?$/', $raw, $m)) {
            return null;
        }
        $whole = ltrim($m[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        if (! isset($m[2])) {
            return $whole;
        }

        return $whole.'.'.$m[2];
    }

    /** Move a canonical amount by a whole unit. "1.10" + 1 is "2.10". Never negative. */
    public static function step(string $amount, int $delta): string
    {
        $canonical = self::canonicalAmount($amount);
        if ($canonical === null) {
            return trim($amount) === '' ? (string) max(0, $delta) : $amount;
        }
        preg_match('/^(\d+)(?:\.(\d+))?$/', $canonical, $m);
        $scale = isset($m[2]) ? strlen($m[2]) : 0;
        $factor = 10 ** $scale;
        $current = ((int) $m[1]) * $factor + (isset($m[2]) ? (int) $m[2] : 0);
        $next = max(0, $current + $delta * $factor);
        if ($scale === 0) {
            return (string) $next;
        }
        $whole = intdiv($next, $factor);
        $fraction = str_pad((string) ($next % $factor), $scale, '0', STR_PAD_LEFT);

        return $whole.'.'.$fraction;
    }

    /**
     * The same step as the item editor, for a legacy quantity string. An unreadable phrase is returned unchanged.
     */
    public static function stepText(?string $quantity, int $delta): string
    {
        $original = (string) $quantity;
        $cur = trim($original);
        if ($cur === '') {
            return (string) max(0, $delta);
        }
        if (! preg_match('/^(\d+)(?:([.,])(\d+))?([\s\S]*)$/u', $cur, $m)) {
            return $original;
        }
        $scale = isset($m[3]) && $m[3] !== '' ? strlen($m[3]) : 0;
        if ($scale > 6) {
            return $original;
        }
        $factor = 10 ** $scale;
        $current = ((int) $m[1]) * $factor + ($scale > 0 ? (int) $m[3] : 0);
        $next = max(0, $current + $delta * $factor);
        $rest = $m[4] ?? '';
        if (! isset($m[2]) || $m[2] === '') {
            return $next.$rest;
        }
        $whole = intdiv($next, $factor);
        $fraction = str_pad((string) ($next % $factor), $scale, '0', STR_PAD_LEFT);

        return $whole.$m[2].$fraction.$rest;
    }

    /**
     * Apply +1 or -1 to the stored quantity under a row lock.
     * The client sends only the direction. Two devices that both read "1" therefore become "3", not "2".
     */
    public static function applyStep(ShoppingItem $item, int $delta): void
    {
        if (! in_array($delta, [-1, 1], true)) {
            throw ValidationException::withMessages(['quantity_step' => Translations::get('shopping.quantity_fixed')]);
        }
        DB::transaction(function () use ($item, $delta) {
            $locked = ShoppingItem::withoutGlobalScope('family')->whereKey($item->id)->lockForUpdate()->first();
            if (! $locked || (int) $locked->family_id !== (int) $item->family_id) {
                abort(404);
            }
            if ($locked->quantity_mode === self::STRUCTURED) {
                $before = (string) ($locked->quantity_amount ?? '');
                $after = self::step($before, $delta);
                if ($after === $before) {
                    throw ValidationException::withMessages(['quantity_step' => Translations::get('shopping.quantity_fixed')]);
                }
                $locked->quantityIntent = self::STRUCTURED;
                $locked->quantity_amount = $after;
                $locked->quantity_mode = self::STRUCTURED;
                $locked->quantity = self::compose($after, self::storedSuffix($locked));
                $locked->save();

                return;
            }
            $before = (string) ($locked->quantity ?? '');
            $after = self::stepText($before, $delta);
            if ($after === $before) {
                throw ValidationException::withMessages(['quantity_step' => Translations::get('shopping.quantity_fixed')]);
            }
            $locked->quantity = $after;
            $locked->save();
        });
    }

    private static function storedSuffix(ShoppingItem $item): string
    {
        $key = (string) ($item->quantity_unit ?? '');
        if ($key === '' || isset(self::BUILTIN[$key])) {
            return self::BUILTIN[$key] ?? '';
        }
        $unit = ShoppingUnit::withoutGlobalScope('family')
            ->where('family_id', $item->family_id)
            ->where('slug', $key)
            ->first();

        return $unit?->name ?? $key;
    }

    public static function compose(string $amount, ?string $suffix): string
    {
        return $suffix === null || $suffix === '' ? $amount : $amount.' '.$suffix;
    }

    /** True when the caller mentioned any quantity field, including an explicit empty value. */
    public static function mentionsQuantity(array $input): bool
    {
        return array_key_exists('quantity', $input)
            || array_key_exists('quantity_mode', $input)
            || array_key_exists('quantity_amount', $input)
            || array_key_exists('quantity_unit', $input);
    }

    /**
     * Create-only defaults. Omitting every quantity field stores 1 pcs. A structured amount with no
     * unit key stores pcs. An explicit empty quantity, an explicit null unit, and any supplied unit
     * stay as given. Updates must not call this.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function applyCreateDefaults(array $input): array
    {
        if (! self::mentionsQuantity($input)) {
            $input['quantity_mode'] = self::STRUCTURED;
            $input['quantity_amount'] = self::DEFAULT_AMOUNT;
            $input['quantity_unit'] = self::DEFAULT_UNIT;

            return $input;
        }

        $mode = $input['quantity_mode'] ?? null;
        if ($mode === self::STRUCTURED) {
            $amount = trim((string) ($input['quantity_amount'] ?? ''));
            if ($amount !== '' && ! array_key_exists('quantity_unit', $input)) {
                $input['quantity_unit'] = self::DEFAULT_UNIT;
            }
        }

        return $input;
    }

    /**
     * Quantity columns for a create or update, or null when this input does not mention quantity.
     * Structured mode rewrites the legacy string. A legacy quantity clears the structured columns.
     *
     * @param  array<string, mixed>  $input
     * @return ?array{quantity: ?string, quantity_amount: ?string, quantity_unit: ?string, quantity_mode: ?string}
     */
    public static function fromRequest(array $input, int $familyId, ?ShoppingItem $existing = null): ?array
    {
        $mentions = array_key_exists('quantity', $input)
            || array_key_exists('quantity_mode', $input)
            || array_key_exists('quantity_amount', $input)
            || array_key_exists('quantity_unit', $input);
        if (! $mentions) {
            return null;
        }

        $mode = $input['quantity_mode'] ?? null;
        if ($mode === self::STRUCTURED) {
            return self::structured($input, $familyId, $existing);
        }
        if ($mode === self::TEXT || array_key_exists('quantity', $input)) {
            return self::legacy($input['quantity'] ?? null);
        }

        throw ValidationException::withMessages([
            'quantity_mode' => Translations::get('shopping.quantity_amount_invalid'),
        ]);
    }

    /**
     * Trim, collapse whitespace, and keep the casing the person typed.
     * NFC is required. A runtime without intl must fail here rather than treat composed and
     * decomposed letters as different names.
     */
    public static function displayName(string $raw): string
    {
        $name = preg_replace('/\s+/u', ' ', trim($raw)) ?? '';
        if (! class_exists(\Normalizer::class)) {
            throw new \RuntimeException('The intl extension is required to normalize unit and department names.');
        }
        $normalized = \Normalizer::normalize($name, \Normalizer::FORM_C);
        if (! is_string($normalized)) {
            throw new \RuntimeException('The intl extension could not normalize this name.');
        }

        return $normalized;
    }

    /**
     * Save an item, keeping a custom structured quantity on the unit name that is current inside the lock.
     * The unit row is locked before the item row. A rename takes the same lock order.
     *
     * @param  array<string, mixed>  $input
     */
    public static function saveNewItem(ShoppingItem $item, array $input): void
    {
        self::saveItem($item, self::applyCreateDefaults($input));
    }

    public static function saveItem(ShoppingItem $item, array $input): void
    {
        $familyId = (int) ($item->family_id ?: CurrentFamily::id());
        $attrs = self::fromRequest($input, $familyId, $item->exists ? $item : null);
        $slug = is_array($attrs) ? ($attrs['quantity_unit'] ?? null) : null;
        $custom = is_array($attrs)
            && ($attrs['quantity_mode'] ?? null) === self::STRUCTURED
            && is_string($slug)
            && $slug !== ''
            && ! self::isBuiltin($slug);

        $write = function () use ($item, $attrs, $familyId, $custom, $slug) {
            if ($custom && is_array($attrs)) {
                $unit = ShoppingUnit::withoutGlobalScope('family')
                    ->where('family_id', $familyId)
                    ->where('slug', $slug)
                    ->lockForUpdate()
                    ->first();
                if (! $unit) {
                    throw ValidationException::withMessages([
                        'quantity_unit' => Translations::get('shopping.quantity_unit_invalid'),
                    ]);
                }
                $already = $item->exists && $item->getOriginal('quantity_unit') === $slug;
                if ($unit->archived_at !== null && ! $already) {
                    throw ValidationException::withMessages([
                        'quantity_unit' => Translations::get('shopping.quantity_unit_invalid'),
                    ]);
                }
                if ($attrs['quantity_amount'] !== null) {
                    $attrs['quantity'] = self::compose((string) $attrs['quantity_amount'], $unit->name);
                    if (mb_strlen($attrs['quantity']) > 60) {
                        throw ValidationException::withMessages([
                            'quantity_amount' => Translations::get('shopping.quantity_amount_invalid'),
                        ]);
                    }
                }
                if ($item->exists) {
                    ShoppingItem::withoutGlobalScope('family')->whereKey($item->id)->lockForUpdate()->first();
                }
            }
            if (is_array($attrs)) {
                if (($attrs['quantity_mode'] ?? null) === self::STRUCTURED) {
                    $item->quantityIntent = self::STRUCTURED;
                }
                $item->fill($attrs);
            }
            $item->save();
        };

        if ($custom) {
            DB::transaction($write);

            return;
        }

        $write();
    }

    /** Comparison key: the display name, lowercased. Polish and other Unicode letters fold with it. */
    public static function nameKey(string $displayName): string
    {
        return mb_strtolower($displayName, 'UTF-8');
    }

    /**
     * A custom name must not look like a built-in symbol or like that unit's label in any shipped locale.
     * The family's own names are not translated; these labels are.
     */
    public static function nameIsReserved(string $nameKey): bool
    {
        if ($nameKey === '') {
            return false;
        }
        if (self::isBuiltin($nameKey)) {
            return true;
        }

        return in_array($nameKey, self::reservedNameKeys(), true);
    }

    /** @return list<string> */
    public static function reservedNameKeys(): array
    {
        static $keys = null;
        if ($keys !== null) {
            return $keys;
        }

        $found = [];
        $labels = ['unit_none'];
        foreach (array_keys(self::BUILTIN) as $symbol) {
            $labels[] = 'unit_'.$symbol;
            $labels[] = 'unit_'.$symbol.'_short';
            foreach (['one', 'few', 'many', 'other'] as $form) {
                $labels[] = 'unit_'.$symbol.'_short_'.$form;
            }
        }
        foreach (array_keys(Translations::LOCALES) as $locale) {
            foreach ($labels as $label) {
                $text = Translations::get('shopping.'.$label, $locale);
                if ($text === 'shopping.'.$label) {
                    continue;
                }
                $key = self::nameKey(self::displayName($text));
                if ($key !== '') {
                    $found[$key] = true;
                }
            }
        }

        $keys = array_keys($found);

        return $keys;
    }

    /** A slug that will not collide with a built-in key or another unit in this family. The slug stays put after create. */
    public static function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'unit';
        $slug = $base;
        $n = 2;
        while (self::isBuiltin($slug) || ShoppingUnit::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$n++;
        }

        return $slug;
    }

    /** After a rename, structured items that use this slug show the new name in the legacy string. */
    public static function refreshLegacyStrings(ShoppingUnit $unit): void
    {
        ShoppingItem::where('quantity_mode', self::STRUCTURED)
            ->where('quantity_unit', $unit->slug)
            ->get()
            ->each(function (ShoppingItem $item) use ($unit) {
                $item->quantityIntent = self::STRUCTURED;
                $item->quantity = self::compose((string) $item->quantity_amount, $unit->name);
                $item->save();
            });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{quantity: ?string, quantity_amount: ?string, quantity_unit: ?string, quantity_mode: ?string}
     */
    private static function structured(array $input, int $familyId, ?ShoppingItem $existing): array
    {
        $amount = self::canonicalAmount(isset($input['quantity_amount']) ? (string) $input['quantity_amount'] : null);
        if ($amount === null) {
            $raw = trim((string) ($input['quantity_amount'] ?? ''));
            if ($raw !== '') {
                throw ValidationException::withMessages([
                    'quantity_amount' => Translations::get('shopping.quantity_amount_invalid'),
                ]);
            }

            return self::cleared();
        }

        $unit = $input['quantity_unit'] ?? null;
        $unit = is_string($unit) && $unit !== '' ? $unit : null;
        $suffix = self::suffix($unit, $familyId, $existing);
        $quantity = self::compose($amount, $suffix);
        if (mb_strlen($quantity) > 60) {
            throw ValidationException::withMessages([
                'quantity_amount' => Translations::get('shopping.quantity_amount_invalid'),
            ]);
        }

        return [
            'quantity' => $quantity,
            'quantity_amount' => $amount,
            'quantity_unit' => $unit,
            'quantity_mode' => self::STRUCTURED,
        ];
    }

    private static function suffix(?string $unit, int $familyId, ?ShoppingItem $existing): ?string
    {
        if ($unit === null) {
            return null;
        }
        if (self::isBuiltin($unit)) {
            return self::BUILTIN[$unit];
        }

        $custom = ShoppingUnit::withoutGlobalScope('family')->where('family_id', $familyId)->where('slug', $unit)->first();
        if (! $custom) {
            throw ValidationException::withMessages([
                'quantity_unit' => Translations::get('shopping.quantity_unit_invalid'),
            ]);
        }
        $already = $existing && $existing->quantity_unit === $unit;
        if ($custom->archived_at !== null && ! $already) {
            throw ValidationException::withMessages([
                'quantity_unit' => Translations::get('shopping.quantity_unit_invalid'),
            ]);
        }

        return $custom->name;
    }

    /**
     * @return array{quantity: ?string, quantity_amount: ?string, quantity_unit: ?string, quantity_mode: ?string}
     */
    private static function legacy(mixed $quantity): array
    {
        $text = is_string($quantity) ? trim($quantity) : '';

        return [
            'quantity' => $text === '' ? null : $text,
            'quantity_amount' => null,
            'quantity_unit' => null,
            'quantity_mode' => null,
        ];
    }

    /**
     * @return array{quantity: ?string, quantity_amount: ?string, quantity_unit: ?string, quantity_mode: ?string}
     */
    private static function cleared(): array
    {
        return [
            'quantity' => null,
            'quantity_amount' => null,
            'quantity_unit' => null,
            'quantity_mode' => null,
        ];
    }
}
