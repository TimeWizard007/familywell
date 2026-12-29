import { Link, usePage } from '@inertiajs/react';
import { Copy, CreditCard, ExternalLink, Wallet, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { createPortal } from 'react-dom';

import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { WalletCode } from '@/components/wallet-code';
import { useT } from '@/lib/i18n';
import { xsrf } from '@/lib/save';
import { previewRemaining, shoppingSessionKey } from '@/lib/wallet-money';

export type WalletTile = {
    id: number;
    name: string;
    kind: string;
    last4: string | null;
    remainingValue: string | null;
    currency: string | null;
    discountPercent: string | null;
    discountAmount: string | null;
    canRedeem: boolean;
    providerHost: string | null;
};

type CheckoutItem = WalletTile & {
    number: string | null;
    codePayload: string | null;
    redemptionCode: string | null;
    barcodeFormat: string | null;
    providerUrl: string | null;
};

const FOCUS_ALL = '__all__';

export function useWalletModuleOn(): boolean {
    const enabled = usePage<{ modules?: { enabled?: string[] } }>().props.modules?.enabled ?? [];
    return enabled.includes('wallet');
}

export function selectedShopName(store: string, fallback?: string | null): string | null {
    // All-shops is not a selected store: keep the regular Wallet subset.
    if (store === FOCUS_ALL) return null;
    if (!store) return fallback || null;
    return store;
}

async function getJson<T>(url: string): Promise<T> {
    const res = await fetch(url, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() },
        credentials: 'same-origin',
    });
    if (!res.ok) throw new Error('wallet');
    return (await res.json()) as T;
}

export function ShoppingWalletBar({
    shopName,
    shopId,
    sessionScope,
    onFinish,
}: {
    shopName: string | null;
    shopId?: number | null;
    sessionScope: string;
    onFinish: () => void;
}) {
    const t = useT();
    const walletOn = useWalletModuleOn();
    const [open, setOpen] = useState(false);
    if (!walletOn) {
        return (
            <div className="mt-3 flex justify-end">
                <Button type="button" variant="secondary" onClick={onFinish}>
                    {t('shopping.finish_shopping')}
                </Button>
            </div>
        );
    }

    return (
        <>
            <div className="mt-3 flex items-center justify-between gap-2">
                <button
                    type="button"
                    onClick={() => setOpen(true)}
                    className="bg-primary-foreground text-primary flex min-h-10 items-center gap-2 rounded-full px-3 text-sm font-medium"
                >
                    <Wallet className="size-4" />
                    {shopName ? t('shopping.wallet_shortcut') : t('shopping.wallet_open')}
                </button>
                <Button type="button" variant="secondary" onClick={onFinish}>
                    {t('shopping.finish_shopping')}
                </Button>
            </div>
            {open &&
                createPortal(
                    <ShoppingWalletSheet
                        shopName={shopName}
                        shopId={shopId ?? null}
                        sessionScope={sessionScope}
                        onClose={() => setOpen(false)}
                    />,
                    document.body,
                )}
        </>
    );
}

