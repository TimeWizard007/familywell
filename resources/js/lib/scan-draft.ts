export type ScanDraft = {
    returnTo: string;
    intent?: string | null;
    productPublicId?: string;
    productId?: number;
    productName?: string;
    packageId?: number | null;
    packageQuantity?: string | null;
    locationId?: number;
    fromLocationId?: number;
    toLocationId?: number;
    shoppingProductId?: number;
    assetPublicId?: string;
    assetInternalId?: number;
    assetName?: string;
};

const KEY = 'fw009.scan.draft';

export function writeScanDraft(draft: ScanDraft): void {
    try {
        sessionStorage.setItem(KEY, JSON.stringify(draft));
    } catch {
        /* storage blocked */
    }
}

export function readScanDraft(): ScanDraft | null {
    try {
        const raw = sessionStorage.getItem(KEY);
        if (!raw) return null;
        return JSON.parse(raw) as ScanDraft;
    } catch {
        return null;
    }
}

export function clearScanDraft(): void {
    try {
        sessionStorage.removeItem(KEY);
    } catch {
        /* storage blocked */
    }
}

export function safeAppPath(path: string | null | undefined, fallback = '/m/inventory/scan'): string {
    const value = (path ?? '').trim();
    if (!value.startsWith('/') || value.startsWith('//') || value.includes('\\')) return fallback;
    if (!/^\/m\/(inventory|shopping)(\/[A-Za-z0-9/_?=&.%-]*)?$/.test(value)) return fallback;
    return value;
}
