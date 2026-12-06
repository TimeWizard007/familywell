import assert from 'node:assert/strict';
import { test } from 'node:test';

import { arrangeActive, comparePurchased, defaultShoppingUi, groupByLabel } from './shopping-view.ts';

const locale = 'en';
const item = (id, name, extra = {}) => ({ id, name, department: 'produce', store: 'Lidl', boughtAt: null, ...extra });

test('defaults are list, shop order, and no confirmation', () => {
    assert.deepEqual(defaultShoppingUi, {
        display: 'list',
        grouping: 'shop_order',
        confirmPurchase: false,
        confirmRestore: false,
    });
});

test('name mode is alphabetical and shop order can keep added order', () => {
    const rows = [item(2, 'Milk'), item(1, 'Apples'), item(3, 'milk')];
    const named = arrangeActive(rows, 'name', 'aisle', locale, { noShop: 'No shop', department: (s) => s }, () => []);
    assert.deepEqual(named[0].items.map((i) => i.id), [1, 2, 3]);
    const added = arrangeActive(rows, 'shop_order', 'added', locale, { noShop: 'No shop', department: (s) => s }, () => []);
    assert.deepEqual(added[0].items.map((i) => i.id), [2, 1, 3]);
});

test('shop grouping uses the primary shop once and keeps an item with no shop', () => {
    const rows = [item(1, 'Bread', { store: 'Aldi' }), item(2, 'Soap', { store: '' }), item(3, 'Apples', { store: 'Aldi' })];
    const groups = arrangeActive(rows, 'shop', 'aisle', locale, { noShop: 'No shop', department: (s) => s }, () => []);
    assert.deepEqual(
        groups.map((g) => [g.label, g.items.map((i) => i.name)]),
        [
            ['Aldi', ['Apples', 'Bread']],
            ['No shop', ['Soap']],
        ],
    );
    assert.equal(groups.reduce((n, g) => n + g.items.length, 0), 3);
});

test('department grouping sorts by the visible label and keeps an archived label', () => {
    const rows = [item(1, 'Rice', { department: 'pantry' }), item(2, 'Apple', { department: 'produce' })];
    const groups = groupByLabel(
        rows,
        (row) => row.department,
        (slug) => (slug === 'produce' ? 'Fruit & Vegetables (Archived)' : 'Dry Goods'),
        locale,
    );
    assert.equal(groups[0].label, 'Dry Goods');
    assert.equal(groups[1].label, 'Fruit & Vegetables (Archived)');
    assert.deepEqual(groups[1].items.map((i) => i.name), ['Apple']);
});

test('shop order asks the existing walk for its sections', () => {
    const walked = [{ key: 'lidl:produce', label: 'Lidl · Fruit', items: [item(9, 'Pear')] }];
    const groups = arrangeActive([item(9, 'Pear')], 'shop_order', 'aisle', locale, { noShop: 'No shop', department: (s) => s }, () => walked);
    assert.equal(groups[0].label, 'Lidl · Fruit');
});

test('purchased items sort by date, then id, with missing dates last', () => {
    const rows = [
        { id: 1, boughtAt: '2026-12-01T10:00:00Z' },
        { id: 4, boughtAt: null },
        { id: 3, boughtAt: '2026-12-06T10:00:00Z' },
        { id: 2, boughtAt: '2026-12-06T10:00:00Z' },
    ];
    assert.deepEqual([...rows].sort(comparePurchased).map((row) => row.id), [3, 2, 1, 4]);
});
