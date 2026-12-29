import { useEffect, useRef, useState } from 'react';

import { useT } from '@/lib/i18n';
import { renderWalletCode } from '@/lib/wallet-render';

export function WalletCode({
    payload,
    format,
    large = false,
    showValue = true,
}: {
    payload: string | null;
    format: string | null;
    large?: boolean;
    showValue?: boolean;
}) {
    const t = useT();
    const tRef = useRef(t);
    tRef.current = t;
    const [src, setSrc] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        let live = true;
        setSrc(null);
        setError(null);
        if (!payload) return;
        if (!format) {
            setError(tRef.current('wallet.format_needed'));
            return;
        }
        void renderWalletCode(payload, format)
            .then((next) => {
                if (live) setSrc(next);
            })
            .catch(() => {
                if (live) setError(tRef.current('wallet.code_unreadable'));
            });
        return () => {
            live = false;
        };
    }, [format, payload]);

    if (!payload) return null;

    return (
        <div
            data-wallet-code={src ? 'ready' : error ? 'error' : 'drawing'}
            className={`bg-white text-black ${large ? 'flex min-h-0 flex-1 flex-col justify-center p-2' : 'rounded-2xl p-4'}`}
        >
            {src ? (
                <img
                    src={src}
                    alt=""
                    className={`mx-auto h-auto w-full bg-white object-contain ${large ? 'max-h-[78vh]' : 'max-h-56'}`}
                />
            ) : (
                <p className="text-center text-sm text-neutral-600">{error ?? t('wallet.code_drawing')}</p>
            )}
            {showValue && <p className="mt-3 text-center font-mono text-sm break-all">{payload}</p>}
        </div>
    );
}
