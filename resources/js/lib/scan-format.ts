export const RETAIL_FORMATS = ['ean8', 'ean13', 'upca', 'upce'] as const;
export type RetailFormat = (typeof RETAIL_FORMATS)[number];

export const DETECTOR_FORMATS = ['ean_8', 'ean_13', 'upc_a', 'upc_e', 'qr_code'] as const;

export function detectorToRetail(format: string | null | undefined): RetailFormat | 'qr' | null {
    switch (format) {
        case 'ean_8':
        case 'ean8':
            return 'ean8';
        case 'ean_13':
        case 'ean13':
            return 'ean13';
        case 'upc_a':
        case 'upca':
            return 'upca';
        case 'upc_e':
        case 'upce':
            return 'upce';
        case 'qr_code':
        case 'qr':
            return 'qr';
        default:
            return null;
    }
}

export function digitsOnly(raw: string): string {
    return raw.replace(/[\s-]+/g, '');
}

export function looksLikeUrl(raw: string): boolean {
    const value = raw.trim();
    return value.startsWith('/') || /^[a-z][a-z0-9+.-]*:/i.test(value);
}

export function needsExplicitFormat(raw: string, format?: string | null): boolean {
    if (looksLikeUrl(raw)) return false;
    const digits = digitsOnly(raw);
    return /^\d{8}$/.test(digits) && !format;
}

export function preserveLeadingZeros(raw: string): string {
    return raw.trim();
}

export function sameScan(a: string, b: string): boolean {
    return preserveLeadingZeros(a) === preserveLeadingZeros(b);
}

export type ScanHold = { value: string | null; handling: boolean };

export function acceptDetection(hold: ScanHold, next: string): { hold: ScanHold; accepted: boolean } {
    const value = preserveLeadingZeros(next);
    if (value === '') return { hold, accepted: false };
    if (hold.handling && hold.value !== null && sameScan(hold.value, value)) {
        return { hold, accepted: false };
    }
    return { hold: { value, handling: true }, accepted: true };
}

export function releaseScan(hold: ScanHold): ScanHold {
    return { value: hold.value, handling: false };
}

export function scanAgain(): ScanHold {
    return { value: null, handling: false };
}
