import assert from 'node:assert/strict';
import { test } from 'node:test';

import { categoryChoices } from './categories.ts';

const labels = {
    'spending.category_food': 'Food',
    'spending.category_transport': 'Transport',
    'spending.category_other': 'Other',
};
const t = (key) => labels[key] ?? key;
const cat = (key, name, extra = {}) => ({ key, name, icon: 'tag', color: '#9A8C7A', isDefault: false, ...extra });

test('categories sort by the visible label and keep Other last', () => {
    const rows = [
        cat('transport', 'Transport', { isDefault: true, icon: 'Car' }),
        cat('zebra', 'Zebra'),
        cat('food', 'Food', { isDefault: true, icon: 'Utensils' }),
        cat('other', 'Other', { isDefault: true, icon: 'MoreHorizontal' }),
        cat('old', 'Old', { archived: true }),
    ];
    assert.deepEqual(categoryChoices(rows, t, 'en').map((c) => c.key), ['food', 'transport', 'zebra', 'other']);
});

test('an archived category stays available only when the expense already uses it', () => {
    const rows = [cat('other', 'Other', { isDefault: true }), cat('old', 'Old', { archived: true })];
    assert.deepEqual(categoryChoices(rows, t, 'sv', 'old').map((c) => c.key), ['old', 'other']);
});
