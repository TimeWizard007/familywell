import { Head, Link, router, useForm } from '@inertiajs/react';
import { Check, Copy, ExternalLink, Pencil, ScanLine, Star, Trash2, X } from 'lucide-react';
import { FormEventHandler, useRef, useState } from 'react';

import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ResponsiveModal } from '@/components/ui/responsive-modal';
import { WalletCode } from '@/components/wallet-code';
import AppLayout from '@/layouts/app-layout';
import { compressImage, makeThumbnail } from '@/lib/compress-image';
import { dayText, useT } from '@/lib/i18n';
import { walletShownValues } from '@/lib/wallet-code';
import { type BreadcrumbItem } from '@/types';

type Redemption = {
    id: number;
    action: string;
    amount: string | null;
    remainingAfter: string | null;
    note: string | null;
    user: string | null;
    at: string | null;
    corrected: boolean;
    canCorrect: boolean;
};

type Card = {
    id: number;
    name: string;
    type: string;
    kind: string;
    visibility: string;
    color: string;
    last4: string | null;
    favorite: boolean;
    expiresOn: string | null;
    status: string;
    cardholder: string | null;
    owner: string | null;
    number: string | null;
    codePayload: string | null;
    redemptionCode: string | null;
    barcodeFormat: string | null;
    photoFrontUrl: string | null;
    photoBackUrl: string | null;
    notes: string | null;
    providerUrl: string | null;
    providerHost: string | null;
    providerName: string | null;
    shopName: string | null;
    offerType: string | null;
    usage: string | null;
    discountPercent: string | null;
    discountAmount: string | null;
    initialValue: string | null;
    remainingValue: string | null;
    currency: string | null;
    redemptions: Redemption[];
};

function key(): string {
    return typeof crypto !== 'undefined' && crypto.randomUUID ? crypto.randomUUID() : String(Date.now());
}

