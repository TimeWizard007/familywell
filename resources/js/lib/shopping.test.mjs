// Quantity stepping for the shopping sheet and the duplicate-item Bump button.
import assert from 'node:assert/strict';
import { test } from 'node:test';

import {
    bumpItem,
    bumpQuantity,
    composeQuantity,
    displayItemQuantity,
    parseAmount,
    quantitySteppable,
    stepAmount,
    stepQuantity,
    stepVoiceQuantity,
    unitShortSuffix,
} from './shopping.ts';

test('integer quantities keep their trailing unit', () => {
    assert.equal(stepQuantity('3 zgrzewki', 1), '4 zgrzewki');
    assert.equal(stepQuantity('3 zgrzewki', -1), '2 zgrzewki');
    assert.equal(stepQuantity('1 gallon', 1), '2 gallon');
    assert.equal(stepQuantity('2', -1), '1');
});

test('decimal quantities keep the separator, the scale, and the unit', () => {
    assert.equal(stepQuantity('1.5 kg', 1), '2.5 kg');
    assert.equal(stepQuantity('1.5 kg', -1), '0.5 kg');
    assert.equal(stepQuantity('1,5 kg', 1), '2,5 kg');
    assert.equal(stepQuantity('1,50 kg', -1), '0,50 kg');
    assert.equal(stepQuantity('10.0 l', 1), '11.0 l');
    assert.equal(stepQuantity('0,5 kg', -1), '0,0 kg');
});

test('unnumbered quantities are left alone', () => {
    assert.equal(stepQuantity('a few', 1), 'a few');
    assert.equal(stepQuantity('kilka', -1), 'kilka');
    assert.equal(stepQuantity('două', 1), 'două');
    assert.equal(quantitySteppable('kilka'), false);
    assert.equal(quantitySteppable('3 zgrzewki'), true);
});

test('empty quantities start at zero and never go negative', () => {
    assert.equal(stepQuantity('', 1), '1');
    assert.equal(stepQuantity('', -1), '0');
    assert.equal(stepQuantity(null, 1), '1');
    assert.equal(stepQuantity('0 zgrzewki', -1), '0 zgrzewki');
    assert.equal(stepQuantity('0,5 kg', -1), '0,0 kg');
    assert.equal(quantitySteppable(''), true);
});

test('duplicate bump still advances a leading number and refuses free text', () => {
    assert.equal(bumpQuantity(''), '2');
    assert.equal(bumpQuantity(null), '2');
    assert.equal(bumpQuantity('1 gallon'), '2 gallon');
    assert.equal(bumpQuantity('2'), '3');
    assert.equal(bumpQuantity('3 zgrzewki'), '4 zgrzewki');
    assert.equal(bumpQuantity('1,5 kg'), '2,5 kg');
    assert.equal(bumpQuantity('some'), null);
    assert.equal(bumpQuantity('kilka'), null);
});

test('structured amounts keep scale and accept a comma or a dot', () => {
    assert.equal(parseAmount('1,50'), '1.50');
    assert.equal(parseAmount('1.5'), '1.5');
    assert.equal(parseAmount('01'), '1');
    assert.equal(parseAmount(''), null);
    assert.equal(parseAmount('-1'), null);
    assert.equal(parseAmount('a few'), null);
    assert.equal(stepAmount('1.10', 1), '2.10');
    assert.equal(stepAmount('1,5', 1), '2.5');
    assert.equal(stepAmount('0.5', -1), '0.0');
    assert.equal(stepAmount('0', -1), '0');
    assert.equal(stepAmount('', 1), '1');
    assert.equal(composeQuantity('1,5', 'kg'), '1.5 kg');
    assert.equal(composeQuantity('3', null), '3');
    assert.equal(composeQuantity('3', 'zgrzewki'), '3 zgrzewki');
});

