// How a shopping page arranges active items, and how purchased items stay in their own order.
// Shop order keeps the family's aisle / A–Z / added choice. The other three modes are the person's own.

export type ShoppingDisplay = 'list' | 'tile';
export type ShoppingGrouping = 'name' | 'shop' | 'department' | 'shop_order';
export type ShopOrder = 'aisle' | 'az' | 'added';

export type ShoppingUi = {
    display: ShoppingDisplay;
    grouping: ShoppingGrouping;
    confirmPurchase: boolean;
    confirmRestore: boolean;
};

export const defaultShoppingUi: ShoppingUi = {
    display: 'list',
    grouping: 'shop_order',
    confirmPurchase: false,
    confirmRestore: false,
};

export type Named = { id: number; name: string };

export type Group<T> = { key: string; label: string; icon?: string; items: T[] };

export const compareNames = (a: Named, b: Named, locale: string): number => {
    const byName = a.name.localeCompare(b.name, locale, { sensitivity: 'base', numeric: true });

    return byName !== 0 ? byName : a.id - b.id;
};

/** Newest purchase first. A missing timestamp stays after every dated purchase. Equal times break by id. */
export const comparePurchased = (a: { id: number; boughtAt?: string | null }, b: { id: number; boughtAt?: string | null }): number => {
    const at = a.boughtAt ? Date.parse(a.boughtAt) : Number.NaN;
    const bt = b.boughtAt ? Date.parse(b.boughtAt) : Number.NaN;
    const aMissing = Number.isNaN(at);
    const bMissing = Number.isNaN(bt);
    if (aMissing && bMissing) return b.id - a.id;
    if (aMissing) return 1;
    if (bMissing) return -1;
    if (at !== bt) return bt - at;

    return b.id - a.id;
};

export const groupByLabel = <T extends Named>(
    items: T[],
    keyOf: (item: T) => string,
    labelOf: (key: string) => string,
    locale: string,
): Group<T>[] => {
    const buckets = new Map<string, T[]>();
    for (const item of items) {
        const key = keyOf(item);
        buckets.set(key, [...(buckets.get(key) ?? []), item]);
    }

    return [...buckets.entries()]
        .map(([key, rows]) => ({
            key,
            label: labelOf(key),
            items: [...rows].sort((a, b) => compareNames(a, b, locale)),
        }))
        .sort((a, b) => a.label.localeCompare(b.label, locale, { sensitivity: 'base', numeric: true }) || a.key.localeCompare(b.key));
};

/**
 * Active items only. `aisleGroups` is the existing shop walk (one section per shop and aisle).
 * Name, shop and department ignore that walk and sort by the visible label.
 */
export const arrangeActive = <T extends Named & { department: string; store: string }>(
    items: T[],
    grouping: ShoppingGrouping,
    shopOrder: ShopOrder,
    locale: string,
    labels: { noShop: string; department: (slug: string) => string },
    aisleGroups: (items: T[]) => Group<T>[],
): Group<T>[] => {
    if (grouping === 'name' || (grouping === 'shop_order' && shopOrder === 'az')) {
        return items.length ? [{ key: 'all', label: '', items: [...items].sort((a, b) => compareNames(a, b, locale)) }] : [];
    }
    if (grouping === 'shop_order' && shopOrder === 'added') {
        return items.length ? [{ key: 'all', label: '', items }] : [];
    }
    if (grouping === 'shop_order') return aisleGroups(items);
    if (grouping === 'shop') {
        return groupByLabel(items, (item) => item.store || '__none__', (key) => (key === '__none__' ? labels.noShop : key), locale);
    }

    return groupByLabel(items, (item) => item.department || 'other', labels.department, locale);
};
