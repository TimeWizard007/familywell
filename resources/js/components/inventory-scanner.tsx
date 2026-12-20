import { Camera, Flashlight, Keyboard, ScanLine } from 'lucide-react';
import { FormEvent, useCallback, useEffect, useRef, useState } from 'react';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useT } from '@/lib/i18n';
import { cameraErrorKey, createCameraSession, createDecoder, stopStream, type DecoderKind } from '@/lib/scan-decoder';
import {
    acceptDetection,
    detectorToRetail,
    needsExplicitFormat,
    preserveLeadingZeros,
    scanAgain,
    type RetailFormat,
    type ScanHold,
} from '@/lib/scan-format';

export type ScanHit = { code: string; format: RetailFormat | 'qr' | null };

type Props = {
    paused?: boolean;
    onScan: (hit: ScanHit) => void;
};

export function InventoryScanner({ paused = false, onScan }: Props) {
    const t = useT();
    const video = useRef<HTMLVideoElement>(null);
    const stream = useRef<MediaStream | null>(null);
    const loop = useRef<number | null>(null);
    const busy = useRef(false);
    const hold = useRef<ScanHold>(scanAgain());
    const decoder = useRef<{ kind: DecoderKind; detect: (source: ImageBitmapSource) => Promise<{ rawValue: string; format: string }[]> } | null>(
        null,
    );
    const [active, setActive] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [devices, setDevices] = useState<MediaDeviceInfo[]>([]);
    const [deviceId, setDeviceId] = useState('');
    const [torch, setTorch] = useState(false);
    const [torchAvailable, setTorchAvailable] = useState(false);
    const [kind, setKind] = useState<DecoderKind | null>(null);
    const [manual, setManual] = useState('');
    const [format, setFormat] = useState<RetailFormat | ''>('');
    const [wedge, setWedge] = useState('');
    const wedgeRef = useRef<HTMLInputElement>(null);
    const startedDevice = useRef(deviceId);
    const cameraSession = useRef(createCameraSession());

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
        setTorch(false);
        setTorchAvailable(false);
    }, []);

    const tick = useCallback(async () => {
        if (paused || busy.current || !video.current || !decoder.current || video.current.readyState < 2) return;
        busy.current = true;
        try {
            const hits = await decoder.current.detect(video.current);
            const hit = hits[0];
            if (!hit?.rawValue) return;
            const next = acceptDetection(hold.current, hit.rawValue);
            hold.current = next.hold;
            if (!next.accepted) return;
            const mapped = detectorToRetail(hit.format);
            onScan({
                code: preserveLeadingZeros(hit.rawValue),
                format: mapped === 'qr' ? 'qr' : mapped,
            });
        } catch {
            setError(t('inventory.scan_decoder_failed'));
            halt();
        } finally {
            busy.current = false;
        }
    }, [halt, onScan, paused, t]);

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
            decoder.current = await createDecoder(true);
            if (!cameraSession.current.isOpen(token)) return;
            setKind(decoder.current.kind);
        } catch {
            if (cameraSession.current.isOpen(token)) setError(t('inventory.scan_decoder_failed'));
            return;
        }
        try {
            const media = await navigator.mediaDevices.getUserMedia({
                audio: false,
                video: deviceId ? { deviceId: { exact: deviceId } } : { facingMode: { ideal: 'environment' } },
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
            if (!cameraSession.current.isOpen(token)) {
                stopStream(media);
                stream.current = null;
                if (video.current) video.current.srcObject = null;
                return;
            }
            const track = media.getVideoTracks()[0];
            track?.addEventListener('ended', () => {
                setError(t('inventory.scan_permission_revoked'));
                halt();
            });
            const caps = track?.getCapabilities?.() as MediaTrackCapabilities & { torch?: boolean };
            setTorchAvailable(Boolean(caps?.torch));
            const listed = (await navigator.mediaDevices.enumerateDevices()).filter((d) => d.kind === 'videoinput');
            setDevices(listed);
            startedDevice.current = deviceId;
            setActive(true);
            loop.current = window.setInterval(() => void tick(), 280);
        } catch (err) {
            halt();
            setError(t(cameraErrorKey(err)));
        }
    }, [deviceId, halt, t, tick]);

    useEffect(() => {
        const hide = () => {
            if (document.visibilityState === 'hidden') halt();
        };
        document.addEventListener('visibilitychange', hide);
        window.addEventListener('pagehide', halt);
        window.addEventListener('freeze', halt);
        return () => {
            document.removeEventListener('visibilitychange', hide);
            window.removeEventListener('pagehide', halt);
            window.removeEventListener('freeze', halt);
            halt();
        };
    }, [halt]);

    useEffect(() => {
        if (!active || startedDevice.current === deviceId) return;
        void start();
    }, [active, deviceId, start]);

    const toggleTorch = async () => {
        const track = stream.current?.getVideoTracks()[0];
        if (!track) return;
        try {
            await track.applyConstraints({ advanced: [{ torch: !torch } as MediaTrackConstraintSet] });
            setTorch((v) => !v);
        } catch {
            setTorchAvailable(false);
        }
    };

    const submitManual = (raw: string, chosen: RetailFormat | '' | 'qr') => {
        const code = preserveLeadingZeros(raw);
        if (!code) return;
        if (needsExplicitFormat(code, chosen || null)) {
            setError(t('inventory.barcode_format_required'));
            return;
        }
        hold.current = acceptDetection(scanAgain(), code).hold;
        onScan({ code, format: chosen === 'qr' || chosen === '' ? (code.startsWith('http') || code.startsWith('/') ? 'qr' : null) : chosen });
    };

    const onManual = (e: FormEvent) => {
        e.preventDefault();
        submitManual(manual, format);
    };

    const onWedge = (e: FormEvent) => {
        e.preventDefault();
        submitManual(wedge, format);
        setWedge('');
        wedgeRef.current?.focus();
    };

    return (
        <div className="flex flex-col gap-3">
            <div className="bg-surface-card relative overflow-hidden rounded-2xl border">
                <video ref={video} className="aspect-video max-h-[42vh] w-full bg-black object-cover" muted playsInline />
                <div className="pointer-events-none absolute inset-8 rounded-xl border-2 border-white/80" aria-hidden />
                <p className="sr-only">{t('inventory.scan_target')}</p>
            </div>
            <div className="flex flex-wrap gap-2">
                {!active ? (
                    <Button type="button" className="min-h-11" onClick={() => void start()}>
                        <Camera className="size-4" /> {t('inventory.scan_start_camera')}
                    </Button>
                ) : (
                    <Button type="button" variant="outline" className="min-h-11" onClick={halt}>
                        {t('inventory.scan_stop_camera')}
                    </Button>
                )}
                {devices.length > 1 ? (
                    <select
                        className="border-input bg-background min-h-11 rounded-md border px-2 text-sm"
                        value={deviceId}
                        onChange={(e) => setDeviceId(e.target.value)}
                        aria-label={t('inventory.scan_switch_camera')}
                    >
                        <option value="">{t('inventory.scan_camera')}</option>
                        {devices.map((d) => (
                            <option key={d.deviceId} value={d.deviceId}>
                                {d.label || t('inventory.scan_camera')}
                            </option>
                        ))}
                    </select>
                ) : null}
                {torchAvailable ? (
                    <Button type="button" variant="outline" className="min-h-11" onClick={() => void toggleTorch()}>
                        <Flashlight className="size-4" /> {t('inventory.scan_torch')}
                    </Button>
                ) : null}
            </div>
            {kind ? (
                <p className="text-muted-foreground text-xs">
                    {kind === 'native' ? t('inventory.scan_decoder_native') : t('inventory.scan_decoder_wasm')}
                </p>
            ) : null}
            {error ? <p className="text-destructive text-sm">{error}</p> : null}

            <form onSubmit={onManual} className="bg-surface-card flex flex-col gap-2 rounded-xl border p-3">
                <Label htmlFor="scan-manual">{t('inventory.scan_manual')}</Label>
                <Input
                    id="scan-manual"
                    value={manual}
                    onChange={(e) => setManual(e.target.value)}
                    autoComplete="off"
                    className="text-base md:text-sm"
                />
                <p className="text-muted-foreground text-xs">{t('inventory.scan_manual_hint')}</p>
                <div className="flex flex-wrap gap-2">
                    {(['', 'ean8', 'upce', 'ean13', 'upca'] as const).map((value) => (
                        <button
                            key={value || 'auto'}
                            type="button"
                            onClick={() => setFormat(value)}
                            className={`min-h-10 rounded-full border px-3 text-sm ${format === value ? 'border-primary bg-accent-strong text-accent-strong-foreground' : 'border-border'}`}
                        >
                            {value === '' ? t('inventory.barcode_format_auto') : t(`inventory.scan_format_${value}`)}
                        </button>
                    ))}
                </div>
                <Button type="submit" variant="outline" className="min-h-11">
                    {t('inventory.scan_lookup')}
                </Button>
            </form>

            <form onSubmit={onWedge} className="bg-surface-card flex flex-col gap-2 rounded-xl border p-3">
                <Label htmlFor="scan-wedge">{t('inventory.scan_wedge')}</Label>
                <Input
                    id="scan-wedge"
                    ref={wedgeRef}
                    value={wedge}
                    onChange={(e) => setWedge(e.target.value)}
                    autoComplete="off"
                    className="text-base md:text-sm"
                />
                <p className="text-muted-foreground text-xs">{t('inventory.scan_wedge_hint')}</p>
                <Button type="submit" variant="outline" className="min-h-11">
                    <Keyboard className="size-4" /> {t('inventory.scan_lookup')}
                </Button>
            </form>
            <p className="text-muted-foreground flex items-center gap-1 text-xs">
                <ScanLine className="size-3.5" /> {t('inventory.scan_no_stock')}
            </p>
        </div>
    );
}

export function releaseScannerHold(hold: { current: ScanHold }): void {
    hold.current = scanAgain();
}
