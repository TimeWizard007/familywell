import type { TFn } from '@/lib/i18n';
import { unitShortSuffix } from '@/lib/shopping';

// The item shape the server sends (InventoryItem::toPayload). `quantity` null is the "unknown" state;
// `state` and `bar` are derived server-side so the client never re-implements the rules.
export type InvState = 'good' | 'low' | 'empty' | 'expiring' | 'expired' | 'unknown';

// The units a quantity can be measured in (mirrors InventoryItem::UNITS on the server).
export type InvUnit = 'pieces' | 'g' | 'kg' | 'ml' | 'L' | 'packs' | 'bottles' | 'boxes';

export type InvItem = {
    id: number;
    name: string;
    quantity: number | string | null;
    quantityExact?: string | null;
    unit: string;
    category: string | null;
    location: string | null;
    shop: string | null; // shop NAME (as Shopping stores it), or null for none
    minQuantity: number | string;
    targetQuantity: number | string | null;
    productPublicId?: string | null;
    expiresAt: string | null;
    autoReplenish: boolean;
    notes: string | null;
    // Shopping-loop link (P4). `onShoppingList` is true while the item has an open shopping row (so screens
    // show "Shopping · Added" instead of an Add button); `shoppingListId` deep-links to that list when known.
    onShoppingList: boolean;
    shoppingListId: number | null;
    state: InvState;
    stale: boolean; // fine on stock but gone untouched for a long time (soft nudge; orthogonal to state)
    bar: number | null; // 0..1 fill fraction, or null when there's nothing to measure against
    createdBy: number | null;
    updatedAt: string | null;
};

export type InvCategory = {
    key: string;
    name: string;
    label?: string;
    icon: string;
    color: string;
    isDefault: boolean;
    archived?: boolean;
    builtin?: boolean;
    canDelete?: boolean;
    blockers?: { key: string; count: number; message: string }[];
};

export function assetStatusLabel(t: TFn, asset: { status: string; presentationStatus?: string | null }): string {
    const key = asset.presentationStatus || asset.status;
    return t(`inventory.asset_status_${key}`);
}
export type InvLocation = {
    key: string;
    name: string;
    icon: string;
    isDefault: boolean;
    publicId?: string | null;
    parentId?: number | null;
    depth?: number;
    archived?: boolean;
    warehouseId?: number | null;
    breadcrumb?: {
        warehouse?: { key?: string | null; name?: string; isDefault?: boolean } | null;
        locations?: { key?: string; name: string; isDefault?: boolean }[];
    };
};

// Colour per state, drawn from the theme tokens so it tracks the active skin: green = healthy,
// amber = attention, red = urgent (empty/expired), grey = unknown. `tone` groups them for filters.
export const STATE_META: Record<InvState, { color: string; tone: 'good' | 'warn' | 'bad' | 'muted' }> = {
    good: { color: 'var(--success)', tone: 'good' },
    low: { color: 'var(--warning)', tone: 'warn' },
    expiring: { color: 'var(--warning)', tone: 'warn' },
    empty: { color: 'var(--destructive)', tone: 'bad' },
    expired: { color: 'var(--destructive)', tone: 'bad' },
    unknown: { color: 'var(--muted-foreground)', tone: 'muted' },
};

/** Localised state label (Good / Low / Empty / …). */
export const stateLabel = (t: TFn, state: InvState): string => t(`inventory.state_${state}`);

/**
 * Resolve a category's display label: seeded defaults are localised via i18n
 * (inventory.category_<key>); custom categories fall back to the name the admin typed. `map` is the
 * key => category lookup built from the page's categories payload.
 */
export const catLabel = (t: TFn, key: string | null, map: Record<string, InvCategory>): string => {
    if (!key) return t('inventory.no_category');
    const c = map[key];
    if (c?.label) return c.label;
    if (c && !c.isDefault) return c.name;
    const shared = t(`shopping.aisle_${key.replace(/-/g, '_')}`);
    if (shared !== `shopping.aisle_${key.replace(/-/g, '_')}`) return shared;
    return t(`inventory.category_${key}`);
};

export const warehouseLabel = (t: TFn, warehouse: { key?: string | null; name: string }): string => {
    if (warehouse.key === 'home' && warehouse.name === 'Home') return t('inventory.warehouse_home');
    return warehouse.name;
};

export const locLabel = (t: TFn, key: string | null, map: Record<string, InvLocation>): string => {
    if (!key) return t('inventory.no_location');
    const l = map[key];
    if (l && !l.isDefault) return l.name;
    return t(`inventory.location_${key}`);
};

const crumbPartLabel = (t: TFn, part: { key?: string; name: string; isDefault?: boolean }, map: Record<string, InvLocation>): string => {
    if (part.key && map[part.key]) return locLabel(t, part.key, map);
    if (part.key && part.isDefault !== false) {
        const translated = t(`inventory.location_${part.key}`);
        if (translated !== `inventory.location_${part.key}`) return translated;
    }
    return part.name;
};

export const locationCrumb = (t: TFn, location: InvLocation, map: Record<string, InvLocation>): string => {
    const warehouse = location.breadcrumb?.warehouse;
    const warehouseName = warehouse?.name ? warehouseLabel(t, { key: warehouse.key, name: warehouse.name }) : null;
    const parts = (location.breadcrumb?.locations ?? []).map((part) => crumbPartLabel(t, part, map));
    const path = [warehouseName, ...(parts.length ? parts : [locLabel(t, location.key, map)])].filter(Boolean).join(' / ');
    return path || locLabel(t, location.key, map);
};