test('structured bump steps the amount and free-text bump stays on the string', () => {
    const structured = bumpItem({ quantity: '3 zgrzewki', quantityMode: 'structured', quantityAmount: '3', quantityUnit: 'zgrzewki' }, [
        { slug: 'zgrzewki', name: 'zgrzewki' },
    ]);
    assert.deepEqual(structured, {
        quantity: '4 zgrzewki',
        payload: { quantity_mode: 'structured', quantity_amount: '4', quantity_unit: 'zgrzewki' },
    });
    const legacy = bumpItem({ quantity: '3 zgrzewki', quantityMode: null });
    assert.equal(legacy?.quantity, '4 zgrzewki');
    assert.equal(bumpItem({ quantity: 'kilka', quantityMode: null }), null);
});

test('compact quantity display uses the short locale label and leaves free text alone', () => {
    const dict = {
        'shopping.unit_pcs_short': 'szt.',
        'shopping.unit_pkg_short': 'opak.',
        'shopping.unit_kg_short': 'kg',
        'shopping.unit_jar_short': 'słoik',
        'shopping.unit_jar_short_one': 'słoik',
        'shopping.unit_jar_short_few': 'słoiki',
        'shopping.unit_jar_short_many': 'słoików',
        'shopping.unit_jar_short_other': 'słoika',
        'shopping.unit_bag_short': 'torebka',
        'shopping.unit_bag_short_one': 'torebka',
        'shopping.unit_bag_short_few': 'torebki',
        'shopping.unit_bag_short_many': 'torebek',
        'shopping.unit_bag_short_other': 'torebki',
    };
    const t = (key, params) => {
        const n = params?.count;
        if (typeof n === 'number') {
            const form = new Intl.PluralRules('pl').select(n);
            return dict[`${key}_${form}`] ?? dict[`${key}_other`] ?? dict[key] ?? key;
        }
        return dict[key] ?? key;
    };
    assert.equal(unitShortSuffix('pcs', [], t, '1'), 'szt.');
    assert.equal(unitShortSuffix('pkg', [], t, '2'), 'opak.');
    assert.equal(unitShortSuffix('jar', [], t, '1'), 'słoik');
    assert.equal(unitShortSuffix('jar', [], t, '2'), 'słoiki');
    assert.equal(unitShortSuffix('jar', [], t, '5'), 'słoików');
    assert.equal(unitShortSuffix('bag', [], t, '1'), 'torebka');
    assert.equal(unitShortSuffix('bag', [], t, '3'), 'torebki');
    assert.equal(unitShortSuffix('crate', [{ slug: 'crate', name: 'skrzynka' }], t, '2'), 'skrzynka');
    assert.equal(displayItemQuantity({ quantity: '2 pcs', quantityMode: 'structured', quantityAmount: '2', quantityUnit: 'pcs' }, [], t), '2 szt.');
    assert.equal(displayItemQuantity({ quantity: '1 pkg', quantityMode: 'structured', quantityAmount: '1', quantityUnit: 'pkg' }, [], t), '1 opak.');
    assert.equal(
        displayItemQuantity({ quantity: '10 pcs', quantityMode: 'structured', quantityAmount: '10', quantityUnit: 'pcs' }, [], t),
        '10 szt.',
    );
    assert.equal(displayItemQuantity({ quantity: '1 jar', quantityMode: 'structured', quantityAmount: '1', quantityUnit: 'jar' }, [], t), '1 słoik');
    assert.equal(displayItemQuantity({ quantity: '2 jar', quantityMode: 'structured', quantityAmount: '2', quantityUnit: 'jar' }, [], t), '2 słoiki');
    assert.equal(
        displayItemQuantity({ quantity: '5 bag', quantityMode: 'structured', quantityAmount: '5', quantityUnit: 'bag' }, [], t),
        '5 torebek',
    );
    assert.equal(displayItemQuantity({ quantity: '3 zgrzewki', quantityMode: null, quantityAmount: null, quantityUnit: null }, [], t), '3 zgrzewki');
    assert.equal(displayItemQuantity({ quantity: '2', quantityMode: 'structured', quantityAmount: '2', quantityUnit: null }, [], t), '2');
});

test('voice review still treats a blank quantity as one', () => {
    assert.equal(stepVoiceQuantity('', 1), '2');
    assert.equal(stepVoiceQuantity('', -1), '1');
    assert.equal(stepVoiceQuantity('3 zgrzewki', 1), '4 zgrzewki');
    assert.equal(stepVoiceQuantity('1,5 kg', -1), '0,5 kg');
});
