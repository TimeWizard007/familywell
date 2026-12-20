// Local shopping multi-selection. Items are unique by id even when a shop filter
// renders the same product under more than one group.

export type GroupCheck = 'checked' | 'unchecked' | 'partial';

export const BULK_MAX = 100;

export const uniqueIds = (ids: number[]): number[] => [...new Set(ids)];

export const groupCheck = (ids: number[], selected: ReadonlySet<number>): GroupCheck => {
    const unique = uniqueIds(ids);
    if (unique.length === 0) return 'unchecked';
    const n = unique.filter((id) => selected.has(id)).length;
    if (n === 0) return 'unchecked';
    if (n === unique.length) return 'checked';

    return 'partial';
};

export const toggleId = (selected: ReadonlySet<number>, id: number): Set<number> => {
    const next = new Set(selected);
    if (next.has(id)) next.delete(id);
    else next.add(id);

    return next;
};

export const setIds = (selected: ReadonlySet<number>, ids: number[], on: boolean): Set<number> => {
    const next = new Set(selected);
    for (const id of uniqueIds(ids)) {
        if (on) next.add(id);
        else next.delete(id);
    }

    return next;
};

export const pruneSelection = (selected: ReadonlySet<number>, liveIds: Iterable<number>): Set<number> => {
    const live = liveIds instanceof Set ? liveIds : new Set(liveIds);
    const next = new Set<number>();
    for (const id of selected) {
        if (live.has(id)) next.add(id);
    }
    if (next.size === selected.size) return selected instanceof Set ? selected : next;

    return next;
};
