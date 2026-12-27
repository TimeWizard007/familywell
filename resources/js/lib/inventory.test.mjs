import assert from 'node:assert/strict';
import { register } from 'node:module';
import { test } from 'node:test';

register(new URL('./inventory-node-loader.mjs', import.meta.url));

const { qtyWithUnit, signedQtyWithUnit, unitLabel, unitName } = await import('./inventory.ts');

const dict = {
    'inventory.unit_pieces': 'szt.',
    'inventory.unit_packs': 'opak.',
    'inventory.unit_boxes': 'pud.',
    'inventory.unit_boxes_full': 'Pudełka',
    'shopping.unit_pcs': 'Sztuki',
    'shopping.unit_pkg': 'Opakowania',
    'shopping.unit_pcs_short': 'szt.',
};

const t = (key) => dict[key] ?? key;

test('inventory unit labels stay presentation-only and keep custom units', () => {
    assert.equal(unitLabel(t, 'pieces'), 'szt.');
    assert.equal(unitLabel(t, 'pcs'), 'szt.');
    assert.equal(unitLabel(t, 'packs'), 'opak.');
    assert.equal(unitLabel(t, 'pkg'), 'opak.');
    assert.equal(unitLabel(t, 'crate'), 'crate');
    assert.equal(unitName(t, 'pieces'), 'Sztuki');
    assert.equal(unitName(t, 'packs'), 'Opakowania');
    assert.equal(unitName(t, 'boxes'), 'Pudełka');
    assert.equal(unitName(t, 'heirloom'), 'heirloom');
});

test('stock and movement quantities keep exact values and attach a known unit', () => {
    assert.equal(qtyWithUnit(t, '12.000000', 'pieces'), '12 szt.');
    assert.equal(qtyWithUnit(t, '0', 'packs'), '0 opak.');
    assert.equal(qtyWithUnit(t, null, 'pieces', 'Unknown'), 'Unknown');
    assert.equal(qtyWithUnit(t, '4', null), '4');
    assert.equal(qtyWithUnit(t, '3', 'crate'), '3 crate');
    assert.equal(signedQtyWithUnit(t, '2.000000', 'pieces'), '+2 szt.');
    assert.equal(signedQtyWithUnit(t, '-1', 'packs'), '−1 opak.');
    assert.equal(signedQtyWithUnit(t, '-1.250000', null), '−1.25');
});
