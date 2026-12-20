import assert from 'node:assert/strict';
import test from 'node:test';

function trimQty(value) {
    if (value == null || value === '') return '';
    if (!value.includes('.')) return value.replace(/^0+(?=\d)/, '') || '0';
    const trimmed = value.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
    return trimmed === '' ? '0' : trimmed;
}

function qtyLabel(value, unknownLabel) {
    if (value == null) return unknownLabel;
    return trimQty(value);
}

test('trims trailing zeros without numeric conversion', () => {
    assert.equal(trimQty('1.500000'), '1.5');
    assert.equal(trimQty('0.000001'), '0.000001');
    assert.equal(qtyLabel(null, 'Unknown'), 'Unknown');
    assert.equal(qtyLabel('2.000000', 'Unknown'), '2');
});

function parts(value) {
    const raw = value.trim().replace(',', '.');
    const neg = raw.startsWith('-');
    const body = (neg ? raw.slice(1) : raw) || '0';
    const [whole, frac = ''] = body.split('.');
    return { neg, whole: whole.replace(/^0+(?=\d)/, '') || '0', frac: frac.padEnd(6, '0').slice(0, 6) };
}
function fromScaled(n) {
    const neg = n < 0n;
    const abs = neg ? -n : n;
    const whole = abs / 1000000n;
    const frac = (abs % 1000000n).toString().padStart(6, '0');
    return `${neg ? '-' : ''}${trimQty(`${whole}.${frac}`)}`;
}
function toScaled(value) {
    const p = parts(value);
    const n = BigInt(p.whole) * 1000000n + BigInt(p.frac || '0');
    return p.neg ? -n : n;
}
function addQty(a, b) {
    return fromScaled(toScaled(a || '0') + toScaled(b || '0'));
}

test('adds decimal strings without IEEE arithmetic', () => {
    assert.equal(addQty('0.1', '0.2'), '0.3');
    assert.equal(addQty('1.5', '0.000001'), '1.500001');
});