function ShoppingWalletSheet({
    shopName,
    shopId,
    onClose,
}: {
    shopName: string | null;
    shopId: number | null;
    sessionScope: string;
    onClose: () => void;
}) {
    const t = useT();
    const [items, setItems] = useState<WalletTile[]>([]);
    const [storeSelected, setStoreSelected] = useState(!!shopName);
    const [error, setError] = useState<string | null>(null);
    const [checkout, setCheckout] = useState<CheckoutItem | null>(null);
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        const params = new URLSearchParams();
        if (shopId) params.set('shop_id', String(shopId));
        else if (shopName) params.set('shop', shopName);
        void getJson<{ items: WalletTile[]; storeSelected: boolean }>(`/m/wallet/shopping/suggestions?${params}`)
            .then((data) => {
                setItems(data.items);
                setStoreSelected(data.storeSelected);
            })
            .catch(() => setError(t('shopping.wallet_load_error')));
    }, [shopId, shopName, t]);

    const openItem = async (id: number) => {
        try {
            const data = await getJson<{ item: CheckoutItem }>(`/m/wallet/shopping/items/${id}`);
            setCheckout(data.item);
            setCopied(false);
        } catch {
            setError(t('shopping.wallet_load_error'));
        }
    };

    const copyValue = checkout?.redemptionCode || checkout?.codePayload || checkout?.number || '';

    return (
        <div className="bg-background text-foreground fixed inset-0 z-[70] flex flex-col">
            <div className="flex items-center justify-between gap-3 border-b px-4 py-3 pt-[calc(0.75rem+env(safe-area-inset-top))]">
                <div className="min-w-0">
                    <h2 className="truncate text-lg font-semibold">{storeSelected ? t('shopping.wallet_for_store') : t('nav.wallet')}</h2>
                    <p className="text-muted-foreground truncate text-sm">
                        {storeSelected ? shopName : t('shopping.wallet_no_store')}
                    </p>
                </div>
                <button type="button" onClick={onClose} aria-label={t('shopping.wallet_back')} className="flex size-10 items-center justify-center rounded-lg">
                    <X className="size-5" />
                </button>
            </div>
            <div className="flex-1 space-y-3 overflow-y-auto px-4 py-4 pb-[calc(1.5rem+env(safe-area-inset-bottom))]">
                {error && <p className="text-destructive text-sm">{error}</p>}
                {checkout ? (
                    <div className="space-y-3">
                        <Button type="button" variant="outline" onClick={() => setCheckout(null)}>
                            {t('shopping.wallet_back')}
                        </Button>
                        <h3 className="text-xl font-semibold">{checkout.name}</h3>
                        {checkout.codePayload ? (
                            <div className="rounded-2xl bg-white p-3 text-black">
                                <WalletCode payload={checkout.codePayload} format={checkout.barcodeFormat} large showValue />
                            </div>
                        ) : (
                            <p className="text-muted-foreground text-sm">{t('wallet.no_code')}</p>
                        )}
                        {copyValue && (
                            <Button
                                type="button"
                                variant="outline"
                                className="w-full"
                                onClick={() => {
                                    void navigator.clipboard?.writeText(copyValue).then(() => setCopied(true));
                                }}
                            >
                                <Copy className="size-4" />
                                {copied ? t('wallet.copied') : t('wallet.copy')}
                            </Button>
                        )}
                        {checkout.providerUrl && (
                            <Button asChild variant="outline" className="w-full">
                                <a href={checkout.providerUrl} rel="noopener noreferrer">
                                    <ExternalLink className="size-4" />
                                    {t('wallet.provider_open')}
                                </a>
                            </Button>
                        )}
                    </div>
                ) : (
                    <>
                        {items.length === 0 && !error && (
                            <p className="text-muted-foreground py-8 text-center text-sm">
                                {storeSelected ? t('shopping.wallet_empty_store') : t('wallet.empty')}
                            </p>
                        )}
                        {items.map((item) => (
                            <button
                                key={item.id}
                                type="button"
                                onClick={() => void openItem(item.id)}
                                className="bg-surface-card flex w-full items-center gap-3 rounded-2xl border p-4 text-left"
                            >
                                <CreditCard className="text-primary size-5 shrink-0" />
                                <div className="min-w-0 flex-1">
                                    <div className="truncate font-medium">{item.name}</div>
                                    <div className="text-muted-foreground truncate text-sm">
                                        {[
                                            item.kind === 'voucher' && item.remainingValue
                                                ? `${item.remainingValue} ${item.currency ?? ''}`.trim()
                                                : null,
                                            item.discountPercent ? `${item.discountPercent}%` : null,
                                            item.discountAmount ? `${item.discountAmount} ${item.currency ?? ''}`.trim() : null,
                                            item.last4 ? `•••• ${item.last4}` : null,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </div>
                                </div>
                            </button>
                        ))}
                        <Button asChild variant="outline" className="w-full">
                            <Link href="/m/wallet">{t('shopping.wallet_open')}</Link>
                        </Button>
                    </>
                )}
            </div>
        </div>
    );
}

export function ShoppingWalletReview({
    shopName,
    shopId,
    sessionScope,
    onSkip,
    onDone,
    onBack,
}: {
    shopName: string;
    shopId?: number | null;
    sessionScope: string;
    onSkip: () => void;
    onDone: () => void;
    onBack: () => void;
}) {
    const t = useT();
    const session = shoppingSessionKey(sessionScope);
    const [items, setItems] = useState<WalletTile[] | null>(null);
    const [selected, setSelected] = useState<Record<number, boolean>>({});
    const [amounts, setAmounts] = useState<Record<number, string>>({});
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        const params = new URLSearchParams({ session });
        if (shopId) params.set('shop_id', String(shopId));
        else params.set('shop', shopName);
        void getJson<{ items: WalletTile[] }>(`/m/wallet/shopping/redeemable?${params}`)
            .then((data) => setItems(data.items))
            .catch(() => setItems([]));
    }, [session, shopId, shopName]);

    useEffect(() => {
        if (items && items.length === 0) onSkip();
    }, [items, onSkip]);

    if (items === null || items.length === 0) {
        return createPortal(
            <div className="bg-background/80 fixed inset-0 z-[70] flex items-center justify-center">
                <p className="text-sm">{t('shopping.wallet_review_title')}</p>
            </div>,
            document.body,
        );
    }

    const chosen = items.filter((item) => selected[item.id]);

    const confirm = async () => {
        if (chosen.length === 0) {
            onDone();
            return;
        }
        setBusy(true);
        setError(null);
        try {
            const res = await fetch('/m/wallet/shopping/redeem', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrf(),
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    session,
                    items: chosen.map((item) => ({
                        id: item.id,
                        amount: item.kind === 'voucher' ? amounts[item.id] ?? '' : null,
                    })),
                }),
            });
            const data = (await res.json()) as { ok?: boolean; errors?: Record<string, string[]> };
            if (!res.ok || data.ok === false) {
                const first = data.errors ? Object.values(data.errors)[0]?.[0] : null;
                setError(first || t('shopping.wallet_redeem_error'));
                setBusy(false);
                return;
            }
            onDone();
        } catch {
            setError(t('shopping.wallet_redeem_error'));
            setBusy(false);
        }
    };

    return createPortal(
        <div className="bg-background text-foreground fixed inset-0 z-[70] flex flex-col">
            <div className="flex items-center justify-between gap-3 border-b px-4 py-3 pt-[calc(0.75rem+env(safe-area-inset-top))]">
                <div className="min-w-0">
                    <h2 className="truncate text-lg font-semibold">{t('shopping.wallet_review_title')}</h2>
                    <p className="text-muted-foreground text-sm">{t('shopping.wallet_review_hint')}</p>
                </div>
                <button type="button" onClick={onBack} aria-label={t('shopping.wallet_review_back')} className="flex size-10 items-center justify-center rounded-lg">
                    <X className="size-5" />
                </button>
            </div>
            <div className="flex-1 space-y-3 overflow-y-auto px-4 py-4">
                {items.map((item) => {
                    const on = !!selected[item.id];
                    const preview = item.kind === 'voucher' ? previewRemaining(item.remainingValue, amounts[item.id] ?? '') : null;
                    return (
                        <div key={item.id} className="rounded-2xl border p-4">
                            <label className="flex items-start gap-3">
                                <Checkbox
                                    checked={on}
                                    onCheckedChange={(checked) => setSelected((cur) => ({ ...cur, [item.id]: checked === true }))}
                                />
                                <div className="min-w-0 flex-1">
                                    <div className="font-medium">{item.name}</div>
                                    {item.kind === 'voucher' && (
                                        <div className="text-muted-foreground text-sm">
                                            {t('wallet.remaining_value')}: {item.remainingValue} {item.currency}
                                        </div>
                                    )}
                                </div>
                            </label>
                            {on && item.kind === 'voucher' && (
                                <div className="mt-3 grid gap-1.5">
                                    <Label htmlFor={`amount-${item.id}`}>{t('wallet.redeem_amount')}</Label>
                                    <Input
                                        id={`amount-${item.id}`}
                                        inputMode="decimal"
                                        value={amounts[item.id] ?? ''}
                                        onChange={(e) => setAmounts((cur) => ({ ...cur, [item.id]: e.target.value }))}
                                    />
                                    {preview && (
                                        <p className="text-muted-foreground text-xs">
                                            {t('shopping.wallet_remaining_preview', { amount: preview, currency: item.currency ?? '' })}
                                        </p>
                                    )}
                                </div>
                            )}
                        </div>
                    );
                })}
                {error && <p className="text-destructive text-sm">{error}</p>}
            </div>
            <div className="flex flex-col gap-2 border-t px-4 py-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))]">
                <Button type="button" disabled={busy} onClick={() => void confirm()}>
                    {t('shopping.wallet_review_confirm')}
                </Button>
                <Button type="button" variant="outline" onClick={onSkip}>
                    {t('shopping.wallet_review_skip')}
                </Button>
            </div>
        </div>,
        document.body,
    );
}

export async function hasRedeemableWallet(shopName: string | null, shopId: number | null, sessionScope: string): Promise<boolean> {
    if (!shopName && !shopId) return false;
    const params = new URLSearchParams({ session: shoppingSessionKey(sessionScope) });
    if (shopId) params.set('shop_id', String(shopId));
    else if (shopName) params.set('shop', shopName);
    try {
        const data = await getJson<{ items: WalletTile[] }>(`/m/wallet/shopping/redeemable?${params}`);
        return data.items.length > 0;
    } catch {
        return false;
    }
}
