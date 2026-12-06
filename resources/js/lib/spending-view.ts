export type SpendingDisplay = 'chronological' | 'category';
export type SpendingOrder = 'name' | 'amount';

export type SpendingUi = {
    display: SpendingDisplay;
    categoryOrder: SpendingOrder;
};

export const defaultSpendingUi: SpendingUi = { display: 'chronological', categoryOrder: 'name' };

export type GroupableExpense = {
    id: number;
    category: string;
    converted: number;
    date: string;
};

export type CategoryTotal = { key: string; label: string; total: number; count: number };

// Alphabetical uses the visible label and the active locale. Equal subtotals fall back to that label, then the key.
export function orderCategoryGroups<T extends CategoryTotal>(groups: T[], order: SpendingOrder, locale: string): T[] {
    return [...groups].sort((a, b) => {
        if (order === 'amount' && a.total !== b.total) return b.total - a.total;
        const byName = a.label.localeCompare(b.label, locale, { sensitivity: 'base', numeric: true });
        return byName || a.key.localeCompare(b.key);
    });
}

export type CategoryGroup<T extends GroupableExpense> = {
    key: string;
    label: string;
    total: number;
    count: number;
    items: T[];
};

// One group per category that has an expense. Newest expense first, then the higher id.
// Empty categories are omitted. Equal subtotals fall back to the visible name, then the key.
export function groupByCategory<T extends GroupableExpense>(
    expenses: T[],
    labelFor: (key: string) => string,
    order: SpendingOrder,
    locale: string,
): CategoryGroup<T>[] {
    const buckets = new Map<string, T[]>();
    for (const expense of expenses) {
        const rows = buckets.get(expense.category) ?? [];
        rows.push(expense);
        buckets.set(expense.category, rows);
    }

    const groups = [...buckets.entries()].map(([key, items]) => {
        const sorted = [...items].sort((a, b) => b.date.localeCompare(a.date) || b.id - a.id);
        return {
            key,
            label: labelFor(key),
            total: sorted.reduce((sum, item) => sum + item.converted, 0),
            count: sorted.length,
            items: sorted,
        };
    });

    groups.sort((a, b) => {
        if (order === 'amount' && a.total !== b.total) return b.total - a.total;
        const byName = a.label.localeCompare(b.label, locale, { sensitivity: 'base', numeric: true });
        return byName || a.key.localeCompare(b.key);
    });

    return groups;
}
