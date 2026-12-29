import type { BarcodeFormat } from 'barcode-detector/ponyfill';

import { DETECTOR_FORMATS } from '@/lib/scan-format';

export const WASM_READER_URL = '/vendor/zxing-wasm/zxing_reader.wasm';

export type DecodeHit = { rawValue: string; format: string };
export type DecoderKind = 'native' | 'wasm';

type DetectorLike = {
    detect: (source: ImageBitmapSource) => Promise<DecodeHit[]>;
};

type NativeCtor = {
    new (opts?: { formats?: string[] }): DetectorLike;
    getSupportedFormats?: () => Promise<string[]>;
};

const REQUIRED = [...DETECTOR_FORMATS];

export function nativeDetector(): NativeCtor | null {
    const ctor = (globalThis as { BarcodeDetector?: NativeCtor }).BarcodeDetector;
    return typeof ctor === 'function' ? ctor : null;
}

export async function nativeSupportsRequired(ctor: NativeCtor | null = nativeDetector(), required: string[] = REQUIRED): Promise<boolean> {
    if (!ctor || typeof ctor.getSupportedFormats !== 'function') return false;
    try {
        const formats = await ctor.getSupportedFormats();
        return required.every((format) => formats.includes(format));
    } catch {
        return false;
    }
}

export async function createNativeDecoder(required: string[] = REQUIRED): Promise<DetectorLike | null> {
    const ctor = nativeDetector();
    if (!(await nativeSupportsRequired(ctor, required)) || !ctor) return null;
    try {
        return new ctor({ formats: required });
    } catch {
        return null;
    }
}

export async function createWasmDecoder(required: string[] = REQUIRED): Promise<DetectorLike> {
    const ponyfill = await import('barcode-detector/ponyfill');
    ponyfill.prepareZXingModule({
        overrides: {
            locateFile: (path: string, prefix: string) => (path.endsWith('.wasm') ? WASM_READER_URL : `${prefix}${path}`),
        },
    });
    return new ponyfill.BarcodeDetector({ formats: required as BarcodeFormat[] });
}

export async function createDecoder(
    preferNative = true,
    required: string[] = REQUIRED,
): Promise<{ kind: DecoderKind; detect: DetectorLike['detect'] }> {
    if (preferNative) {
        const native = await createNativeDecoder(required);
        if (native) {
            return {
                kind: 'native',
                detect: async (source) => {
                    try {
                        return await native.detect(source);
                    } catch {
                        const wasm = await createWasmDecoder(required);
                        return wasm.detect(source);
                    }
                },
            };
        }
    }
    const wasm = await createWasmDecoder(required);
    return { kind: 'wasm', detect: (source) => wasm.detect(source) };
}

export async function decodeImageSource(source: ImageBitmapSource, required: string[] = REQUIRED): Promise<{ kind: DecoderKind; hits: DecodeHit[] }> {
    const decoder = await createDecoder(true, required);
    return { kind: decoder.kind, hits: await decoder.detect(source) };
}

export function stopStream(stream: MediaStream | null | undefined): void {
    stream?.getTracks().forEach((track) => track.stop());
}

/** Session token so a late getUserMedia resolution cannot revive a closed scanner. */
export function createCameraSession() {
    let current = 0;
    return {
        close() {
            current += 1;
        },
        open() {
            current += 1;
            return current;
        },
        isOpen(token: number) {
            return token === current;
        },
    };
}

export function cameraErrorKey(error: unknown): string {
    const name = error instanceof DOMException ? error.name : '';
    if (name === 'NotAllowedError' || name === 'PermissionDeniedError') return 'inventory.scan_permission_denied';
    if (name === 'NotReadableError' || name === 'TrackStartError') return 'inventory.scan_in_use';
    if (name === 'NotFoundError' || name === 'OverconstrainedError') return 'inventory.scan_no_camera';
    if (name === 'SecurityError') return 'inventory.scan_insecure';
    return 'inventory.scan_unavailable';
}
