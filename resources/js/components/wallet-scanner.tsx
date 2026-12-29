import { Camera, ImagePlus } from 'lucide-react';
import { FormEvent, useCallback, useEffect, useRef, useState } from 'react';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useT } from '@/lib/i18n';
import { cameraErrorKey, createCameraSession, createDecoder, decodeImageSource, stopStream, type DecoderKind } from '@/lib/scan-decoder';
import { acceptDetection, preserveLeadingZeros, scanAgain, type ScanHold } from '@/lib/scan-format';
import { canonicalizePayload, detectorToWallet, isWalletFormat, WALLET_DETECTOR_FORMATS, WALLET_FORMATS, type WalletFormat } from '@/lib/wallet-code';

export type WalletScanHit = { payload: string; format: WalletFormat };

export function WalletScanner({ onScan }: { onScan: (hit: WalletScanHit) => void }) {
    const t = useT();
    const video = useRef<HTMLVideoElement>(null);
    const fileInput = useRef<HTMLInputElement>(null);
    const stream = useRef<MediaStream | null>(null);
    const loop = useRef<number | null>(null);
    const busy = useRef(false);
    const hold = useRef<ScanHold>(scanAgain());
    const decoder = useRef<{ kind: DecoderKind; detect: (source: ImageBitmapSource) => Promise<{ rawValue: string; format: string }[]> } | null>(
        null,
    );
    const cameraSession = useRef(createCameraSession());
    const [active, setActive] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [kind, setKind] = useState<DecoderKind | null>(null);
    const [manual, setManual] = useState('');
    const [format, setFormat] = useState<WalletFormat | ''>('');

    const halt = useCallback(() => {
        cameraSession.current.close();
        if (loop.current !== null) {
            window.clearInterval(loop.current);
            loop.current = null;
        }
        busy.current = false;
        stopStream(stream.current);
        stream.current = null;
        if (video.current) video.current.srcObject = null;
        setActive(false);
    }, []);

    const acceptHit = useCallback(
        (raw: string, detected: string | null) => {
            const mapped = detectorToWallet(detected);
            if (!mapped) {
                setError(t('wallet.format_unsupported'));
                return;
            }
            const payload = canonicalizePayload(mapped, preserveLeadingZeros(raw));
            if (!payload) {
                setError(t('wallet.code_invalid'));
                return;
            }
            onScan({ payload, format: mapped });
        },
        [onScan, t],
    );

    const tick = useCallback(async () => {
        if (busy.current || !video.current || !decoder.current || video.current.readyState < 2) return;
        busy.current = true;
        try {
            const hits = await decoder.current.detect(video.current);
            const hit = hits[0];
            if (!hit?.rawValue) return;
            const next = acceptDetection(hold.current, hit.rawValue);
            hold.current = next.hold;
            if (!next.accepted) return;
            acceptHit(hit.rawValue, hit.format);
            halt();
        } catch {
            setError(t('wallet.scan_decoder_failed'));
            halt();
        } finally {
            busy.current = false;
        }
    }, [acceptHit, halt, t]);

    const start = useCallback(async () => {
        setError(null);
        if (!window.isSecureContext) {
            setError(t('inventory.scan_insecure'));
            return;
        }
        if (!navigator.mediaDevices?.getUserMedia) {
            setError(t('inventory.scan_unsupported'));
            return;
        }
        halt();
        const token = cameraSession.current.open();
        try {
            decoder.current = await createDecoder(true, [...WALLET_DETECTOR_FORMATS]);
            if (!cameraSession.current.isOpen(token)) return;
            setKind(decoder.current.kind);
        } catch {
            if (cameraSession.current.isOpen(token)) setError(t('wallet.scan_decoder_failed'));
            return;
        }
        try {
            const media = await navigator.mediaDevices.getUserMedia({
                audio: false,
                video: { facingMode: { ideal: 'environment' } },
            });
            if (!cameraSession.current.isOpen(token)) {
                stopStream(media);
                return;
            }
            stream.current = media;
            if (video.current) {
                video.current.srcObject = media;
                await video.current.play();
            }
            setActive(true);
            loop.current = window.setInterval(() => void tick(), 280);
        } catch (err) {
            halt();
            setError(t(cameraErrorKey(err)));
        }
    }, [halt, t, tick]);

    useEffect(() => () => halt(), [halt]);

    const onImage = async (file: File | undefined) => {
        if (!file) return;
        setError(null);
        try {
            const bitmap = await createImageBitmap(file);
            const { hits } = await decodeImageSource(bitmap, [...WALLET_DETECTOR_FORMATS]);
            bitmap.close();
            const hit = hits[0];
            if (!hit?.rawValue) {
                setError(t('wallet.scan_none'));
                return;
            }
            acceptHit(hit.rawValue, hit.format);
        } catch {
            setError(t('wallet.scan_decoder_failed'));
        }
    };

    const onManual = (e: FormEvent) => {
        e.preventDefault();
        if (!isWalletFormat(format)) {
            setError(t('wallet.format_required'));
            return;
        }
        const payload = canonicalizePayload(format, manual);
        if (!payload) {
            setError(t('wallet.code_invalid'));
            return;
        }
        onScan({ payload, format });
    };

    return (
        <div className="flex flex-col gap-3">
            <div className="relative overflow-hidden rounded-2xl border bg-black">
                <video ref={video} className="aspect-video max-h-[42vh] w-full object-cover" muted playsInline />
            </div>
            <div className="flex flex-wrap gap-2">
                {!active ? (
                    <Button type="button" className="min-h-11" onClick={() => void start()}>
                        <Camera className="size-4" /> {t('wallet.scan_camera')}
                    </Button>
                ) : (
                    <Button type="button" variant="outline" className="min-h-11" onClick={halt}>
                        {t('wallet.scan_stop')}
                    </Button>
                )}
                <Button type="button" variant="outline" className="min-h-11" onClick={() => fileInput.current?.click()}>
                    <ImagePlus className="size-4" /> {t('wallet.scan_image')}
                </Button>
                <input ref={fileInput} type="file" accept="image/*" className="hidden" onChange={(e) => void onImage(e.target.files?.[0])} />
            </div>
            {kind ? (
                <p className="text-muted-foreground text-xs">
                    {kind === 'native' ? t('inventory.scan_decoder_native') : t('inventory.scan_decoder_wasm')}
                </p>
            ) : null}
            {error ? <p className="text-destructive text-sm">{error}</p> : null}

            <form onSubmit={onManual} className="flex flex-col gap-2 rounded-xl border p-3">
                <Label htmlFor="wallet-scan-manual">{t('wallet.scan_manual')}</Label>
                <Input id="wallet-scan-manual" value={manual} onChange={(e) => setManual(e.target.value)} autoComplete="off" className="text-base" />
                <p className="text-muted-foreground text-xs">{t('wallet.scan_manual_hint')}</p>
                <div data-scroll-x className="flex gap-2 overflow-x-auto pb-1">
                    {WALLET_FORMATS.map((value) => (
                        <button
                            key={value}
                            type="button"
                            onClick={() => setFormat(value)}
                            className={`min-h-10 shrink-0 rounded-full border px-3 text-sm ${format === value ? 'border-primary bg-accent-strong text-accent-strong-foreground' : 'border-border'}`}
                        >
                            {t(`wallet.format_${value}`)}
                        </button>
                    ))}
                </div>
                <Button type="submit" variant="outline" className="min-h-11">
                    {t('wallet.scan_use')}
                </Button>
            </form>
        </div>
    );
}
