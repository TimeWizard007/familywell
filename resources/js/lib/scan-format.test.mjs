import assert from 'node:assert/strict';
import test from 'node:test';

function digitsOnly(raw) {
    return raw.replace(/[\s-]+/g, '');
}
function looksLikeUrl(raw) {
    const value = raw.trim();
    return value.startsWith('/') || /^[a-z][a-z0-9+.-]*:/i.test(value);
}
function needsExplicitFormat(raw, format) {
    if (looksLikeUrl(raw)) return false;
    return /^\d{8}$/.test(digitsOnly(raw)) && !format;
}
function acceptDetection(hold, next) {
    const value = next.trim();
    if (value === '') return { hold, accepted: false };
    if (hold.handling && hold.value !== null && hold.value === value) return { hold, accepted: false };
    return { hold: { value, handling: true }, accepted: true };
}
function scanAgain() {
    return { value: null, handling: false };
}

test('does not guess EAN-8 versus UPC-E for eight-digit manual input', () => {
    assert.equal(needsExplicitFormat('96385074', null), true);
    assert.equal(needsExplicitFormat('96385074', 'ean8'), false);
    assert.equal(needsExplicitFormat('4006381333931', null), false);
});

test('preserves leading zeros and suppresses a repeated detection while handling', () => {
    assert.equal(digitsOnly('0 36000 29145 2'), '036000291452');
    let hold = scanAgain();
    const first = acceptDetection(hold, '0036000291452');
    assert.equal(first.accepted, true);
    const repeat = acceptDetection(first.hold, '0036000291452');
    assert.equal(repeat.accepted, false);
    hold = scanAgain();
    assert.equal(acceptDetection(hold, '0036000291452').accepted, true);
});