export default function WalletShow({
    card,
    canManage,
    canRedeem = false,
    status = null,
}: {
    card: Card;
    canManage: boolean;
    canRedeem?: boolean;
    status?: string | null;
}) {
    const t = useT();
    const [confirm, setConfirm] = useState(false);
    const [preview, setPreview] = useState<{ url: string; label: string } | null>(null);
    const frontInput = useRef<HTMLInputElement>(null);
    const backInput = useRef<HTMLInputElement>(null);
    const shown = walletShownValues(card.number, card.codePayload);
    const redeem = useForm({ amount: '', note: '', idempotency_key: key() });
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('nav.wallet'), href: '/m/wallet' },
        { title: card.name, href: `/m/wallet/${card.id}` },
    ];

    const upload = async (side: 'front' | 'back', file: File | undefined) => {
        if (!file) return;
        const photo = await compressImage(file, 1_200_000);
        const thumb = await makeThumbnail(file, 640);
        router.post(
            route('wallet.photo.upload', { card: card.id, side }),
            { photo, photo_thumb: thumb ?? undefined },
            { forceFormData: true, preserveScroll: true },
        );
    };

    const submitRedeem: FormEventHandler = (e) => {
        e.preventDefault();
        redeem.post(route('wallet.redeem', card.id), {
            preserveScroll: true,
            onSuccess: () => redeem.setData({ amount: '', note: '', idempotency_key: key() }),
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={card.name} />
            <div className="mx-auto flex w-full max-w-xl flex-col gap-4 p-4">
                {status && <p className="bg-accent text-accent-foreground rounded-xl px-3 py-2 text-sm">{status}</p>}
                <div className="rounded-2xl border p-4">
                    <div className="flex items-start justify-between gap-3">
                        <div className="min-w-0">
                            <h1 className="font-heading text-primary truncate text-2xl">{card.name}</h1>
                            <p className="text-muted-foreground text-sm">
                                {card.kind === 'card' ? t(`wallet.type_${card.type}`) : t(`wallet.kind_${card.kind}`)}
                            </p>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            onClick={() => router.post(route('wallet.favorite', card.id), {}, { preserveScroll: true })}
                            aria-label={card.favorite ? t('wallet.unfavorite') : t('wallet.favorite')}
                        >
                            <Star className={`size-4 ${card.favorite ? 'fill-current' : ''}`} />
                        </Button>
                    </div>
                    <div className="mt-3 flex flex-wrap gap-2">
                        <Badge variant="outline">{t(`wallet.visibility_${card.visibility}`)}</Badge>
                        {card.status !== 'active' && <Badge variant="outline">{t(`wallet.status_${card.status}`)}</Badge>}
                    </div>
                    {card.kind === 'coupon' && (
                        <p className="mt-3 text-sm">
                            {card.offerType === 'percent' && card.discountPercent
                                ? t('wallet.offer_percent_value', { percent: card.discountPercent.replace(/\.00$/, '') })
                                : card.offerType === 'fixed' && card.discountAmount
                                  ? `${card.discountAmount} ${card.currency ?? ''}`.trim()
                                  : t('wallet.offer_promo')}
                            {card.usage ? ` · ${t(`wallet.usage_${card.usage}`)}` : ''}
                        </p>
                    )}
                    {card.kind === 'voucher' && (
                        <div className="mt-3 text-sm">
                            <p>
                                {t('wallet.remaining_value')}: {card.remainingValue} {card.currency}
                            </p>
                            <p className="text-muted-foreground">
                                {t('wallet.initial_value')}: {card.initialValue} {card.currency}
                            </p>
                            <p className="text-muted-foreground text-xs">{t('wallet.balance_manual')}</p>
                        </div>
                    )}
                    {card.codePayload && (
                        <div className="mt-4">
                            <WalletCode payload={card.codePayload} format={card.barcodeFormat} showValue={false} />
                            {(shown.number || shown.payload) && (
                                <div className="mt-3 grid gap-3">
                                    {shown.number && <ValueRow label={t('wallet.number')} value={shown.number} />}
                                    {shown.payload && <ValueRow label={t('wallet.code')} value={shown.payload} />}
                                </div>
                            )}
                            <Button asChild className="mt-3 w-full">
                                <Link href={route('wallet.present', card.id)}>
                                    <ScanLine className="size-4" />
                                    {t('wallet.present')}
                                </Link>
                            </Button>
                        </div>
                    )}
                    {!card.codePayload && shown.number && (
                        <div className="mt-4">
                            <ValueRow label={t('wallet.number')} value={shown.number} />
                        </div>
                    )}
                    {card.redemptionCode && card.redemptionCode !== card.codePayload && card.redemptionCode !== card.number && (
                        <div className="mt-4">
                            <ValueRow label={t('wallet.redemption_code')} value={card.redemptionCode} />
                        </div>
                    )}
                    {card.providerUrl && (
                        <div className="mt-4">
                            <Button asChild variant={card.codePayload ? 'outline' : 'default'} className="w-full">
                                <a href={card.providerUrl} rel="noopener noreferrer">
                                    <ExternalLink className="size-4" />
                                    {t('wallet.provider_open')}
                                </a>
                            </Button>
                            {card.providerHost && <p className="text-muted-foreground mt-2 text-center text-xs break-all">{card.providerHost}</p>}
                        </div>
                    )}
                    <dl className="mt-4 grid gap-3 text-sm">
                        <div>
                            <dt className="text-muted-foreground">{t('wallet.owner')}</dt>
                            <dd>{card.owner}</dd>
                        </div>
                        {card.kind === 'card' && (
                            <div>
                                <dt className="text-muted-foreground">{t('wallet.cardholder')}</dt>
                                <dd>{card.cardholder || t('wallet.cardholder_none')}</dd>
                            </div>
                        )}
                        {card.providerName && (
                            <div>
                                <dt className="text-muted-foreground">{t('wallet.provider_name')}</dt>
                                <dd>{card.providerName}</dd>
                            </div>
                        )}
                        {card.shopName && (
                            <div>
                                <dt className="text-muted-foreground">{t('wallet.shopping_store')}</dt>
                                <dd>{card.shopName}</dd>
                            </div>
                        )}
                        {card.expiresOn && (
                            <div>
                                <dt className="text-muted-foreground">{t('wallet.expiry')}</dt>
                                <dd>{dayText(card.expiresOn)}</dd>
                            </div>
                        )}
                        {card.notes && (
                            <div>
                                <dt className="text-muted-foreground">{t('wallet.notes')}</dt>
                                <dd className="whitespace-pre-wrap">{card.notes}</dd>
                            </div>
                        )}
                    </dl>
                </div>
                {canRedeem && (
                    <form onSubmit={submitRedeem} className="rounded-2xl border p-4">
                        <h2 className="font-medium">{t('wallet.redeem')}</h2>
                        {card.kind === 'voucher' && (
                            <div className="mt-3 grid gap-1.5">
                                <Label htmlFor="amount">{t('wallet.redeem_amount')}</Label>
                                <Input
                                    id="amount"
                                    inputMode="decimal"
                                    value={redeem.data.amount}
                                    onChange={(e) => redeem.setData('amount', e.target.value)}
                                    className="text-base"
                                />
                                <InputError message={redeem.errors.amount} />
                            </div>
                        )}
                        <InputError message={(redeem.errors as Record<string, string | undefined>).status} />
                        <Button type="submit" className="mt-3 w-full" disabled={redeem.processing}>
                            {t('wallet.redeem')}
                        </Button>
                    </form>
                )}
                {card.redemptions.length > 0 && (
                    <section className="rounded-2xl border p-4">
                        <h2 className="font-medium">{t('wallet.history')}</h2>
                        <ul className="mt-3 grid gap-3">
                            {card.redemptions.map((row) => (
                                <li key={row.id} className="flex items-start justify-between gap-2 text-sm">
                                    <div className="min-w-0">
                                        <p className="font-medium">{t(`wallet.history_${row.action}`)}</p>
                                        <p className="text-muted-foreground truncate">
                                            {[row.user, row.amount ? `${row.amount} ${card.currency ?? ''}`.trim() : null, row.remainingAfter]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </p>
                                        {row.note && <p className="text-muted-foreground">{row.note}</p>}
                                    </div>
                                    {canManage && row.canCorrect && (
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() =>
                                                router.post(
                                                    route('wallet.correct', { card: card.id, redemption: row.id }),
                                                    { idempotency_key: key() },
                                                    { preserveScroll: true },
                                                )
                                            }
                                        >
                                            {t('wallet.correct')}
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
                <div className="grid gap-3 sm:grid-cols-2">
                    <PhotoSlot
                        label={t('wallet.photo_front')}
                        url={card.photoFrontUrl}
                        canManage={canManage}
                        onPick={() => frontInput.current?.click()}
                        onRemove={() => router.delete(route('wallet.photo.delete', { card: card.id, side: 'front' }), { preserveScroll: true })}
                        onPreview={(url) => setPreview({ url, label: t('wallet.photo_front') })}
                    />
                    <PhotoSlot
                        label={t('wallet.photo_back')}
                        url={card.photoBackUrl}
                        canManage={canManage}
                        onPick={() => backInput.current?.click()}
                        onRemove={() => router.delete(route('wallet.photo.delete', { card: card.id, side: 'back' }), { preserveScroll: true })}
                        onPreview={(url) => setPreview({ url, label: t('wallet.photo_back') })}
                    />
                    <input
                        ref={frontInput}
                        type="file"
                        accept="image/*"
                        className="hidden"
                        onChange={(e) => void upload('front', e.target.files?.[0])}
                    />
                    <input
                        ref={backInput}
                        type="file"
                        accept="image/*"
                        className="hidden"
                        onChange={(e) => void upload('back', e.target.files?.[0])}
                    />
                </div>
                {canManage && (
                    <div className="flex flex-wrap gap-2">
                        <Button asChild variant="outline">
                            <Link href={route('wallet.edit', card.id)}>
                                <Pencil className="size-4" />
                                {t('common.edit')}
                            </Link>
                        </Button>
                        <Button type="button" variant="outline" onClick={() => setConfirm(true)}>
                            <Trash2 className="size-4" />
                            {t('common.delete')}
                        </Button>
                    </div>
                )}
            </div>
            <ResponsiveModal open={confirm} onOpenChange={setConfirm} title={t('wallet.delete_title')}>
                <p className="text-muted-foreground text-sm">{t('wallet.delete_confirm')}</p>
                <div className="mt-4 flex justify-end gap-2">
                    <Button type="button" variant="outline" onClick={() => setConfirm(false)}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="button" variant="destructive" onClick={() => router.delete(route('wallet.destroy', card.id))}>
                        {t('common.delete')}
                    </Button>
                </div>
            </ResponsiveModal>
            <Dialog open={preview !== null} onOpenChange={(open) => !open && setPreview(null)}>
                <DialogContent className="flex h-[100dvh] max-h-[100dvh] w-screen max-w-none translate-x-[-50%] translate-y-[-50%] flex-col gap-0 rounded-none border-0 bg-black p-0 text-white sm:rounded-none [&>button]:hidden">
                    <DialogTitle className="sr-only">{preview?.label ?? t('wallet.photo_preview')}</DialogTitle>
                    <div className="flex items-center justify-between px-3 py-2">
                        <p className="truncate text-sm">{preview?.label}</p>
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            className="border-white/30 bg-black text-white"
                            onClick={() => setPreview(null)}
                            aria-label={t('wallet.photo_close')}
                        >
                            <X className="size-4" />
                        </Button>
                    </div>
                    {preview && <img src={preview.url} alt={preview.label} className="min-h-0 flex-1 object-contain" />}
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}

function ValueRow({ label, value }: { label: string; value: string }) {
    const t = useT();
    const [copied, setCopied] = useState(false);
    const copy = async () => {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1600);
        } catch {
            setCopied(false);
        }
    };

    return (
        <div className="flex items-start justify-between gap-2">
            <div className="min-w-0">
                <p className="text-muted-foreground text-sm">{label}</p>
                <p className="font-medium break-all">{value}</p>
            </div>
            <Button type="button" variant="outline" size="icon" className="shrink-0" onClick={() => void copy()} aria-label={copied ? t('wallet.copied') : t('wallet.copy')}>
                {copied ? <Check className="size-4" /> : <Copy className="size-4" />}
            </Button>
        </div>
    );
}

function PhotoSlot({
    label,
    url,
    canManage,
    onPick,
    onRemove,
    onPreview,
}: {
    label: string;
    url: string | null;
    canManage: boolean;
    onPick: () => void;
    onRemove: () => void;
    onPreview: (url: string) => void;
}) {
    const t = useT();
    return (
        <div className="rounded-2xl border p-3">
            <p className="mb-2 text-sm font-medium">{label}</p>
            {url ? (
                <button type="button" className="block w-full" onClick={() => onPreview(url)} aria-label={`${t('wallet.photo_preview')}: ${label}`}>
                    <img src={url} alt="" className="aspect-[16/10] w-full rounded-xl object-cover" />
                </button>
            ) : (
                <p className="text-muted-foreground text-sm">{t('wallet.photo_none')}</p>
            )}
            {canManage && (
                <div className="mt-2 flex flex-wrap gap-2">
                    <Button type="button" variant="outline" size="sm" onClick={onPick}>
                        {url ? t('wallet.photo_replace') : t('wallet.photo_add')}
                    </Button>
                    {url && (
                        <Button type="button" variant="outline" size="sm" onClick={onRemove}>
                            {t('wallet.photo_remove')}
                        </Button>
                    )}
                </div>
            )}
        </div>
    );
}
