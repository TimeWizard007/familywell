import {
    Apple,
    Baby,
    Bath,
    Beef,
    Bolt,
    Box,
    Briefcase,
    Candy,
    Car,
    Carrot,
    Coffee,
    Cog,
    Cookie,
    Cpu,
    Croissant,
    CupSoda,
    Dog,
    Drill,
    Droplets,
    Dumbbell,
    Egg,
    Fish,
    Flower,
    Gift,
    Ham,
    Hammer,
    HeartPulse,
    Home,
    House,
    Leaf,
    Milk,
    Package,
    PaintRoller,
    PartyPopper,
    Pill,
    Plug,
    Puzzle,
    Ruler,
    Shirt,
    ShoppingBag,
    ShoppingBasket,
    ShoppingCart,
    Shovel,
    ShowerHead,
    Snowflake,
    Sofa,
    Sparkles,
    SprayCan,
    Sprout,
    Star,
    Store,
    Tablets,
    Tag,
    Utensils,
    WashingMachine,
    Wheat,
    Wine,
    Wrench,
    Zap,
    type LucideIcon,
} from 'lucide-react';

// Global aisle icon pack: aisles are per-shop now (see the aisle editor), and each stores an icon
// SLUG from this set. The pack is the single source of truth mapping that slug to a lucide icon, and
// AISLE_ICON_KEYS is the palette the editor's icon picker offers.
export const AISLE_ICONS: Record<string, LucideIcon> = {
    basket: ShoppingBasket,
    carrot: Carrot,
    milk: Milk,
    croissant: Croissant,
    package: Package,
    'spray-can': SprayCan,
    snowflake: Snowflake,
    beef: Beef,
    'cup-soda': CupSoda,
    apple: Apple,
    fish: Fish,
    egg: Egg,
    wheat: Wheat,
    coffee: Coffee,
    wine: Wine,
    cookie: Cookie,
    candy: Candy,
    ham: Ham,
    wrench: Wrench,
    drill: Drill,
    hammer: Hammer,
    shovel: Shovel,
    sprout: Sprout,
    droplets: Droplets,
    zap: Zap,
    'paint-roller': PaintRoller,
    bolt: Bolt,
    ruler: Ruler,
    plug: Plug,
    pill: Pill,
    tablets: Tablets,
    baby: Baby,
    bath: Bath,
    sparkles: Sparkles,
    'heart-pulse': HeartPulse,
    shirt: Shirt,
    'shopping-bag': ShoppingBag,
    gift: Gift,
    flower: Flower,
    leaf: Leaf,
    dog: Dog,
    home: Home,
    star: Star,
    box: Box,
    tag: Tag,
    cpu: Cpu,
    sofa: Sofa,
    briefcase: Briefcase,
    car: Car,
    dumbbell: Dumbbell,
    puzzle: Puzzle,
    cog: Cog,
    utensils: Utensils,
    'shower-head': ShowerHead,
    'washing-machine': WashingMachine,
    house: House,
};

export const aisleIcon = (slug: string): LucideIcon => AISLE_ICONS[slug] ?? ShoppingBasket;
export const AISLE_ICON_KEYS = Object.keys(AISLE_ICONS);

// Per-list icon (chosen on the New List screen). Default 'cart'.
export const LIST_ICONS: Record<string, LucideIcon> = {
    cart: ShoppingCart,
    party: PartyPopper,
    tools: Wrench,
    gift: Gift,
    home: Home,
    store: Store,
};

export const listIcon = (slug: string) => LIST_ICONS[slug] ?? ShoppingCart;

// Per-list colour swatch → tile classes (bg + icon colour) for the list card and detail header.
export const LIST_COLORS: Record<string, string> = {
    green: 'bg-accent-subtle text-primary',
    amber: 'bg-amber-100 text-amber-700',
    red: 'bg-red-100 text-red-700',
    blue: 'bg-blue-100 text-blue-700',
    purple: 'bg-purple-100 text-purple-700',
};

export const listColor = (slug: string) => LIST_COLORS[slug] ?? LIST_COLORS.green;

