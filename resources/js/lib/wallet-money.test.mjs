import assert from 'node:assert/strict';
import test from 'node:test';

function previewRemaining(remaining, amount) {
    const cents = (raw) => {
        const value = String(raw ?? '').trim().replace(',', '.');
        if (!/^\d+(\.\d{1,2})?$/.test(value)) return null;
        const [whole, frac = ''] = value.split('.');
        return Number(whole) * 100 + Number((frac + '00').slice(0, 2));
    };
    const left = cents(remaining ?? '');
    const used = cents(amount);
    if (left === null || used === null) return null;
    if (used <= 0 || used > left) return null;
    const value = left - used;
    return `${Math.floor(value / 100)}.${String(value % 100).padStart(2, '0')}`;
}

test('voucher remaining preview uses exact cents', () => {
    assert.equal(previewRemaining('32.50', '12.50'), '20.00');
    assert.equal(previewRemaining('32,50', '0.01'), '32.49');
    assert.equal(previewRemaining('10.00', '10.01'), null);
    assert.equal(previewRemaining('10.00', '0'), null);
});
