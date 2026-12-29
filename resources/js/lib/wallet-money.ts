// Exact two-decimal preview for voucher remaining. Display only; the server uses WalletMoney.
export function previewRemaining(remaining: string | null, amount: string): string | null {
    const left = cents(remaining ?? '');
    const used = cents(amount);
    if (left === null || used === null) return null;
    if (used <= 0 || used > left) return null;
    return fromCents(left - used);
}

function cents(raw: string): number | null {
    const value = raw.trim().replace(',', '.');
    if (!/^\d+(\.\d{1,2})?$/.test(value)) return null;
    const [whole, frac = ''] = value.split('.');
    return Number(whole) * 100 + Number((frac + '00').slice(0, 2));
}

function fromCents(value: number): string {
    const sign = value < 0 ? '-' : '';
    const abs = Math.abs(value);
    return `${sign}${Math.floor(abs / 100)}.${String(abs % 100).padStart(2, '0')}`;
}

export function shoppingSessionKey(scope: string): string {
    const storageKey = `familywell:shopWallet:${scope}`;
    try {
        const existing = sessionStorage.getItem(storageKey);
        if (existing) return existing;
        const next = typeof crypto !== 'undefined' && crypto.randomUUID ? crypto.randomUUID() : String(Date.now());
        sessionStorage.setItem(storageKey, next);
        return next;
    } catch {
        return typeof crypto !== 'undefined' && crypto.randomUUID ? crypto.randomUUID() : String(Date.now());
    }
}
