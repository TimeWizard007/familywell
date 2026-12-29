import { canonicalizePayload, isWalletFormat, writerFormat, type WalletFormat } from '@/lib/wallet-code';

export const WASM_WRITER_URL = '/vendor/zxing-wasm/zxing_writer.wasm';

let prepared = false;

async function writer() {
    const mod = await import('zxing-wasm/writer');
    if (!prepared) {
        mod.prepareZXingModule({
            overrides: {
                locateFile: (path: string, prefix: string) => (path.endsWith('.wasm') ? WASM_WRITER_URL : `${prefix}${path}`),
            },
        });
        prepared = true;
    }
    return mod;
}

export async function renderWalletCode(payload: string, format: string): Promise<string> {
    if (!isWalletFormat(format)) {
        throw new Error('unsupported');
    }
    const canonical = canonicalizePayload(format, payload);
    if (!canonical) {
        throw new Error('invalid');
    }
    const { writeBarcode } = await writer();
    const written = await writeBarcode(canonical, {
        format: writerFormat(format as WalletFormat),
        scale: format === 'qr' || format === 'datamatrix' || format === 'aztec' ? 8 : 4,
        addQuietZones: true,
        addHRT: false,
    });
    if (written.error || !written.svg) {
        throw new Error(written.error || 'render');
    }
    return `data:image/svg+xml;charset=utf-8,${encodeURIComponent(written.svg)}`;
}
