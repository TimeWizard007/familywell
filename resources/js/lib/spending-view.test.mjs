import assert from 'node:assert/strict';
import test from 'node:test';

import { groupByCategory } from './spending-view.ts';

const label = (key) => ({ food: 'Food', gifts: 'Gifts', zoo: 'Zoo trip' })[key] ?? key;

test('groups each expense once, newest first, and skips empty categories', () => {
    const groups = groupByCategory(
        [
            { id: 1, category: 'food', converted: 100, date: '2026-12-01' },
            { id: 2, category: 'gifts', converted: 50, date: '2026-12-02' },
            { id: 3, category: 'food', converted: 20, date: '2026-12-03' },
            { id: 4, category: 'food', converted: 20, date: '2026-12-03' },
        ],
        label,
        'name',
        'en',
    );
    assert.deepEqual(
        groups.map((g) => g.key),
        ['food', 'gifts'],
    );
    assert.deepEqual(
        groups[0].items.map((i) => i.id),
        [4, 3, 1],
    );
    assert.equal(groups[0].total, 140);
    assert.equal(groups[0].count, 3);
    assert.equal(groups.reduce((n, g) => n + g.count, 0), 4);
});

test('amount order uses the subtotal, then the name', () => {
    const groups = groupByCategory(
        [
            { id: 1, category: 'zoo', converted: 10, date: '2026-12-01' },
            { id: 2, category: 'food', converted: 10, date: '2026-12-01' },
            { id: 3, category: 'gifts', converted: 40, date: '2026-12-01' },
        ],
        label,
        'amount',
        'en',
    );
    assert.deepEqual(
        groups.map((g) => g.key),
        ['gifts', 'food', 'zoo'],
    );
});
