import { expect, test } from '@playwright/test';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { prepareZXingModule, writeBarcode } from 'zxing-wasm/writer';

const readerWasm = readFileSync(join(process.cwd(), 'public/vendor/zxing-wasm/zxing_reader.wasm'));
const writerWasm = readFileSync(join(process.cwd(), 'public/vendor/zxing-wasm/zxing_writer.wasm'));
const ponyfill = readFileSync(join(process.cwd(), 'node_modules/barcode-detector/dist/es/ponyfill.js'));
const exported = readFileSync(join(process.cwd(), 'node_modules/barcode-detector/dist/es/zxing-exported.js'));
prepareZXingModule({ overrides: { wasmBinary: writerWasm, locateFile: () => '' } });

async function png(text: string, format: string): Promise<Buffer> {
    const written = await writeBarcode(text, { format, scale: 4, addQuietZones: true });
    expect(written.error).toBe('');
    return Buffer.from(await written.image!.arrayBuffer());
}

function canonical(format: string, raw: string): string {
    const digits = raw.replace(/\D/g, '');
    if (format === 'upc_a') return digits.slice(-12);
    if (format === 'upc_e') {
        if (digits === '01234565' || digits.endsWith('12345000065')) return '01234565';
    }
    if (format === 'ean_8' || format === 'ean_13') return digits;
    return raw;
}

test('browser detector reads locally generated wallet codes and keeps payloads', async ({ page }) => {
    const fixtures = {
        ean8: await png('96385074', 'EAN-8'),
        ean13: await png('4006381333931', 'EAN-13'),
        upca: await png('036000291452', 'UPC-A'),
        upce: await png('01234565', 'UPC-E'),
        code128: await png('LIB-204418', 'Code128'),
        code39: await png('CODE39DEMO', 'Code39'),
        qr: await png('QR-WALLET-001', 'QRCode'),
        datamatrix: await png('DM-WALLET-001', 'DataMatrix'),
        aztec: await png('AZTEC-WALLET-001', 'Aztec'),
        pdf417: await png('PDF417-WALLET-001', 'PDF417'),
    };

    const images = Object.entries(fixtures)
        .map(([id, buf]) => `<img id="${id}" src="data:image/png;base64,${buf.toString('base64')}" />`)
        .join('\n');

    const html = `<!doctype html><html><body>
      ${images}
      <script type="module">
        import { BarcodeDetector, prepareZXingModule } from '/ponyfill.js';
        prepareZXingModule({
          overrides: {
            locateFile: (path) => path.endsWith('.wasm') ? '/zxing_reader.wasm' : path,
          },
        });
        const detector = new BarcodeDetector({ formats: ['ean_8','ean_13','upc_a','upc_e','code_128','code_39','qr_code','data_matrix','aztec','pdf417'] });
        const wait = (img) => img.complete ? Promise.resolve() : new Promise((resolve) => { img.onload = resolve; });
        window.__decode = async () => {
          const out = {};
          for (const id of ${JSON.stringify(Object.keys(fixtures))}) {
            const img = document.getElementById(id);
            await wait(img);
            const hits = await detector.detect(img);
            out[id] = { value: hits[0]?.rawValue ?? '', format: hits[0]?.format ?? '' };
          }
          return out;
        };
      </script></body></html>`;

    const server = createServer((req, res) => {
        if (req.url === '/ponyfill.js') {
            res.setHeader('content-type', 'text/javascript');
            res.end(ponyfill);
            return;
        }
        if (req.url === '/zxing-exported.js') {
            res.setHeader('content-type', 'text/javascript');
            res.end(exported);
            return;
        }
        if (req.url === '/zxing_reader.wasm') {
            res.setHeader('content-type', 'application/wasm');
            res.end(readerWasm);
            return;
        }
        res.setHeader('content-type', 'text/html');
        res.end(html);
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve as () => void));
    const address = server.address();
    const port = typeof address === 'object' && address ? address.port : 0;
    try {
        await page.goto(`http://127.0.0.1:${port}/`);
        await page.waitForFunction(() => typeof (window as unknown as { __decode?: unknown }).__decode === 'function');
        const result = await page.evaluate(async () => (window as unknown as { __decode: () => Promise<Record<string, { value: string; format: string }>> }).__decode());
        expect(canonical('ean_8', result.ean8.value)).toBe('96385074');
        expect(canonical('ean_13', result.ean13.value)).toBe('4006381333931');
        expect(canonical('upc_a', result.upca.value)).toBe('036000291452');
        expect(canonical('upc_e', result.upce.value)).toBe('01234565');
        expect(result.code128.value).toBe('LIB-204418');
        expect(result.code39.value).toBe('CODE39DEMO');
        expect(result.qr.value).toBe('QR-WALLET-001');
        expect(result.datamatrix.value).toBe('DM-WALLET-001');
        expect(result.aztec.value).toBe('AZTEC-WALLET-001');
        expect(result.pdf417.value).toBe('PDF417-WALLET-001');
        expect(result.code128.format).toBe('code_128');
        expect(result.qr.format).toBe('qr_code');
    } finally {
        server.close();
    }
});
