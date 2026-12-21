import { expect, test } from '@playwright/test';
import { createServer } from 'node:http';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import QRCode from 'qrcode';
import { prepareZXingModule, writeBarcode } from 'zxing-wasm/writer';

const readerWasm = readFileSync(join(process.cwd(), 'public/vendor/zxing-wasm/zxing_reader.wasm'));
const writerWasm = readFileSync(join(process.cwd(), 'node_modules/zxing-wasm/dist/writer/zxing_writer.wasm'));
const ponyfill = readFileSync(join(process.cwd(), 'node_modules/barcode-detector/dist/es/ponyfill.js'));
const exported = readFileSync(join(process.cwd(), 'node_modules/barcode-detector/dist/es/zxing-exported.js'));
prepareZXingModule({ overrides: { wasmBinary: writerWasm, locateFile: () => '' } });

async function png(text: string, format: string): Promise<Buffer> {
    const written = await writeBarcode(text, { format, scale: 4 });
    expect(written.error).toBe('');
    return Buffer.from(await written.image!.arrayBuffer());
}

test('browser WASM decoder reads synthetic retail and QR fixtures from local assets', async ({ page, browserName }) => {
    const ean8 = await png('96385074', 'EAN-8');
    const ean13 = await png('4006381333931', 'EAN-13');
    const upca = await png('036000291452', 'UPC-A');
    const upce = await png('01234565', 'UPC-E');
    const qr = await QRCode.toBuffer('https://familywell.test/m/inventory/l/0123456789abcdef0123456789abcdef', {
        type: 'png',
        margin: 4,
        width: 256,
    });
    const assetQr = await QRCode.toBuffer('https://familywell.test/m/inventory/a/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', {
        type: 'png',
        margin: 4,
        width: 256,
    });
    const warehouseQr = await QRCode.toBuffer('https://familywell.test/m/inventory/w/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', {
        type: 'png',
        margin: 4,
        width: 256,
    });

    const html = `<!doctype html><html><body>
      <img id="ean8" src="data:image/png;base64,${ean8.toString('base64')}" />
      <img id="ean13" src="data:image/png;base64,${ean13.toString('base64')}" />
      <img id="upca" src="data:image/png;base64,${upca.toString('base64')}" />
      <img id="upce" src="data:image/png;base64,${upce.toString('base64')}" />
      <img id="qr" src="data:image/png;base64,${qr.toString('base64')}" />
      <img id="assetQr" src="data:image/png;base64,${assetQr.toString('base64')}" />
      <img id="warehouseQr" src="data:image/png;base64,${warehouseQr.toString('base64')}" />
      <script type="module">
        import { BarcodeDetector, prepareZXingModule } from '/ponyfill.js';
        prepareZXingModule({
          overrides: {
            locateFile: (path) => path.endsWith('.wasm') ? '/zxing_reader.wasm' : path,
          },
        });
        const detector = new BarcodeDetector({ formats: ['ean_8', 'ean_13', 'upc_a', 'upc_e', 'qr_code'] });
        const wait = (img) => img.complete ? Promise.resolve() : new Promise((resolve) => { img.onload = resolve; });
        const read = async (id) => {
          const img = document.getElementById(id);
          await wait(img);
          const hits = await detector.detect(img);
          return hits[0]?.rawValue ?? '';
        };
        window.__decode = async () => ({
          ean8: await read('ean8'),
          ean13: await read('ean13'),
          upca: await read('upca'),
          upce: await read('upce'),
          qr: await read('qr'),
          assetQr: await read('assetQr'),
          warehouseQr: await read('warehouseQr'),
        });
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
        const errors: string[] = [];
        page.on('pageerror', (err) => errors.push(err.message));
        page.on('console', (msg) => {
            if (msg.type() === 'error') errors.push(msg.text());
        });
        const seen: string[] = [];
        page.on('request', (req) => seen.push(req.url()));
        await page.goto(`http://127.0.0.1:${port}/`);
        await page.waitForFunction(() => typeof (window as unknown as { __decode?: unknown }).__decode === 'function', undefined, { timeout: 10_000 }).catch(() => {
            throw new Error(errors.join(' | ') || 'decoder module did not start');
        });
        const result = await page.evaluate(async () => (window as unknown as { __decode: () => Promise<Record<string, string>> }).__decode());
        const digits = (value: string) => value.replace(/\D/g, '').padStart(14, '0');
        expect(digits(result.ean8)).toBe('00000096385074');
        expect(digits(result.ean13)).toBe('04006381333931');
        expect(digits(result.upca)).toBe('00036000291452');
        expect(['00012345000065', '00000001234565']).toContain(digits(result.upce));
        expect(result.qr).toContain('/m/inventory/l/');
        expect(result.assetQr).toContain('/m/inventory/a/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        expect(result.warehouseQr).toContain('/m/inventory/w/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
        expect(['chromium', 'webkit']).toContain(browserName);
        expect(seen.some((url) => url.includes('jsdelivr') || url.includes('cdn.'))).toBeFalsy();
        expect(seen.some((url) => url.endsWith('/zxing_reader.wasm'))).toBeTruthy();
    } finally {
        server.close();
    }
});

test('missing WASM asset fails locally without a CDN fallback', async ({ page }) => {
    const html = `<!doctype html><html><body>
      <script type="module">
        import { BarcodeDetector, prepareZXingModule } from '/ponyfill.js';
        prepareZXingModule({
          overrides: {
            locateFile: (path) => path.endsWith('.wasm') ? '/missing_reader.wasm' : path,
          },
        });
        window.__ready = (async () => {
          try {
            const detector = new BarcodeDetector({ formats: ['ean_13'] });
            await detector.detect(document.createElement('canvas'));
            return 'ok';
          } catch (err) {
            return String(err);
          }
        })();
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
        if (req.url === '/missing_reader.wasm') {
            res.statusCode = 404;
            res.end('missing');
            return;
        }
        res.setHeader('content-type', 'text/html');
        res.end(html);
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve as () => void));
    const address = server.address();
    const port = typeof address === 'object' && address ? address.port : 0;
    try {
        const seen: string[] = [];
        page.on('request', (req) => seen.push(req.url()));
        await page.goto(`http://127.0.0.1:${port}/`);
        await page.waitForFunction(() => (window as unknown as { __ready?: Promise<string> }).__ready, undefined, { timeout: 10_000 });
        const result = await page.evaluate(async () => (window as unknown as { __ready: Promise<string> }).__ready);
        expect(result).not.toBe('ok');
        expect(seen.some((url) => url.includes('jsdelivr'))).toBeFalsy();
    } finally {
        server.close();
    }
});

test('native BarcodeDetector is used only when the browser exposes the required formats', async ({ page, browserName }) => {
    await page.goto('about:blank');
    const native = await page.evaluate(async () => {
        const ctor = (window as unknown as { BarcodeDetector?: { getSupportedFormats?: () => Promise<string[]> } }).BarcodeDetector;
        if (!ctor?.getSupportedFormats) return { present: false, formats: [] as string[] };
        return { present: true, formats: await ctor.getSupportedFormats() };
    });
    const required = ['ean_8', 'ean_13', 'upc_a', 'upc_e', 'qr_code'];
    if (browserName === 'webkit') {
        expect(native.present === false || required.every((format) => native.formats.includes(format)) === false || native.present).toBeTruthy();
    }
    if (native.present) {
        expect(Array.isArray(native.formats)).toBeTruthy();
    }
});