// Voice dictation language. The Web Speech API can't auto-detect the spoken language, so the user
// picks one on the module Settings page. Stored per-device (it's a mic/input preference), default
// Romanian. Shared here so both the Settings page and the voice screen agree on the key + options.
export const VOICE_LANGS = [
    { code: 'ro-RO', label: 'Română' },
    { code: 'en-US', label: 'English' },
    { code: 'de-DE', label: 'Deutsch' },
    { code: 'fr-FR', label: 'Français' },
    { code: 'nl-NL', label: 'Nederlands' },
    { code: 'sv-SE', label: 'Svenska' },
    { code: 'nb-NO', label: 'Norsk' },
    { code: 'pt-BR', label: 'Português (Brasil)' },
    { code: 'es-ES', label: 'Español' },
    { code: 'pl-PL', label: 'Polski' },
];
const VOICE_LANG_KEY = 'familywell:voiceLang';
export const getVoiceLang = (): string => (typeof window === 'undefined' ? 'ro-RO' : localStorage.getItem(VOICE_LANG_KEY) || 'ro-RO');
export const setVoiceLang = (code: string): void => {
    try {
        localStorage.setItem(VOICE_LANG_KEY, code);
    } catch {
        /* private mode: fall back to session default */
    }
};

// A leading number, keeping a dot or comma decimal and the rest of the text ("3 zgrzewki", "1,50 kg").
// Unnumbered text does not match. The separator and the number of decimal places stay as typed.
const QUANTITY_NUMBER = /^(\d+)(?:([.,])(\d+))?([\s\S]*)$/;

/** True when plus/minus can change the quantity: empty, or a leading integer or decimal. */
export const quantitySteppable = (q: string | null | undefined): boolean => {
    const cur = (q ?? '').trim();
    return cur === '' || QUANTITY_NUMBER.test(cur);
};

/** The leading number as typed ("1,50"), or null when the text does not start with a digit. */
export const quantityNumber = (q: string | null | undefined): string | null => {
    const cur = (q ?? '').trim();
    const m = /^(\d+(?:[.,]\d+)?)/.exec(cur);
    return m ? m[1] : null;
};

/**
 * Move a quantity by `delta` without throwing away the words after the number.
 * "3 zgrzewki" + 1 is "4 zgrzewki". "1,5 kg" + 1 is "2,5 kg". "a few" and "kilka" come back unchanged.
 * An empty field starts at 0, so +1 writes "1" and -1 writes "0". The result is never negative.
 * A value this cannot read safely (too many decimal places, an unsafe integer) is left unchanged.
 */
export const stepQuantity = (q: string | null | undefined, delta: number): string => {
    const original = q ?? '';
    const cur = original.trim();
    if (cur === '') return String(Math.max(0, delta));
    const m = QUANTITY_NUMBER.exec(cur);
    if (!m) return original;
    const scale = m[3]?.length ?? 0;
    if (scale > 6) return original;
    const factor = 10 ** scale;
    const current = Number(m[1]) * factor + (m[3] ? Number(m[3]) : 0);
    if (!Number.isSafeInteger(current)) return original;
    const next = current + delta * factor;
    if (!Number.isSafeInteger(next)) return original;
    const clamped = Math.max(0, next);
    const rest = m[4] ?? '';
    if (!m[2]) return String(clamped) + rest;
    const whole = Math.trunc(clamped / factor);
    const fraction = String(clamped % factor).padStart(scale, '0');
    return `${whole}${m[2]}${fraction}${rest}`;
};

// "Bump" for the duplicate-item warning: the next quantity for an item already on the list.
// Empty means one, so it becomes "2". Free text with no leading number ("some", "kilka") cannot be
// bumped and returns null (the button is hidden). Numbered text uses the same step as the sheet.
export const bumpQuantity = (q: string | null | undefined): string | null => {
    const cur = (q ?? '').trim();
    if (cur === '') return '2';
    const next = stepQuantity(cur, 1);
    return next === cur ? null : next;
};

/** Voice review shows a blank quantity as one. The first tap writes that count; it does not go below 1. */
export const stepVoiceQuantity = (q: string | null | undefined, delta: number): string => {
    if ((q ?? '').trim() === '') return String(Math.max(1, 1 + delta));
    return stepQuantity(q, delta);
};

// Mirror of ShoppingItem::normalizeName (PHP): lower-case, whitespace collapsed, surrounding punctuation
// dropped. Used only to find the existing row the server's duplicate warning refers to (for "Bump").
// Built-in unit keys. The key is also the symbol stored in the legacy quantity string.
export const BUILTIN_UNIT_KEYS = [
    'pcs',
    'pkg',
    'multipack',
    'kg',
    'g',
    'l',
    'ml',
    'bottle',
    'can',
    'jar',
    'carton',
    'bunch',
    'roll',
    'pair',
    'bag',
    'sachet',
    'tray',
    'tube',
    'set',
    'portion',
] as const;

/** Locale-aware label order. Comparison is base-letter, so accents and case do not split a pair. */
export const byLocaleLabel = <T extends { label: string }>(rows: T[], locale: string): T[] =>
    [...rows].sort((a, b) => a.label.localeCompare(b.label, locale, { sensitivity: 'base' }));