/** Canonical inventory keys and shopping aliases that share a meaning. Custom units stay as stored. */
const UNIT_ALIASES: Record<string, string> = {
    pcs: 'pieces',
    pkg: 'packs',
    bottle: 'bottles',
    box: 'boxes',
    l: 'L',
};

const SHOPPING_UNIT: Record<string, string> = {
    pieces: 'pcs',
    packs: 'pkg',
    bottles: 'bottle',
    g: 'g',
    kg: 'kg',
    ml: 'ml',
    L: 'l',
};

const canonicalUnit = (unit: string): string => UNIT_ALIASES[unit] ?? unit;

/** Localised unit abbreviation (pcs / g / kg / …); unknown and custom units render as-is. */
export const unitLabel = (t: TFn, unit: string): string => {
    if (!unit) return unit;
    const key = `inventory.unit_${canonicalUnit(unit)}`;
    const label = t(key);
    if (label !== key) return label;
    const shoppingKey = SHOPPING_UNIT[canonicalUnit(unit)];
    if (shoppingKey) {
        const shortKey = `shopping.unit_${shoppingKey}_short`;
        const short = t(shortKey);
        if (short !== shortKey) return short;
    }
    return unit;
};

export const CANONICAL_STOCK_UNITS = ['pieces', 'g', 'kg', 'ml', 'L', 'packs', 'bottles', 'boxes'] as const;

const SHOPPING_FROM_INVENTORY: Record<string, string> = {
    pieces: 'pcs',
    packs: 'pkg',
    bottles: 'bottle',
    g: 'g',
    kg: 'kg',
    ml: 'ml',
    L: 'l',
};

/** P1 unit label: conventional shorts stay, other units use the full plural form. */
export const createUnitLabel = (t: TFn, unit: string, quantity?: string | null): string => {
    const shopping = SHOPPING_FROM_INVENTORY[canonicalUnit(unit)];
    if (shopping) {
        return unitShortSuffix(shopping, [], t, quantity) ?? unitLabel(t, unit);
    }
    return unitLabel(t, unit);
};

/** Picker label: localised canonical units, otherwise the stored custom name or key. */
export const unitOptionLabel = (t: TFn, unit: { key: string; name?: string | null }): string => {
    const localized = unitName(t, unit.key);
    if (localized !== unit.key) return localized;
    return unit.name || unit.key;
};

/** Full localised unit name for pickers. Falls back to the short label, then the stored key. */
export const unitName = (t: TFn, unit: string): string => {
    if (!unit) return unit;
    const canonical = canonicalUnit(unit);
    const fullKey = `inventory.unit_${canonical}_full`;
    const full = t(fullKey);
    if (full !== fullKey) return full;
    const shoppingKey = SHOPPING_UNIT[canonical];
    if (shoppingKey) {
        const nameKey = `shopping.unit_${shoppingKey}`;
        const name = t(nameKey);
        if (name !== nameKey) return name;
    }
    return unitLabel(t, unit);
};

/** Locale-aware calendar date for rendered ISO values. Native date inputs stay browser-controlled. */
export const invDate = (iso: string | null | undefined): string => {
    if (!iso) return '';
    const locale = typeof document !== 'undefined' ? document.documentElement.lang || 'en' : 'en';
    return new Date(iso.slice(0, 10) + 'T00:00:00').toLocaleDateString(locale, { day: 'numeric', month: 'short', year: 'numeric' });
};

/** "4 pcs" / "Unknown" — the quantity as shown next to an item. */
export const qtyText = (t: TFn, item: Pick<InvItem, 'quantity' | 'quantityExact' | 'unit'>): string => {
    const exact = item.quantityExact ?? (item.quantity == null ? null : String(item.quantity));
    if (exact === null) return t('inventory.qty_unknown');
    return `${fmtNumber(exact)} ${unitLabel(t, item.unit)}`;
};

/** Trim a decimal to a clean display without IEEE stock arithmetic. */
export const fmtNumber = (n: number | string): string => {
    const raw = String(n);
    if (!raw.includes('.')) return raw.replace(/^0+(?=\d)/, '') || '0';
    return raw.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '') || '0';
};

/** Unsigned catalog quantity with a localised unit when the unit is already known. */
export const qtyWithUnit = (t: TFn, quantity: string | null | undefined, unit?: string | null, unknownLabel?: string): string => {
    if (quantity == null) return unknownLabel ?? '';
    const qty = fmtNumber(quantity) || '0';
    return unit ? `${qty} ${unitLabel(t, unit)}` : qty;
};

/** Signed movement delta: +2 / −1. Zero stays unsigned. */
export const signedQty = (delta: string): string => {
    const trimmed = fmtNumber(delta) || '0';
    if (trimmed === '0' || trimmed === '-0') return '0';
    if (trimmed.startsWith('-')) return `−${trimmed.slice(1)}`;
    return `+${trimmed}`;
};

/** Signed movement delta with a localised unit when the unit is already known. */
export const signedQtyWithUnit = (t: TFn, delta: string, unit?: string | null): string => {
    const qty = signedQty(delta);
    return unit ? `${qty} ${unitLabel(t, unit)}` : qty;
};

/** Index category/location payload rows by their `key`, for O(1) label/icon lookups in a render. */
export const byKey = <T extends { key: string }>(rows: T[]): Record<string, T> => Object.fromEntries(rows.map((r) => [r.key, r]));
