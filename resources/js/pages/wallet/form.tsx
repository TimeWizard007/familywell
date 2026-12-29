import { Head, useForm } from '@inertiajs/react';
import { Barcode, Check, ChevronDown, Grid3x3, QrCode, ScanLine } from 'lucide-react';
import { FormEventHandler, useEffect, useState } from 'react';

import { FormActions } from '@/components/form-actions';
import InputError from '@/components/input-error';
import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ResponsiveModal } from '@/components/ui/responsive-modal';
import { Textarea } from '@/components/ui/textarea';
import { WalletScanner } from '@/components/wallet-scanner';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { isWalletMoreFormat, WALLET_MORE_FORMATS, WALLET_PRIMARY_FORMATS } from '@/lib/wallet-code';
import { type BreadcrumbItem } from '@/types';

type Member = { id: number; name: string; role: string };
type Card = {
    id: number;
    name: string;
    type: string;
    kind: string;
    visibility: string;
    color: string;
    number: string | null;
    codePayload: string | null;
    redemptionCode: string | null;
    barcodeFormat: string | null;
    notes: string | null;
    providerUrl: string | null;
    providerName: string | null;
    shopId: number | null;
    shopName: string | null;
    expiresOn: string | null;
    remindExpiry: boolean;
    cardholderUserId: number | null;
    cardholderName: string | null;
    memberIds: number[];
    offerType: string | null;
    usage: string | null;
    discountPercent: string | null;
    discountAmount: string | null;
    initialValue: string | null;
    remainingValue: string | null;
    currency: string | null;
};

const TYPES = ['loyalty', 'membership', 'named', 'family', 'custom'];
const KINDS = ['card', 'coupon', 'voucher'];
const OFFERS = ['percent', 'fixed', 'promo'];
const USAGES = ['single', 'reusable'];
const VISIBILITIES = ['private', 'family', 'adults', 'members'];
const COLORS = ['slate', 'green', 'blue', 'amber', 'rose', 'violet'];
const TWO_D_FORMATS = new Set(['datamatrix', 'aztec', 'pdf417']);

function walletFormatIcon(format: string) {
    if (!format) return ScanLine;
    if (format === 'qr') return QrCode;
    if (TWO_D_FORMATS.has(format)) return Grid3x3;
    return Barcode;
}

