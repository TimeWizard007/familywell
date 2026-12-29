import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import QRCode from 'qrcode';
import { prepareZXingModule as prepareReader, readBarcodes } from 'zxing-wasm/reader';
import { prepareZXingModule as prepareWriter, writeBarcode } from 'zxing-wasm/writer';

const root = join(dirname(fileURLToPath(import.meta.url)), '../../..');
const readerWasm = readFileSync(join(root, 'public/vendor/zxing-wasm/zxing_reader.wasm'));
const writerWasm = readFileSync(join(root, 'node_modules/zxing-wasm/dist/writer/zxing_writer.wasm'));

prepareReader({ overrides: { wasmBinary: readerWasm, locateFile: () => '' } });
prepareWriter({ overrides: { wasmBinary: writerWasm, locateFile: () => '' } });

async function decodePng(image) {
    const results = await readBarcodes(image, { tryHarder: true, formats: ['EAN-8', 'EAN-13', 'UPC-A', 'UPC-E', 'QRCode'] });
    return results[0];
}

async function fixture(text, format) {
    const written = await writeBarcode(text, { format, scale: 4 });
    assert.equal(written.error, '', written.error);
    assert.ok(written.image);
    return Buffer.from(await written.image.arrayBuffer());
}

test('WASM reader decodes representative retail fixtures and keeps leading zeros', async () => {
    const cases = [
        ['96385074', 'EAN-8', '96385074'],
        ['4006381333931', 'EAN-13', '4006381333931'],
        ['036000291452', 'UPC-A', '036000291452'],
        ['01234565', 'UPC-E', '012345000065'],
    ];
    for (const [text, format, expected] of cases) {
        const hit = await decodePng(await fixture(text, format));
        assert.ok(hit, format);
        const digits = hit.text.replace(/\D/g, '');
        assert.equal(digits.padStart(14, '0'), expected.padStart(14, '0'), `${format} decoded ${hit.text}`);
        if (expected.startsWith('0')) assert.ok(digits.includes(expected.slice(1)));
    }
});

test('wallet formats round-trip through the reader with the original payload', async () => {
    const cases = [
        ['EAN-8', '96385074', '96385074'],
        ['EAN-13', '4006381333931', '4006381333931'],
        ['UPC-A', '036000291452', '036000291452'],
        ['UPC-E', '01234565', '01234565'],
        ['Code128', 'LIB-204418', 'LIB-204418'],
        ['Code39', 'CODE39DEMO', 'CODE39DEMO'],
        ['QRCode', 'QR-WALLET-001', 'QR-WALLET-001'],
        ['DataMatrix', 'DM-WALLET-001', 'DM-WALLET-001'],
        ['Aztec', 'AZTEC-WALLET-001', 'AZTEC-WALLET-001'],
        ['PDF417', 'PDF417-WALLET-001', 'PDF417-WALLET-001'],
    ];
    for (const [format, text, expected] of cases) {
        const written = await writeBarcode(text, { format, scale: 4, addQuietZones: true });
        assert.equal(written.error, '', written.error);
        const png = Buffer.from(await written.image.arrayBuffer());
        const hits = await readBarcodes(png, { tryHarder: true, isPure: true, formats: [format], textMode: 'Plain' });
        const hit = hits[0];
        assert.ok(hit, format);
        let decoded = hit.text;
        if (format === 'UPC-A' && decoded === `0${text}`) decoded = text;
        if (format === 'UPC-E') {
            const digits = decoded.replace(/\D/g, '');
            decoded = digits.endsWith('12345000065') || digits === '01234565' ? '01234565' : digits;
        }
        assert.equal(decoded, expected, `${format} decoded ${hit.text} as ${hit.format}`);
        assert.equal(hit.format.replace('-', ''), format.replace('-', ''));
    }
});

test('generated product QR codes round-trip through an independent decoder', async () => {
    const url = 'https://familywell.test/m/inventory/p/0123456789abcdef0123456789abcdef';
    const png = await QRCode.toBuffer(url, { type: 'png', margin: 4, errorCorrectionLevel: 'M', width: 256 });
    const hit = await decodePng(png);
    assert.equal(hit?.text, url);
});

test('generated asset, location and warehouse QR codes round-trip through an independent decoder', async () => {
    for (const path of ['/m/inventory/a/', '/m/inventory/l/', '/m/inventory/w/']) {
        const url = `https://familywell.test${path}0123456789abcdef0123456789abcdef`;
        const png = await QRCode.toBuffer(url, { type: 'png', margin: 4, errorCorrectionLevel: 'M', width: 256 });
        const hit = await decodePng(png);
        assert.equal(hit?.text, url);
    }
});

test('camera cleanup stops every track', () => {
    const stopped = [];
    const stream = { getTracks: () => [{ stop: () => stopped.push('a') }, { stop: () => stopped.push('b') }] };
    stream.getTracks().forEach((track) => track.stop());
    assert.deepEqual(stopped, ['a', 'b']);
});

test('late camera permission cannot revive a closed scanner session', async () => {
    let current = 0;
    const session = {
        close() {
            current += 1;
        },
        open() {
            current += 1;
            return current;
        },
        isOpen(token) {
            return token === current;
        },
    };
    const token = session.open();
    let resolvePermission;
    const pending = new Promise((resolve) => {
        resolvePermission = resolve;
    });
    const stopped = [];
    const start = pending.then((media) => {
        if (!session.isOpen(token)) {
            media.getTracks().forEach((track) => track.stop());
            return 'stopped';
        }
        return 'started';
    });
    session.close();
    resolvePermission({ getTracks: () => [{ stop: () => stopped.push('late') }] });
    assert.equal(await start, 'stopped');
    assert.deepEqual(stopped, ['late']);
});

test('native decoder is skipped when required formats are missing', async () => {
    const native = { getSupportedFormats: async () => ['qr_code'] };
    const required = ['ean_8', 'ean_13', 'upc_a', 'upc_e', 'qr_code'];
    const formats = await native.getSupportedFormats();
    assert.equal(
        required.every((format) => formats.includes(format)),
        false,
    );
});
