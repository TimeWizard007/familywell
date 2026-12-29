import { Head, Link } from '@inertiajs/react';
import { X } from 'lucide-react';
import { useEffect } from 'react';

import { Button } from '@/components/ui/button';
import { WalletCode } from '@/components/wallet-code';
import { useT } from '@/lib/i18n';

export default function WalletPresent({ card }: { card: { id: number; name: string; codePayload: string | null; barcodeFormat: string | null } }) {
    const t = useT();

    useEffect(() => {
        let lock: { release: () => Promise<void> } | null = null;
        let gone = false;
        const request = async () => {
            if (gone || !('wakeLock' in navigator) || document.visibilityState !== 'visible') return;
            try {
                lock = await navigator.wakeLock.request('screen');
            } catch {
                lock = null;
            }
        };
        const onVisible = () => {
            if (document.visibilityState === 'visible') void request();
        };
        void request();
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            gone = true;
            document.removeEventListener('visibilitychange', onVisible);
            void lock?.release();
        };
    }, []);

    return (
        <div className="flex min-h-svh flex-col bg-white text-black">
            <Head title={card.name} />
            <div className="flex items-center justify-between gap-3 px-3 py-2">
                <h1 className="min-w-0 truncate text-lg font-medium">{card.name}</h1>
                <Button asChild variant="outline" size="icon" className="border-neutral-300 bg-white text-black">
                    <Link href={route('wallet.show', card.id)} aria-label={t('wallet.present_close')}>
                        <X className="size-4" />
                    </Link>
                </Button>
            </div>
            <div className="flex min-h-0 flex-1 flex-col justify-center px-2 pb-3">
                {card.codePayload ? (
                    <WalletCode payload={card.codePayload} format={card.barcodeFormat} large showValue />
                ) : (
                    <p className="text-center text-sm text-neutral-600">{t('wallet.no_code')}</p>
                )}
                <p className="mt-2 text-center text-xs text-neutral-500">{t('wallet.present_hint')}</p>
            </div>
        </div>
    );
}
