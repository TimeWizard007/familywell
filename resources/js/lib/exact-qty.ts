// Display helper for catalog quantities. Values stay decimal strings; this file never uses
// Number, parseFloat, or IEEE arithmetic for stock totals or conversions.

export function trimQty(value: string | null | undefined): string {
    if (value == null || value === '') return '';
    if (!value.includes('.')) return value.replace(/^0+(?=\d)/, '') || '0';
    const trimmed = value.replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
    return trimmed === '' ? '0' : trimmed;
}

export function qtyLabel(value: string | null | undefined, unknownLabel: string): string {
    if (value == null) return unknownLabel;
    return trimQty(value);
}

function parts(value: string): { neg: boolean; whole: string; frac: string } {
    const raw = value.trim().replace(',', '.');
    const neg = raw.startsWith('-');
    const body = (neg ? raw.slice(1) : raw) || '0';
    const [whole, frac = ''] = body.split('.');
    return { neg, whole: whole.replace(/^0+(?=\d)/, '') || '0', frac: frac.padEnd(6, '0').slice(0, 6) };
}

function fromScaled(n: bigint): string {
    const neg = n < 0n;
    const abs = neg ? -n : n;
    const whole = abs / 1000000n;
    const frac = (abs % 1000000n).toString().padStart(6, '0');
    return `${neg ? '-' : ''}${trimQty(`${whole}.${frac}`)}`;
}

function toScaled(value: string): bigint {
    const p = parts(value);
    const n = BigInt(p.whole) * 1000000n + BigInt(p.frac || '0');
    return p.neg ? -n : n;
}

export function addQty(a: string, b: string): string {
    return fromScaled(toScaled(a || '0') + toScaled(b || '0'));
}

export function subQty(a: string, b: string): string {
    const next = toScaled(a || '0') - toScaled(b || '0');
    return next < 0n ? '0' : fromScaled(next);
}
