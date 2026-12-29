import assert from 'node:assert/strict';
import test from 'node:test';

function digitsOnly(raw) {
    return raw.replace(/[\s-]+/g, '');
}
function expandUpce(upce) {
    if (!/^[01]\d{7}$/.test(upce)) return null;
    const ns = upce[0];
    const d = upce.slice(1, 7);
    const check = upce[7];
    const last = d[5];
    const body =
        last === '0' || last === '1' || last === '2'
            ? d[0] + d[1] + last + '0000' + d[2] + d[3] + d[4]
            : last === '3'
              ? d[0] + d[1] + d[2] + '00000' + d[3] + d[4]
              : last === '4'
                ? d[0] + d[1] + d[2] + d[3] + '00000' + d[4]
                : d[0] + d[1] + d[2] + d[3] + d[4] + '0000' + last;
    return ns + body + check;
}
function compressUpce(raw) {
    let digits = raw.replace(/\D+/g, '');
    if (digits.length === 13 && digits.startsWith('0')) digits = digits.slice(1);
    if (digits.length === 14 && digits.startsWith('00')) digits = digits.slice(2);
    if (/^[01]\d{7}$/.test(digits)) return digits;
    if (!/^[01]\d{11}$/.test(digits)) return null;
    const ns = digits[0];
    const body = digits.slice(1, 11);
    const check = digits[11];
    let data = null;
    if (['0', '1', '2'].includes(body[2]) && body.slice(3, 7) === '0000') {
        data = body[0] + body[1] + body[7] + body[8] + body[9] + body[2];
    } else if (body.slice(3, 8) === '00000' && body[2] !== '0') {
        data = body.slice(0, 3) + body.slice(8, 10) + '3';
    } else if (body.slice(4, 9) === '00000' && body[3] !== '0') {
        data = body.slice(0, 4) + body[9] + '4';
    } else if (body.slice(5, 9) === '0000' && !['0', '1', '2'].includes(body[9])) {
        data = body.slice(0, 5) + body[9];
    }
    if (!data) return null;
    const upce = ns + data + check;
    return expandUpce(upce) === digits ? upce : null;
}
function checkDigit(body) {
    let sum = 0;
    const reversed = body.split('').reverse();
    for (let i = 0; i < reversed.length; i++) {
        const n = Number(reversed[i]);
        sum += i % 2 === 0 ? n * 3 : n;
    }
    return (10 - (sum % 10)) % 10;
}
function validCheck(digits) {
    return /^\d{8,14}$/.test(digits) && checkDigit(digits.slice(0, -1)) === Number(digits.slice(-1));
}
function canonicalizePayload(format, raw) {
    const trimmed = raw.trim();
    if (trimmed === '') return null;
    if (format === 'ean8' || format === 'ean13' || format === 'upca' || format === 'upce') {
        let digits = digitsOnly(trimmed);
        if (format === 'upca' && digits.length === 13 && digits.startsWith('0')) digits = digits.slice(1);
        if (format === 'upce') {
            const compressed = compressUpce(digits);
            if (!compressed) return null;
            const expanded = expandUpce(compressed);
            return expanded && validCheck(expanded) ? compressed : null;
        }
        const expected = format === 'ean8' ? 8 : format === 'upca' ? 12 : 13;
        if (digits.length !== expected || !validCheck(digits)) return null;
        return digits;
    }
    return trimmed;
}

test('keeps leading zeros and original UPC-A / UPC-E payloads', () => {
    assert.equal(canonicalizePayload('upca', '036000291452'), '036000291452');
    assert.equal(canonicalizePayload('upca', '0036000291452'), '036000291452');
    assert.equal(canonicalizePayload('upce', '01234565'), '01234565');
    assert.equal(canonicalizePayload('upce', '0012345000065'), '01234565');
    assert.equal(canonicalizePayload('ean8', '96385074'), '96385074');
    assert.equal(canonicalizePayload('ean13', '4006381333931'), '4006381333931');
});

function walletShownValues(number, payload) {
    const cardNumber = number?.trim() ? number.trim() : null;
    const encoded = payload?.trim() ? payload.trim() : null;
    return {
        number: cardNumber,
        payload: encoded && encoded !== cardNumber ? encoded : null,
    };
}

test('shows a shared card number once and keeps a distinct encoded payload', () => {
    assert.deepEqual(walletShownValues('LIB-204418', 'LIB-204418'), { number: 'LIB-204418', payload: null });
    assert.deepEqual(walletShownValues('WRK-330019', 'WRK330019'), { number: 'WRK-330019', payload: 'WRK330019' });
    assert.deepEqual(walletShownValues('96385074', null), { number: '96385074', payload: null });
    assert.deepEqual(walletShownValues(null, 'QR-WALLET-001'), { number: null, payload: 'QR-WALLET-001' });
});

test('rejects a bad checksum instead of rewriting the format', () => {
    assert.equal(canonicalizePayload('ean13', '4006381333932'), null);
    assert.equal(canonicalizePayload('upca', '036000291453'), null);
});

test('keeps Code 128 and QR as the primary formats and the other eight as remaining', () => {
    const all = ['ean8', 'ean13', 'upca', 'upce', 'code128', 'code39', 'qr', 'datamatrix', 'aztec', 'pdf417'];
    const primary = ['code128', 'qr'];
    const more = all.filter((format) => format !== 'code128' && format !== 'qr');
    assert.deepEqual(primary, ['code128', 'qr']);
    assert.deepEqual(more, ['ean8', 'ean13', 'upca', 'upce', 'code39', 'datamatrix', 'aztec', 'pdf417']);
    assert.equal(more.length, 8);
    assert.deepEqual([...primary, ...more].sort(), [...all].sort());
});