/** Canonical amount ("1,50" → "1.50"). Null when empty or not a safe decimal. No float. */
export const parseAmount = (raw: string | null | undefined): string | null => {
    const cur = (raw ?? '').trim();
    const m = /^(\d{1,12})(?:[.,](\d{1,6}))?$/.exec(cur);
    if (!m) return null;
    const whole = m[1].replace(/^0+(?=\d)/, '');
    return m[2] ? `${whole}.${m[2]}` : whole;
};

/** Move a structured amount by one whole unit. "1.10" + 1 is "2.10". An empty field starts at 0. */
export const stepAmount = (raw: string | null | undefined, delta: number): string => {
    const cur = (raw ?? '').trim();
    if (cur === '') return String(Math.max(0, delta));
    const canonical = parseAmount(cur);
    if (!canonical) return cur;
    const m = /^(\d+)(?:\.(\d+))?$/.exec(canonical);
    if (!m) return cur;
    const scale = m[2]?.length ?? 0;
    const factor = 10 ** scale;
    const current = Number(m[1]) * factor + (m[2] ? Number(m[2]) : 0);
    if (!Number.isSafeInteger(current)) return cur;
    const next = current + delta * factor;
    if (!Number.isSafeInteger(next)) return cur;
    const clamped = Math.max(0, next);
    if (!m[2]) return String(clamped);
    const whole = Math.trunc(clamped / factor);
    const fraction = String(clamped % factor).padStart(scale, '0');
    return `${whole}.${fraction}`;
};

export const composeQuantity = (amount: string, suffix: string | null): string => {
    const canonical = parseAmount(amount);
    if (!canonical) return '';
    return suffix ? `${canonical} ${suffix}` : canonical;
};

export const unitSuffix = (unit: string | null, units: { slug: string; name: string }[]): string | null => {
    if (!unit) return null;
    if ((BUILTIN_UNIT_KEYS as readonly string[]).includes(unit)) return unit;
    return units.find((u) => u.slug === unit)?.name ?? unit;
};

type UnitLabelFn = (key: string, params?: Record<string, string | number>) => string;

const countedAmount = (amount?: string | null): number | undefined => {
    const canonical = parseAmount(amount ?? '');
    if (!canonical) return undefined;
    const n = Number(canonical);
    return Number.isFinite(n) ? n : undefined;
};

/** Short locale label for compact quantity display. Canonical keys stay unchanged. */
export const unitShortSuffix = (
    unit: string | null,
    units: { slug: string; name: string }[],
    t: UnitLabelFn,
    amount?: string | null,
): string | null => {
    if (!unit) return null;
    if ((BUILTIN_UNIT_KEYS as readonly string[]).includes(unit)) {
        const key = `shopping.unit_${unit}_short`;
        const count = countedAmount(amount);
        const short = count === undefined ? t(key) : t(key, { count });
        return short === key ? unit : short;
    }
    return units.find((u) => u.slug === unit)?.name ?? unit;
};

export type DisplayQuantityItem = {
    quantity: string | null;
    quantityMode?: string | null;
    quantityAmount?: string | null;
    quantityUnit?: string | null;
};

/** Compact quantity for lists, steppers, and previews. Free text and custom names stay as stored. */
export const displayItemQuantity = (item: DisplayQuantityItem, units: { slug: string; name: string }[], t: UnitLabelFn): string | null => {
    if (item.quantityMode === 'structured' && item.quantityAmount) {
        return composeQuantity(item.quantityAmount, unitShortSuffix(item.quantityUnit ?? null, units, t, item.quantityAmount)) || item.quantity;
    }
    return item.quantity;
};

export type QuantityState = {
    quantity: string | null;
    quantityMode?: string | null;
    quantityAmount?: string | null;
    quantityUnit?: string | null;
};

/** Next quantity for the duplicate warning. Structured items step the amount. Free text uses bumpQuantity. */
export const bumpItem = (
    item: QuantityState,
    units: { slug: string; name: string }[] = [],
): { quantity: string; payload: Record<string, unknown> } | null => {
    if (item.quantityMode === 'structured' && item.quantityAmount) {
        const next = stepAmount(item.quantityAmount, 1);
        const preview = composeQuantity(next, unitSuffix(item.quantityUnit ?? null, units));
        if (!preview) return null;
        return {
            quantity: preview,
            payload: { quantity_mode: 'structured', quantity_amount: next, quantity_unit: item.quantityUnit ?? null },
        };
    }
    const next = bumpQuantity(item.quantity);
    return next === null ? null : { quantity: next, payload: { quantity: next } };
};

export const normalizeItemName = (name: string): string =>
    name
        .trim()
        .toLowerCase()
        .replace(/\s+/g, ' ')
        .replace(/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/gu, '');