export default function WalletForm({
    card,
    members,
    shops = [],
    currentUserId,
    canChangeVisibility,
}: {
    card: Card | null;
    members: Member[];
    shops?: { id: number; name: string }[];
    currentUserId: number;
    canChangeVisibility: boolean;
}) {
    const t = useT();
    const editing = card !== null;
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('nav.wallet'), href: '/m/wallet' },
        { title: editing ? t('wallet.edit') : t('wallet.add'), href: editing ? `/m/wallet/${card.id}/edit` : '/m/wallet/new' },
    ];
    const [detailsOpen, setDetailsOpen] = useState(editing);
    const [moreFormatsOpen, setMoreFormatsOpen] = useState(isWalletMoreFormat(card?.barcodeFormat));
    const [scanOpen, setScanOpen] = useState(false);
    const form = useForm({
        name: card?.name ?? '',
        kind: card?.kind ?? 'card',
        type: card?.type ?? 'loyalty',
        offer_type: card?.offerType ?? 'promo',
        usage: card?.usage ?? 'single',
        card_number: card?.number ?? '',
        code_payload: card?.codePayload ?? '',
        redemption_code: card?.redemptionCode ?? '',
        barcode_format: card?.barcodeFormat ?? '',
        visibility: card?.visibility ?? 'private',
        member_ids: card?.memberIds ?? [],
        cardholder_user_id: card?.cardholderUserId ? String(card.cardholderUserId) : '',
        cardholder_name: card?.cardholderName ?? '',
        expires_on: card?.expiresOn ?? '',
        remind_expiry: card?.remindExpiry ?? true,
        notes: card?.notes ?? '',
        provider_url: card?.providerUrl ?? '',
        provider_name: card?.providerName ?? '',
        shopping_shop_id: card?.shopId ? String(card.shopId) : '',
        discount_percent: card?.discountPercent ?? '',
        discount_amount: card?.discountAmount ?? '',
        initial_value: card?.initialValue ?? '',
        remaining_value: card?.remainingValue ?? '',
        currency: card?.currency ?? 'PLN',
        color: card?.color ?? 'slate',
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        const payload = {
            ...form.data,
            type: form.data.kind === 'card' ? form.data.type : 'custom',
            cardholder_user_id: form.data.cardholder_user_id ? Number(form.data.cardholder_user_id) : null,
            member_ids: form.data.visibility === 'members' ? form.data.member_ids : [],
            barcode_format: form.data.code_payload.trim() ? form.data.barcode_format || null : null,
            remaining_value: form.data.remaining_value || form.data.initial_value,
            shopping_shop_id: form.data.shopping_shop_id ? Number(form.data.shopping_shop_id) : null,
        };
        if (payload.code_payload.trim() && !payload.barcode_format) {
            form.setError('barcode_format', t('wallet.format_required'));
            return;
        }
        form.transform(() => payload);
        if (editing) form.patch(route('wallet.update', card.id));
        else form.post(route('wallet.store'));
    };

    useEffect(() => {
        if (isWalletMoreFormat(form.data.barcode_format)) setMoreFormatsOpen(true);
    }, [form.data.barcode_format]);

    const formatOption = (value: string) => ({
        value,
        label: value ? t(`wallet.format_${value}`) : t('wallet.format_none'),
        icon: walletFormatIcon(value),
    });
    const primaryFormatOptions = [
        formatOption(''),
        ...WALLET_PRIMARY_FORMATS.map((value) => formatOption(value)),
        ...(isWalletMoreFormat(form.data.barcode_format) ? [formatOption(form.data.barcode_format)] : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={editing ? t('wallet.edit') : t('wallet.add')} />
            <form onSubmit={submit} className="mx-auto flex w-full max-w-xl flex-col gap-3 p-4">
                <div>
                    <h1 className="font-heading text-primary text-2xl">{editing ? t('wallet.edit') : t('wallet.add')}</h1>
                    <p className="text-muted-foreground text-sm">{t('wallet.create_hint')}</p>
                </div>

                <div className="grid gap-1.5">
                    <Label htmlFor="name">{t('wallet.name')}</Label>
                    <Input
                        id="name"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        className="text-base"
                        maxLength={80}
                    />
                    <InputError message={form.errors.name} />
                </div>
                <div className="grid gap-1.5">
                    <Label>{t('wallet.kind')}</Label>
                    <Picker
                        searchable={false}
                        options={KINDS.map((value) => ({ value, label: t(`wallet.kind_${value}`) }))}
                        selected={[form.data.kind]}
                        onChange={(v) => form.setData('kind', v[0] ?? 'card')}
                    />
                    <InputError message={form.errors.kind} />
                </div>
                {form.data.kind === 'card' && (
                    <div className="grid gap-1.5">
                        <Label>{t('wallet.type')}</Label>
                        <Picker
                            searchable={false}
                            options={TYPES.map((value) => ({ value, label: t(`wallet.type_${value}`) }))}
                            selected={[form.data.type]}
                            onChange={(v) => form.setData('type', v[0] ?? 'loyalty')}
                        />
                        <InputError message={form.errors.type} />
                    </div>
                )}
                {form.data.kind === 'coupon' && (
                    <>
                        <div className="grid gap-1.5">
                            <Label>{t('wallet.offer_type')}</Label>
                            <Picker
                                searchable={false}
                                options={OFFERS.map((value) => ({ value, label: t(`wallet.offer_${value}`) }))}
                                selected={[form.data.offer_type]}
                                onChange={(v) => form.setData('offer_type', v[0] ?? 'promo')}
                            />
                        </div>
                        {form.data.offer_type === 'percent' && (
                            <div className="grid gap-1.5">
                                <Label htmlFor="discount_percent">{t('wallet.discount_percent')}</Label>
                                <Input
                                    id="discount_percent"
                                    inputMode="decimal"
                                    value={form.data.discount_percent}
                                    onChange={(e) => form.setData('discount_percent', e.target.value)}
                                    className="text-base"
                                />
                                <InputError message={form.errors.discount_percent} />
                            </div>
                        )}
                        {form.data.offer_type === 'fixed' && (
                            <div className="grid grid-cols-2 gap-2">
                                <div className="grid gap-1.5">
                                    <Label htmlFor="discount_amount">{t('wallet.discount_amount')}</Label>
                                    <Input
                                        id="discount_amount"
                                        inputMode="decimal"
                                        value={form.data.discount_amount}
                                        onChange={(e) => form.setData('discount_amount', e.target.value)}
                                        className="text-base"
                                    />
                                    <InputError message={form.errors.discount_amount} />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="currency">{t('wallet.currency')}</Label>
                                    <Input
                                        id="currency"
                                        value={form.data.currency}
                                        onChange={(e) => form.setData('currency', e.target.value.toUpperCase())}
                                        className="text-base"
                                        maxLength={3}
                                    />
                                    <InputError message={form.errors.currency} />
                                </div>
                            </div>
                        )}
                        <div className="grid gap-1.5">
                            <Label>{t('wallet.usage')}</Label>
                            <Picker
                                searchable={false}
                                options={USAGES.map((value) => ({ value, label: t(`wallet.usage_${value}`) }))}
                                selected={[form.data.usage]}
                                onChange={(v) => form.setData('usage', v[0] ?? 'single')}
                            />
                        </div>
                    </>
                )}
                {form.data.kind === 'voucher' && (
                    <>
                        <div className="grid grid-cols-2 gap-2">
                            <div className="grid gap-1.5">
                                <Label htmlFor="initial_value">{t('wallet.initial_value')}</Label>
                                <Input
                                    id="initial_value"
                                    inputMode="decimal"
                                    value={form.data.initial_value}
                                    onChange={(e) => form.setData('initial_value', e.target.value)}
                                    className="text-base"
                                />
                                <InputError message={form.errors.initial_value} />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="currency">{t('wallet.currency')}</Label>
                                <Input
                                    id="currency"
                                    value={form.data.currency}
                                    onChange={(e) => form.setData('currency', e.target.value.toUpperCase())}
                                    className="text-base"
                                    maxLength={3}
                                />
                                <InputError message={form.errors.currency} />
                            </div>
                        </div>
                        {editing && (
                            <div className="grid gap-1.5">
                                <Label htmlFor="remaining_value">{t('wallet.remaining_value')}</Label>
                                <Input
                                    id="remaining_value"
                                    inputMode="decimal"
                                    value={form.data.remaining_value}
                                    onChange={(e) => form.setData('remaining_value', e.target.value)}
                                    className="text-base"
                                />
                                <p className="text-muted-foreground text-xs">{t('wallet.balance_manual')}</p>
                                <InputError message={form.errors.remaining_value} />
                            </div>
                        )}
                    </>
                )}
                {form.data.kind === 'card' && (
                    <div className="grid gap-1.5">
                        <Label htmlFor="card_number">{t('wallet.number')}</Label>
                        <Input
                            id="card_number"
                            value={form.data.card_number}
                            onChange={(e) => form.setData('card_number', e.target.value)}
                            className="text-base"
                            autoComplete="off"
                        />
                        <InputError message={form.errors.card_number} />
                    </div>
                )}
                {form.data.kind !== 'card' && (
                    <div className="grid gap-1.5">
                        <Label htmlFor="redemption_code">{t('wallet.redemption_code')}</Label>
                        <Input
                            id="redemption_code"
                            value={form.data.redemption_code}
                            onChange={(e) => form.setData('redemption_code', e.target.value)}
                            className="text-base"
                            autoComplete="off"
                        />
                        <InputError message={form.errors.redemption_code} />
                    </div>
                )}
                <div className="grid gap-1.5">
                    <div className="flex items-center justify-between gap-2">
                        <Label htmlFor="code_payload">{t('wallet.code')}</Label>
                        <Button type="button" variant="outline" size="sm" onClick={() => setScanOpen(true)}>
                            <ScanLine className="size-4" />
                            {t('wallet.scan')}
                        </Button>
                    </div>
                    <Input
                        id="code_payload"
                        value={form.data.code_payload}
                        onChange={(e) => form.setData('code_payload', e.target.value)}
                        className="text-base"
                        autoComplete="off"
                    />
                    <p className="text-muted-foreground text-xs">{t('wallet.code_hint')}</p>
                    <InputError message={form.errors.code_payload} />
                </div>
                <div className="grid gap-1.5">
                    <Label>{t('wallet.format')}</Label>
                    <Picker
                        searchable={false}
                        fallbackIcon={ScanLine}
                        options={primaryFormatOptions}
                        selected={[form.data.barcode_format]}
                        onChange={(v) => form.setData('barcode_format', v[0] ?? '')}
                    />
                    <Collapsible open={moreFormatsOpen} onOpenChange={setMoreFormatsOpen}>
                        <CollapsibleTrigger asChild>
                            <Button type="button" variant="outline" className="w-full justify-between">
                                {t('wallet.format_more')}
                                <ChevronDown className={`size-4 transition-transform ${moreFormatsOpen ? 'rotate-180' : ''}`} />
                            </Button>
                        </CollapsibleTrigger>
                        <CollapsibleContent className="mt-2 flex flex-col gap-1.5">
                            {WALLET_MORE_FORMATS.map((value) => {
                                const Icon = walletFormatIcon(value);
                                const on = form.data.barcode_format === value;
                                return (
                                    <Button
                                        key={value}
                                        type="button"
                                        variant={on ? 'default' : 'outline'}
                                        className="w-full justify-start"
                                        onClick={() => form.setData('barcode_format', value)}
                                    >
                                        <Icon className="size-4" />
                                        {t(`wallet.format_${value}`)}
                                        {on && <Check className="ml-auto size-4" />}
                                    </Button>
                                );
                            })}
                        </CollapsibleContent>
                    </Collapsible>
                    <p className="text-muted-foreground text-xs">{t('wallet.format_hint')}</p>
                    <InputError message={form.errors.barcode_format} />
                </div>
                <div className="grid gap-1.5">
                    <Label>{t('wallet.visibility')}</Label>
                    <Picker
                        searchable={false}
                        disabled={!canChangeVisibility}
                        options={VISIBILITIES.map((value) => ({ value, label: t(`wallet.visibility_${value}`) }))}
                        selected={[form.data.visibility]}
                        onChange={(v) => canChangeVisibility && form.setData('visibility', v[0] ?? 'private')}
                    />
                    <p className="text-muted-foreground text-xs">{t(`wallet.visibility_${form.data.visibility}_hint`)}</p>
                    <InputError message={form.errors.visibility} />
                </div>
                {form.data.visibility === 'members' && (
                    <div className="grid gap-2">
                        <Label>{t('wallet.selected_members')}</Label>
                        {members
                            .filter((member) => member.id !== currentUserId)
                            .map((member) => (
                                <label key={member.id} className="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        checked={form.data.member_ids.includes(member.id)}
                                        disabled={!canChangeVisibility}
                                        onCheckedChange={(checked) => {
                                            const next = checked
                                                ? [...form.data.member_ids, member.id]
                                                : form.data.member_ids.filter((id) => id !== member.id);
                                            form.setData('member_ids', next);
                                        }}
                                    />
                                    {member.name}
                                </label>
                            ))}
                        <InputError message={form.errors.member_ids} />
                    </div>
                )}

                <Collapsible open={detailsOpen} onOpenChange={setDetailsOpen}>
                    <CollapsibleTrigger asChild>
                        <Button type="button" variant="outline" className="w-full justify-between">
                            {t('wallet.optional_details')}
                            <ChevronDown className={`size-4 transition-transform ${detailsOpen ? 'rotate-180' : ''}`} />
                        </Button>
                    </CollapsibleTrigger>
                    <CollapsibleContent className="mt-3 flex flex-col gap-4">
                        {form.data.kind !== 'card' && (
                            <div className="grid gap-1.5">
                                <Label htmlFor="provider_name">{t('wallet.provider_name')}</Label>
                                <Input
                                    id="provider_name"
                                    value={form.data.provider_name}
                                    onChange={(e) => form.setData('provider_name', e.target.value)}
                                    className="text-base"
                                />
                            </div>
                        )}
                        {(shops.length > 0 || card?.shopName) && (
                            <div className="grid gap-1.5">
                                <Label>{t('wallet.shopping_store')}</Label>
                                <Picker
                                    searchable
                                    options={[
                                        { value: '', label: t('wallet.shopping_store_none') },
                                        ...shops.map((shop) => ({ value: String(shop.id), label: shop.name })),
                                        ...(card?.shopId && card.shopName && !shops.some((shop) => shop.id === card.shopId)
                                            ? [{ value: String(card.shopId), label: card.shopName }]
                                            : []),
                                    ]}
                                    selected={[form.data.shopping_shop_id]}
                                    onChange={(v) => form.setData('shopping_shop_id', v[0] ?? '')}
                                />
                                <p className="text-muted-foreground text-xs">{t('wallet.shopping_store_hint')}</p>
                                <InputError message={form.errors.shopping_shop_id} />
                            </div>
                        )}
                        {form.data.kind === 'card' && (
                            <div className="grid gap-1.5">
                                <Label>{t('wallet.cardholder')}</Label>
                                <Picker
                                    options={[
                                        { value: '', label: t('wallet.cardholder_none') },
                                        ...members.map((member) => ({ value: String(member.id), label: member.name })),
                                    ]}
                                    selected={[form.data.cardholder_user_id]}
                                    onChange={(v) => form.setData('cardholder_user_id', v[0] ?? '')}
                                />
                                <Input
                                    value={form.data.cardholder_name}
                                    onChange={(e) => form.setData('cardholder_name', e.target.value)}
                                    placeholder={t('wallet.cardholder_name')}
                                    className="text-base"
                                />
                                <p className="text-muted-foreground text-xs">{t('wallet.cardholder_hint')}</p>
                            </div>
                        )}
                        <div className="grid gap-1.5">
                            <Label htmlFor="expires_on">{t('wallet.expiry')}</Label>
                            <Input
                                id="expires_on"
                                type="date"
                                value={form.data.expires_on}
                                onChange={(e) => form.setData('expires_on', e.target.value)}
                            />
                        </div>
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox
                                checked={form.data.remind_expiry}
                                onCheckedChange={(checked) => form.setData('remind_expiry', checked === true)}
                            />
                            {t('wallet.remind_expiry')}
                        </label>
                        <div className="grid gap-1.5">
                            <Label htmlFor="notes">{t('wallet.notes')}</Label>
                            <Textarea id="notes" value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="provider_url">{t('wallet.provider_url')}</Label>
                            <Input
                                id="provider_url"
                                type="url"
                                inputMode="url"
                                autoComplete="off"
                                placeholder="https://"
                                value={form.data.provider_url}
                                onChange={(e) => form.setData('provider_url', e.target.value)}
                                className="text-base"
                            />
                            <p className="text-muted-foreground text-xs">{t('wallet.provider_url_hint')}</p>
                            <InputError message={form.errors.provider_url} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label>{t('wallet.color')}</Label>
                            <div data-scroll-x className="flex gap-2 overflow-x-auto pb-1">
                                {COLORS.map((color) => (
                                    <button
                                        key={color}
                                        type="button"
                                        onClick={() => form.setData('color', color)}
                                        className={`size-9 rounded-full border ${form.data.color === color ? 'ring-primary ring-2' : ''} ${
                                            {
                                                slate: 'bg-slate-300',
                                                green: 'bg-emerald-400',
                                                blue: 'bg-sky-400',
                                                amber: 'bg-amber-400',
                                                rose: 'bg-rose-400',
                                                violet: 'bg-violet-400',
                                            }[color]
                                        }`}
                                        aria-label={t(`wallet.color_${color}`)}
                                    />
                                ))}
                            </div>
                        </div>
                    </CollapsibleContent>
                </Collapsible>

                <FormActions sticky={false}>
                    <Button type="submit" disabled={form.processing}>
                        {t('common.save')}
                    </Button>
                </FormActions>
            </form>
            <ResponsiveModal open={scanOpen} onOpenChange={setScanOpen} title={t('wallet.scan')}>
                <WalletScanner
                    onScan={(hit) => {
                        form.setData('code_payload', hit.payload);
                        form.setData('barcode_format', hit.format);
                        setScanOpen(false);
                    }}
                />
            </ResponsiveModal>
        </AppLayout>
    );
}
