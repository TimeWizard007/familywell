import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, MapPin, Package, Warehouse } from 'lucide-react';
import { FormEventHandler, useMemo, useState } from 'react';

import { ConfirmDialog } from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import { RequiredMark } from '@/components/required-mark';
import { InventoryLoadMore, type InventoryPageMeta } from '@/components/inventory-load-more';
import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { assetStatusLabel, invDate, locLabel, warehouseLabel } from '@/lib/inventory';
import { useInventoryRealtime } from '@/lib/inventory-realtime';
import { currencyOptions, money } from '@/lib/money';
import type { BreadcrumbItem } from '@/types';

type Doc = { id: string; category: string; title: string; originalName: string | null; documentOn: string | null; url: string };
type Photo = { id: string; title: string | null; url: string };
type Maint = {
    id: string;
    servicedOn: string | null;
    type: string;
    title: string;
    provider: string | null;
    costAmount: number | null;
    costCurrency: string | null;
    nextServiceOn: string | null;
};
type Plan = { id: string; dueOn: string | null; type: string; title: string; completed: boolean };
type SpendLink = {
    linked: boolean;
    visible: boolean;
    missing?: boolean;
    id?: number;
    amount?: number;
    currency?: string;
    note?: string | null;
    store?: string | null;
    spentAt?: string | null;
    listName?: string | null;
    shared?: boolean;
};
type Asset = {
    id: string;
    internalId: number;
    name: string | null;
    product: string | null;
    productId: string | null;
    brand: string | null;
    model: string | null;
    serialNumber: string | null;
    assetTag: string | null;
    condition: string | null;
    status: string;
    presentationStatus?: string | null;
    possessed: boolean;
    notes: string | null;
    location: string | null;
    warehouse: string | null;
    warehouseKey?: string | null;
    locationKey?: string | null;
    locationIsDefault?: boolean;
    locationId: number | null;
    purchasedOn?: string | null;
    purchaseAmount?: number | null;
    purchaseAmountMajor?: string | null;
    purchaseCurrency?: string | null;
    seller?: string | null;
    invoiceNumber?: string | null;
    purchaseNotes?: string | null;
    purchaseReference?: string | null;
    warrantyProvider?: string | null;
    warrantyStartsOn?: string | null;
    warrantyExpiresOn?: string | null;
    warrantyReference?: string | null;
    warrantyNotes?: string | null;
    warrantyStatus?: string;
    warrantyProgress?: number | null;
    closedOn?: string | null;
    closeReason?: string | null;
    saleAmount?: number | null;
    saleAmountMajor?: string | null;
    saleCurrency?: string | null;
    saleRecipient?: string | null;
    documents?: Doc[];
    photos?: Photo[];
    maintenance?: Maint[];
    plans?: Plan[];
    spends?: SpendLink[];
    conversion?: { converted: boolean; spendId?: number | null; visible?: boolean } | null;
    currencies?: string[];
    defaultCurrency?: string;
    timeline?: { kind: string; action: string; eventOn: string | null; recordedAt: string | null; title?: string; toStatus?: string | null }[];
};
type History = { id: number; action: string; type: string | null; at: string | null; fromStatus: string | null; toStatus: string | null };
type Loc = { id: number; name: string; key?: string; isDefault?: boolean; warehouseId?: number | null };
type Section = 'overview' | 'purchase' | 'warranty' | 'files' | 'service' | 'spends' | 'lifecycle' | 'history';

const TYPES = ['inspection', 'preventive', 'repair', 'replacement', 'cleaning', 'upgrade', 'other'];
const DOCS = ['invoice', 'receipt', 'warranty', 'manual', 'service_report', 'purchase_agreement', 'insurance', 'other'];
const SECTIONS: Section[] = ['overview', 'purchase', 'warranty', 'files', 'service', 'spends', 'lifecycle', 'history'];

function addMonthsNoOverflow(iso: string, months: number): string {
    const [year, month, day] = iso.split('-').map(Number);
    const target = new Date(Date.UTC(year, month - 1 + months, 1));
    const last = new Date(Date.UTC(target.getUTCFullYear(), target.getUTCMonth() + 1, 0)).getUTCDate();
    const clamped = Math.min(day, last);
    return `${target.getUTCFullYear()}-${String(target.getUTCMonth() + 1).padStart(2, '0')}-${String(clamped).padStart(2, '0')}`;
}

export default function InventoryAssetPage({
    asset,
    history,
    historyPage,
    maintenancePage,
    documentPage,
    photoPage,
    locations,
    warehouses = [],
    familyId,
    spendPicker = [],
    spendLists = [],
    spendingAvailable = false,
    registrationCorrection = { eligible: false, reason: null, movementId: null },
    status: flashStatus = null,
}: {
    asset: Asset;
    history: History[];
    historyPage?: InventoryPageMeta;
    maintenancePage?: InventoryPageMeta;
    documentPage?: InventoryPageMeta;
    photoPage?: InventoryPageMeta;
    locations: Loc[];
    warehouses: { id: number; name: string; key?: string | null }[];
    familyId?: number;
    canManage?: boolean;
    registrationCorrection?: { eligible: boolean; reason: string | null; movementId: number | null };
    status?: string | null;
    spendPicker?: {
        id: number;
        amount: number;
        currency: string;
        note: string | null;
        store: string | null;
        spentAt: string | null;
        listName: string | null;
    }[];
    spendLists?: { id: number; name: string; currency: string; categories: string[] }[];
    spendingAvailable?: boolean;
}) {
    const t = useT();
    const pageErrors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const [ask, setAsk] = useState<{ title: string; description: string; confirmLabel: string; run: () => void } | null>(null);
    const [asking, setAsking] = useState(false);
    const [correctionError, setCorrectionError] = useState<string | null>(null);
    useInventoryRealtime(familyId);
    const meta = useForm({ name: asset.name ?? '', notes: asset.notes ?? '', condition: asset.condition ?? '' });
    const purchase = useForm({
        purchased_on: asset.purchasedOn ?? '',
        purchase_amount: asset.purchaseAmountMajor ?? '',
        purchase_currency: asset.purchaseCurrency ?? asset.defaultCurrency ?? 'EUR',
        seller: asset.seller ?? '',
        invoice_number: asset.invoiceNumber ?? '',
        purchase_notes: asset.purchaseNotes ?? '',
        purchase_reference: asset.purchaseReference ?? '',
    });
    const warranty = useForm({
        warranty_provider: asset.warrantyProvider ?? '',
        warranty_starts_on: asset.warrantyStartsOn ?? '',
        warranty_expires_on: asset.warrantyExpiresOn ?? '',
        warranty_months: '',
        warranty_reference: asset.warrantyReference ?? '',
        warranty_notes: asset.warrantyNotes ?? '',
    });
    const transfer = useForm({ asset_ids: [asset.internalId], to_location_id: String(locations[0]?.id ?? '') });
    const close = useForm({
        status: 'sold',
        reason: '',
        closed_on: '',
        close_notes: '',
        sale_amount: '',
        sale_currency: asset.defaultCurrency ?? 'EUR',
        sale_recipient: '',
    });
    const restore = useForm({ location_id: String(locations[0]?.id ?? '') });
    const documentForm = useForm({ category: 'invoice', title: '', document_on: '', notes: '', file: null as File | null });
    const photoForm = useForm({ title: '', file: null as File | null });
    const maintenance = useForm({
        serviced_on: '',
        type: 'inspection',
        title: '',
        description: '',
        provider: '',
        cost_amount: '',
        cost_currency: asset.defaultCurrency ?? 'EUR',
        next_service_on: '',
        notes: '',
    });
    const plan = useForm({ due_on: '', type: 'inspection', title: '', notes: '' });
    const complete = useForm({ serviced_on: '', type: 'inspection', title: '', cost_amount: '', cost_currency: asset.defaultCurrency ?? 'EUR' });
    const linkSpend = useForm({ spend_id: String(spendPicker[0]?.id ?? ''), allocated_amount: '' });
    const convert = useForm({
        amount: asset.purchaseAmountMajor ?? '',
        currency: asset.purchaseCurrency ?? asset.defaultCurrency ?? 'EUR',
        spent_at: asset.purchasedOn ?? '',
        category: 'other',
        description: asset.name || asset.product || '',
        store: asset.seller ?? '',
        list_id: String(spendLists[0]?.id ?? ''),
        idempotency_key: `asset-${asset.id}`,
        confirm: false as boolean,
    });
    const defaultDest = locations.find((l) => l.id !== asset.locationId) ?? locations[0];
    const [warehouseId, setWarehouseId] = useState(String(defaultDest?.warehouseId ?? warehouses[0]?.id ?? ''));
    const [to, setTo] = useState(String(defaultDest?.id ?? ''));
    const [restoreWarehouse, setRestoreWarehouse] = useState(String(locations[0]?.warehouseId ?? warehouses[0]?.id ?? ''));
    const [status, setStatus] = useState(asset.status);
    const [section, setSection] = useState<Section>('overview');
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.assets_title'), href: '/m/inventory/assets' },
        { title: asset.name || asset.product || t('inventory.asset_details'), href: `/m/inventory/assets/${asset.id}` },
    ];
    const destLocations = useMemo(
        () => locations.filter((l) => !warehouseId || String(l.warehouseId ?? '') === warehouseId),
        [locations, warehouseId],
    );
    const restoreLocations = useMemo(
        () => locations.filter((l) => !restoreWarehouse || String(l.warehouseId ?? '') === restoreWarehouse),
        [locations, restoreWarehouse],
    );
    const currencies = currencyOptions(asset.currencies ?? ['EUR']);
    const selectedList = spendLists.find((list) => String(list.id) === convert.data.list_id) ?? spendLists[0];
    const save: FormEventHandler = (e) => {
        e.preventDefault();
        meta.patch(route('inventory.assets.update', asset.id));
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={asset.name || asset.product || t('inventory.asset_details')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4 pb-24">
                <Link href="/m/inventory/assets" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.assets_title')}
                </Link>
                <header className="min-w-0">
                    <h1 className="font-heading text-primary truncate text-2xl">{asset.name || asset.product}</h1>
                    <p className="text-muted-foreground text-sm">{[asset.product, asset.brand, asset.model].filter(Boolean).join(' · ')}</p>
                    <p className="text-muted-foreground text-sm">
                        {assetStatusLabel(t, asset)}
                        {asset.warrantyStatus ? ` · ${t(`inventory.warranty_status_${asset.warrantyStatus}`)}` : ''}
                    </p>
                    {asset.presentationStatus === 'registration_reversed' ? (
                        <p className="text-muted-foreground text-sm">{t('inventory.asset_registration_reversed_note')}</p>
                    ) : null}
                </header>

                {flashStatus ? (
                    <p role="status" className="text-primary text-sm">
                        {flashStatus}
                    </p>
                ) : null}

                {asset.possessed ? (
                    <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                        <h2 className="text-primary text-sm font-medium">{t('inventory.correct_registration')}</h2>
                        <p className="text-muted-foreground text-sm">{t('inventory.correction_vs_lifecycle')}</p>
                        {registrationCorrection.eligible ? (
                            <>
                                <p className="text-text-secondary text-sm">{t('inventory.correct_registration_explain')}</p>
                                <Button type="button" variant="outline" onClick={() => setAsk({
                                    title: t('inventory.correct_registration'),
                                    description: `${t('inventory.correct_registration_confirm')}\n\n${t('inventory.correct_registration_explain')}`,
                                    confirmLabel: t('inventory.correct_registration'),
                                    run: () => {
                                        setAsking(true);
                                        setCorrectionError(null);
                                        router.post(route('inventory.assets.correct-registration', asset.id), {}, {
                                            onFinish: () => {
                                                setAsking(false);
                                                setAsk(null);
                                            },
                                            onError: (errors) => setCorrectionError(errors.correction || errors.movement_id || t('inventory.correct_registration_blocked')),
                                        });
                                    },
                                })}>
                                    {t('inventory.correct_registration')}
                                </Button>
                            </>
                        ) : (
                            <p className="text-sm">
                                {registrationCorrection.reason === 'group'
                                    ? t('inventory.correct_registration_group')
                                    : registrationCorrection.reason === 'later'
                                      ? t('inventory.asset_reverse_unsafe')
                                      : t('inventory.correct_registration_blocked')}
                            </p>
                        )}
                        <InputError message={correctionError || pageErrors.correction || pageErrors.movement_id} />
                    </section>
                ) : null}

                <div className="flex gap-2 overflow-x-auto pb-1" data-scroll-x>
                    {(
                        [
                            ['overview', 'inventory.edit'],
                            ['lifecycle', 'inventory.transfer_assets'],
                            ['files', 'inventory.add_document'],
                            ['service', 'inventory.add_maintenance'],
                            ['lifecycle', 'inventory.lifecycle_actions'],
                        ] as [Section, string][]
                    ).map(([next, key], i) => (
                        <Button key={`${next}-${i}`} type="button" variant="outline" className="shrink-0" onClick={() => setSection(next)}>
                            {t(key)}
                        </Button>
                    ))}
                </div>

                <div className="flex gap-2 overflow-x-auto pb-1" data-scroll-x>
                    {SECTIONS.filter((id) => id !== 'spends' || spendingAvailable).map((id) => (
                        <Button
                            key={id}
                            type="button"
                            variant={section === id ? 'default' : 'outline'}
                            className="shrink-0"
                            onClick={() => setSection(id)}
                        >
                            {t(`inventory.asset_section_${id}`)}
                        </Button>
                    ))}
                </div>

                {section === 'overview' ? (
                    <>
                        <section className="bg-surface-card grid grid-cols-1 gap-2 rounded-xl border p-4 sm:grid-cols-2">
                            <p className="text-sm">
                                <span className="text-muted-foreground block text-xs">{t('inventory.serial_number')}</span>
                                {asset.serialNumber || '—'}
                            </p>
                            <p className="text-sm">
                                <span className="text-muted-foreground block text-xs">{t('inventory.asset_tag')}</span>
                                {asset.assetTag || '—'}
                            </p>
                            <p className="text-sm">
                                <span className="text-muted-foreground block text-xs">{t('inventory.asset_condition')}</span>
                                {asset.condition ? t(`inventory.asset_condition_${asset.condition}`) : '—'}
                            </p>
                            <p className="text-sm">
                                <span className="text-muted-foreground block text-xs">{t('inventory.location_label')}</span>
                                {[
                                    asset.warehouse ? warehouseLabel(t, { key: asset.warehouseKey, name: asset.warehouse }) : null,
                                    asset.locationKey
                                        ? locLabel(t, asset.locationKey, {
                                              [asset.locationKey]: {
                                                  key: asset.locationKey,
                                                  name: asset.location ?? '',
                                                  icon: '',
                                                  isDefault: Boolean(asset.locationIsDefault),
                                              },
                                          })
                                        : asset.location,
                                ]
                                    .filter(Boolean)
                                    .join(' / ') || '—'}
                            </p>
                        </section>
                        <form onSubmit={save} className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                            <h2 className="text-primary text-sm font-medium">{t('inventory.edit')}</h2>
                            <Label htmlFor="asset-name">{t('inventory.asset_name')}</Label>
                            <Input
                                id="asset-name"
                                value={meta.data.name}
                                onChange={(e) => meta.setData('name', e.target.value)}
                                className="text-base md:text-sm"
                            />
                            <Picker
                                id="asset-condition-edit"
                                searchable={false}
                                fallbackIcon={Package}
                                options={[
                                    { value: '', label: t('inventory.asset_condition_optional') },
                                    ...['new', 'good', 'fair', 'poor', 'broken'].map((c) => ({
                                        value: c,
                                        label: t(`inventory.asset_condition_${c}`),
                                    })),
                                ]}
                                selected={[meta.data.condition]}
                                onChange={(v) => meta.setData('condition', v[0] ?? '')}
                            />
                            <Input
                                id="asset-notes"
                                value={meta.data.notes}
                                onChange={(e) => meta.setData('notes', e.target.value)}
                                className="text-base md:text-sm"
                            />
                            <Button type="submit" disabled={meta.processing}>
                                {t('inventory.save')}
                            </Button>
                        </form>
                        {asset.productId ? (
                            <Link href={`/m/inventory/products/${asset.productId}`} className="text-primary text-sm underline">
                                {asset.product}
                            </Link>
                        ) : null}
                    </>
                ) : null}

                {section === 'purchase' ? (
                    <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                        <h2 className="text-primary text-sm font-medium">{t('inventory.purchase_info')}</h2>
                        <p className="text-sm">
                            {asset.purchasedOn ? invDate(asset.purchasedOn) : t('inventory.purchase_unknown')}
                            {asset.purchaseAmount != null && asset.purchaseCurrency
                                ? ` · ${money(asset.purchaseAmount, asset.purchaseCurrency)}`
                                : ` · ${t('inventory.price_unknown')}`}
                        </p>
                        <form
                            className="flex flex-col gap-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                purchase.patch(route('inventory.assets.purchase', asset.id));
                            }}
                        >
                            <Label htmlFor="purchased-on">{t('inventory.purchase_date')}</Label>
                            <Input
                                id="purchased-on"
                                type="date"
                                value={purchase.data.purchased_on}
                                onChange={(e) => purchase.setData('purchased_on', e.target.value)}
                            />
                            <Label htmlFor="purchase-amount">{t('inventory.purchase_price')}</Label>
                            <Input
                                id="purchase-amount"
                                inputMode="decimal"
                                value={purchase.data.purchase_amount}
                                onChange={(e) => purchase.setData('purchase_amount', e.target.value)}
                                className="text-base md:text-sm"
                            />
                            <Picker
                                fallbackIcon={Package}
                                options={currencies}
                                selected={[purchase.data.purchase_currency]}
                                onChange={(v) => purchase.setData('purchase_currency', v[0] ?? purchase.data.purchase_currency)}
                            />
                            <Label htmlFor="seller">{t('inventory.seller')}</Label>
                            <Input
                                id="seller"
                                value={purchase.data.seller}
                                onChange={(e) => purchase.setData('seller', e.target.value)}
                                className="text-base md:text-sm"
                            />
                            <Label htmlFor="invoice">{t('inventory.invoice_number')}</Label>
                            <Input
                                id="invoice"
                                value={purchase.data.invoice_number}
                                onChange={(e) => purchase.setData('invoice_number', e.target.value)}
                                className="text-base md:text-sm"
                            />
                            <Input
                                value={purchase.data.purchase_reference}
                                onChange={(e) => purchase.setData('purchase_reference', e.target.value)}
                                placeholder={t('inventory.purchase_reference')}
                                className="text-base md:text-sm"
                            />
                            <Input
                                value={purchase.data.purchase_notes}
                                onChange={(e) => purchase.setData('purchase_notes', e.target.value)}
                                placeholder={t('inventory.notes_label')}
                                className="text-base md:text-sm"
                            />
                            <InputError message={purchase.errors.purchase_amount || purchase.errors.purchased_on} />
                            <Button type="submit" disabled={purchase.processing}>
                                {t('inventory.save_purchase')}
                            </Button>
                        </form>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => {
                                setAsk({
                                    title: t('inventory.clear_purchase'),
                                    description: t('inventory.clear_purchase_confirm'),
                                    confirmLabel: t('inventory.clear_purchase'),
                                    run: () => purchase.post(route('inventory.assets.purchase.clear', asset.id), { onFinish: () => setAsk(null) }),
                                });
                            }}
                        >
                            {t('inventory.clear_purchase')}
                        </Button>
                    </section>
                ) : null}

                {section === 'warranty' ? (
                    <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                        <h2 className="text-primary text-sm font-medium">{t('inventory.warranty')}</h2>
                        <p className="text-sm">{t(`inventory.warranty_status_${asset.warrantyStatus ?? 'unknown'}`)}</p>
                        {asset.warrantyStartsOn && asset.warrantyProgress != null ? (
                            <div className="bg-muted h-2 overflow-hidden rounded-full">
                                <div className="bg-primary h-2" style={{ width: `${asset.warrantyProgress}%` }} />
                            </div>
                        ) : null}
                        <form
                            className="flex flex-col gap-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                warranty.patch(route('inventory.assets.warranty', asset.id));
                            }}
                        >
                            <Input
                                value={warranty.data.warranty_provider}
                                onChange={(e) => warranty.setData('warranty_provider', e.target.value)}
                                placeholder={t('inventory.warranty_provider')}
                                className="text-base md:text-sm"
                            />
                            <Label htmlFor="warranty-start">{t('inventory.warranty_start')}</Label>
                            <Input
                                id="warranty-start"
                                type="date"
                                value={warranty.data.warranty_starts_on}
                                onChange={(e) => warranty.setData('warranty_starts_on', e.target.value)}
                            />
                            <Label htmlFor="warranty-end">{t('inventory.warranty_until')}</Label>
                            <Input
                                id="warranty-end"
                                type="date"
                                value={warranty.data.warranty_expires_on}
                                onChange={(e) => warranty.setData('warranty_expires_on', e.target.value)}
                            />
                            <Input
                                value={warranty.data.warranty_months}
                                onChange={(e) => warranty.setData('warranty_months', e.target.value)}
                                placeholder={t('inventory.warranty_months')}
                                className="text-base md:text-sm"
                            />
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => {
                                    const months = Number(warranty.data.warranty_months);
                                    if (warranty.data.warranty_starts_on && months >= 1) {
                                        warranty.setData('warranty_expires_on', addMonthsNoOverflow(warranty.data.warranty_starts_on, months));
                                    }
                                }}
                            >
                                {t('inventory.calculate_warranty_expiry')}
                            </Button>
                            <Input
                                value={warranty.data.warranty_reference}
                                onChange={(e) => warranty.setData('warranty_reference', e.target.value)}
                                placeholder={t('inventory.warranty_reference')}
                                className="text-base md:text-sm"
                            />
                            <Input
                                value={warranty.data.warranty_notes}
                                onChange={(e) => warranty.setData('warranty_notes', e.target.value)}
                                placeholder={t('inventory.notes_label')}
                                className="text-base md:text-sm"
                            />
                            <InputError message={warranty.errors.warranty_expires_on || warranty.errors.warranty_months} />
                            <Button type="submit">{t('inventory.save_warranty')}</Button>
                        </form>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => {
                                setAsk({
                                    title: t('inventory.clear_warranty'),
                                    description: t('inventory.clear_warranty_confirm'),
                                    confirmLabel: t('inventory.clear_warranty'),
                                    run: () => warranty.post(route('inventory.assets.warranty.clear', asset.id), { onFinish: () => setAsk(null) }),
                                });
                            }}
                        >
                            {t('inventory.clear_warranty')}
                        </Button>
                    </section>
                ) : null}

                {section === 'files' ? (
                    <>
                        <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                            <h2 className="text-primary text-sm font-medium">{t('inventory.documents')}</h2>
                            {(asset.documents ?? []).map((doc) => (
                                <div key={doc.id} className="flex min-w-0 flex-col gap-2 rounded-lg border p-3">
                                    <a href={doc.url} className="text-primary min-w-0 truncate text-sm underline">
                                        {doc.title}
                                    </a>
                                    <Input
                                        defaultValue={doc.title}
                                        className="text-base md:text-sm"
                                        onBlur={(e) => {
                                            const title = e.target.value.trim();
                                            if (title && title !== doc.title) {
                                                router.patch(route('inventory.assets.documents.update', [asset.id, doc.id]), {
                                                    title,
                                                    category: doc.category,
                                                });
                                            }
                                        }}
                                    />
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => {
                                            setAsk({
                                                title: t('inventory.delete'),
                                                description: t('inventory.delete_document_confirm'),
                                                confirmLabel: t('inventory.delete'),
                                                run: () => documentForm.delete(route('inventory.assets.documents.destroy', [asset.id, doc.id]), { onFinish: () => setAsk(null) }),
                                            });
                                        }}
                                    >
                                        {t('inventory.delete')}
                                    </Button>
                                </div>
                            ))}
                            <form
                                className="flex flex-col gap-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    documentForm.post(route('inventory.assets.documents.store', asset.id), { forceFormData: true });
                                }}
                            >
                                <Picker
                                    searchable={false}
                                    fallbackIcon={Package}
                                    options={DOCS.map((c) => ({ value: c, label: t(`inventory.document_${c}`) }))}
                                    selected={[documentForm.data.category]}
                                    onChange={(v) => documentForm.setData('category', v[0] ?? 'other')}
                                />
                                <Input
                                    value={documentForm.data.title}
                                    onChange={(e) => documentForm.setData('title', e.target.value)}
                                    placeholder={t('inventory.document_title')}
                                    className="text-base md:text-sm"
                                />
                                <Input
                                    type="file"
                                    accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp"
                                    onChange={(e) => documentForm.setData('file', e.target.files?.[0] ?? null)}
                                />
                                <InputError message={documentForm.errors.file} />
                                <Button type="submit">{t('inventory.add_document')}</Button>
                            </form>
                            <InventoryLoadMore
                                page={documentPage}
                                href={`/m/inventory/assets/${asset.id}`}
                                query={{ photo_page: photoPage?.page, history_page: historyPage?.page, maint_page: maintenancePage?.page }}
                                pageParam="doc_page"
                            />
                        </section>
                        <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                            <h2 className="text-primary text-sm font-medium">{t('inventory.asset_photos')}</h2>
                            <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                                {(asset.photos ?? []).map((photo) => (
                                    <div key={photo.id} className="flex min-w-0 flex-col gap-1">
                                        <img src={photo.url} alt={photo.title ?? ''} className="h-24 w-full rounded-lg object-cover" />
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={() => {
                                                setAsk({
                                                    title: t('inventory.delete'),
                                                    description: t('inventory.delete_photo_confirm'),
                                                    confirmLabel: t('inventory.delete'),
                                                    run: () => photoForm.delete(route('inventory.assets.photos.destroy', [asset.id, photo.id]), { onFinish: () => setAsk(null) }),
                                                });
                                            }}
                                        >
                                            {t('inventory.delete')}
                                        </Button>
                                    </div>
                                ))}
                            </div>
                            <form
                                className="flex flex-col gap-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    photoForm.post(route('inventory.assets.photos.store', asset.id), { forceFormData: true });
                                }}
                            >
                                <Input
                                    type="file"
                                    accept="image/jpeg,image/png,image/webp"
                                    onChange={(e) => photoForm.setData('file', e.target.files?.[0] ?? null)}
                                />
                                <Button type="submit">{t('inventory.add_photo')}</Button>
                            </form>
                            <InventoryLoadMore
                                page={photoPage}
                                href={`/m/inventory/assets/${asset.id}`}
                                query={{ doc_page: documentPage?.page, history_page: historyPage?.page, maint_page: maintenancePage?.page }}
                                pageParam="photo_page"
                            />
                        </section>
                    </>
                ) : null}

                {section === 'service' ? (
                    <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                        <h2 className="text-primary text-sm font-medium">{t('inventory.service_history')}</h2>
                        {(asset.maintenance ?? []).map((row) => (
                            <div key={row.id} className="flex min-w-0 flex-col gap-2 rounded-lg border p-3">
                                <p className="text-sm">
                                    {row.servicedOn ? invDate(row.servicedOn) : ''} · {t(`inventory.maintenance_${row.type}`)} · {row.title}
                                    {row.costAmount != null && row.costCurrency ? ` · ${money(row.costAmount, row.costCurrency)}` : ''}
                                </p>
                                <Input
                                    defaultValue={row.title}
                                    className="text-base md:text-sm"
                                    onBlur={(e) => {
                                        const title = e.target.value.trim();
                                        if (title && title !== row.title) {
                                            router.patch(route('inventory.assets.maintenance.update', [asset.id, row.id]), { title });
                                        }
                                    }}
                                />
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => {
                                        setAsk({
                                            title: t('inventory.delete'),
                                            description: t('inventory.delete_maintenance_confirm'),
                                            confirmLabel: t('inventory.delete'),
                                            run: () => maintenance.delete(route('inventory.assets.maintenance.destroy', [asset.id, row.id]), { onFinish: () => setAsk(null) }),
                                        });
                                    }}
                                >
                                    {t('inventory.delete')}
                                </Button>
                            </div>
                        ))}
                        <InventoryLoadMore
                            page={maintenancePage}
                            href={`/m/inventory/assets/${asset.id}`}
                            query={{ history_page: historyPage?.page, doc_page: documentPage?.page, photo_page: photoPage?.page }}
                            pageParam="maint_page"
                        />
                        {(asset.plans ?? [])
                            .filter((row) => !row.completed)
                            .map((row) => (
                                <form
                                    key={row.id}
                                    className="flex flex-col gap-2 rounded-lg border p-3"
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        complete.transform((data) => ({ ...data, title: data.title || row.title, type: row.type }));
                                        complete.post(route('inventory.assets.plans.complete', [asset.id, row.id]));
                                    }}
                                >
                                    <p className="text-sm">
                                        {t('inventory.next_service')}: {row.dueOn ? invDate(row.dueOn) : ''} · {row.title}
                                    </p>
                                    <Input
                                        type="date"
                                        value={complete.data.serviced_on}
                                        onChange={(e) => complete.setData('serviced_on', e.target.value)}
                                    />
                                    <Button type="submit">{t('inventory.complete_service')}</Button>
                                </form>
                            ))}
                        <form
                            className="flex flex-col gap-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                maintenance.post(route('inventory.assets.maintenance.store', asset.id));
                            }}
                        >
                            <Label htmlFor="maintenance-date">
                                {t('inventory.maintenance_date')}
                                <RequiredMark />
                            </Label>
                            <Input
                                id="maintenance-date"
                                type="date"
                                value={maintenance.data.serviced_on}
                                onChange={(e) => maintenance.setData('serviced_on', e.target.value)}
                            />
                            <InputError message={maintenance.errors.serviced_on} />
                            <Label>
                                {t('inventory.maintenance_type')}
                                <RequiredMark />
                            </Label>
                            <Picker
                                searchable={false}
                                fallbackIcon={Package}
                                options={TYPES.map((type) => ({ value: type, label: t(`inventory.maintenance_${type}`) }))}
                                selected={[maintenance.data.type]}
                                onChange={(v) => maintenance.setData('type', v[0] ?? 'other')}
                            />
                            <InputError message={maintenance.errors.type} />
                            <Label htmlFor="maintenance-title">
                                {t('inventory.maintenance_title_label')}
                                <RequiredMark />
                            </Label>
                            <Input
                                id="maintenance-title"
                                value={maintenance.data.title}
                                onChange={(e) => maintenance.setData('title', e.target.value)}
                                placeholder={t('inventory.maintenance_title')}
                                className="text-base md:text-sm"
                            />
                            <InputError message={maintenance.errors.title} />
                            <Input
                                value={maintenance.data.cost_amount}
                                onChange={(e) => maintenance.setData('cost_amount', e.target.value)}
                                placeholder={t('inventory.maintenance_cost')}
                                className="text-base md:text-sm"
                            />
                            <Input
                                type="date"
                                value={maintenance.data.next_service_on}
                                onChange={(e) => maintenance.setData('next_service_on', e.target.value)}
                            />
                            <InputError message={maintenance.errors.cost_amount || maintenance.errors.next_service_on} />
                            <Button type="submit">{t('inventory.add_maintenance')}</Button>
                        </form>
                        <form
                            className="flex flex-col gap-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                plan.post(route('inventory.assets.plans.store', asset.id));
                            }}
                        >
                            <Input type="date" value={plan.data.due_on} onChange={(e) => plan.setData('due_on', e.target.value)} />
                            <Input
                                value={plan.data.title}
                                onChange={(e) => plan.setData('title', e.target.value)}
                                placeholder={t('inventory.next_service')}
                                className="text-base md:text-sm"
                            />
                            <Button type="submit" variant="outline">
                                {t('inventory.schedule_service')}
                            </Button>
                        </form>
                    </section>
                ) : null}

                {section === 'spends' && spendingAvailable ? (
                    <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                        <h2 className="text-primary text-sm font-medium">{t('inventory.linked_spends')}</h2>
                        {(asset.spends ?? []).map((row, i) => (
                            <p key={row.id ?? i} className="text-sm">
                                {row.visible && row.amount != null && row.currency
                                    ? `${money(row.amount, row.currency)}${row.note ? ` · ${row.note}` : ''}${row.shared ? ` · ${t('inventory.shared_expense')}` : ''}`
                                    : t('inventory.spend_hidden')}
                                {row.visible && row.id ? (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        className="ml-2"
                                        onClick={() => linkSpend.delete(route('inventory.assets.spends.unlink', [asset.id, row.id]))}
                                    >
                                        {t('inventory.unlink_spend')}
                                    </Button>
                                ) : null}
                            </p>
                        ))}
                        <form
                            className="flex flex-col gap-3"
                            onSubmit={(e) => {
                                e.preventDefault();
                                linkSpend.transform((data) => ({ ...data, spend_id: Number(data.spend_id) }));
                                linkSpend.post(route('inventory.assets.spends.link', asset.id));
                            }}
                        >
                            <Picker
                                fallbackIcon={Package}
                                options={spendPicker.map((s) => ({
                                    value: String(s.id),
                                    label: `${s.spentAt ?? ''} ${s.note || s.store || s.listName || s.id}`,
                                }))}
                                selected={[linkSpend.data.spend_id]}
                                onChange={(v) => linkSpend.setData('spend_id', v[0] ?? '')}
                            />
                            <Button type="submit">{t('inventory.link_spend')}</Button>
                        </form>
                        {!asset.conversion?.converted ? (
                            <form
                                className="flex flex-col gap-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    convert.transform((data) => ({
                                        ...data,
                                        list_id: data.list_id ? Number(data.list_id) : null,
                                        confirm: data.confirm ? 1 : 0,
                                    }));
                                    convert.post(route('inventory.assets.spends.convert', asset.id));
                                }}
                            >
                                <p className="text-muted-foreground text-sm">{t('inventory.create_spend_help')}</p>
                                <Input
                                    value={convert.data.amount}
                                    onChange={(e) => convert.setData('amount', e.target.value)}
                                    className="text-base md:text-sm"
                                />
                                <Picker
                                    fallbackIcon={Package}
                                    options={currencies}
                                    selected={[convert.data.currency]}
                                    onChange={(v) => convert.setData('currency', v[0] ?? convert.data.currency)}
                                />
                                <Input type="date" value={convert.data.spent_at} onChange={(e) => convert.setData('spent_at', e.target.value)} />
                                <Picker
                                    fallbackIcon={Package}
                                    options={spendLists.map((list) => ({ value: String(list.id), label: list.name }))}
                                    selected={[convert.data.list_id]}
                                    onChange={(v) => convert.setData('list_id', v[0] ?? '')}
                                />
                                <Picker
                                    searchable={false}
                                    fallbackIcon={Package}
                                    options={(selectedList?.categories ?? ['other']).map((c) => ({ value: c, label: c }))}
                                    selected={[convert.data.category]}
                                    onChange={(v) => convert.setData('category', v[0] ?? 'other')}
                                />
                                <Input
                                    value={convert.data.description}
                                    onChange={(e) => convert.setData('description', e.target.value)}
                                    className="text-base md:text-sm"
                                />
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={convert.data.confirm}
                                        onChange={(e) => convert.setData('confirm', e.target.checked)}
                                    />
                                    {t('inventory.create_spend_confirm')}
                                </label>
                                <Button type="submit">{t('inventory.create_spend')}</Button>
                            </form>
                        ) : (
                            <p className="text-sm">{t('inventory.spend_already_created')}</p>
                        )}
                    </section>
                ) : null}

                {section === 'lifecycle' ? (
                    <>
                        {asset.possessed ? (
                            <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                                <h2 className="text-primary text-sm font-medium">{t('inventory.lifecycle_actions')}</h2>
                                <div className="flex flex-wrap gap-2">
                                    {[
                                        ['active', 'put_into_use'],
                                        ['storage', 'move_to_storage'],
                                        ['repair', 'mark_repair'],
                                        ['retired', 'retire_asset'],
                                    ].map(([value, key]) => (
                                        <Button
                                            key={value}
                                            type="button"
                                            variant={status === value ? 'default' : 'outline'}
                                            onClick={() => setStatus(value)}
                                        >
                                            {t(`inventory.${key}`)}
                                        </Button>
                                    ))}
                                </div>
                                <form
                                    onSubmit={(e) => {
                                        e.preventDefault();
                                        meta.transform(() => ({ status }));
                                        meta.post(route('inventory.assets.status', asset.id));
                                    }}
                                >
                                    <Button type="submit" variant="outline">
                                        {t('inventory.apply_status')}
                                    </Button>
                                </form>
                            </section>
                        ) : null}
                        {asset.possessed ? (
                            <form
                                className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    transfer.transform((data) => ({ ...data, to_location_id: Number(to) }));
                                    transfer.post(route('inventory.assets.transfer'));
                                }}
                            >
                                <Label>{t('inventory.transfer_assets')}</Label>
                                <Picker
                                    fallbackIcon={Warehouse}
                                    options={warehouses.map((w) => ({ value: String(w.id), label: warehouseLabel(t, w) }))}
                                    selected={[warehouseId]}
                                    onChange={(v) => {
                                        const next = v[0] ?? '';
                                        const first =
                                            locations.find((l) => String(l.warehouseId ?? '') === next && l.id !== asset.locationId) ??
                                            locations.find((l) => String(l.warehouseId ?? '') === next);
                                        setWarehouseId(next);
                                        setTo(first ? String(first.id) : to);
                                    }}
                                />
                                <Picker
                                    fallbackIcon={MapPin}
                                    options={destLocations.map((l) => ({
                                        value: String(l.id),
                                        label: l.key
                                            ? locLabel(
                                                  t,
                                                  l.key,
                                                  Object.fromEntries(
                                                      locations.map((row) => [
                                                          row.key ?? String(row.id),
                                                          {
                                                              key: row.key ?? String(row.id),
                                                              name: row.name,
                                                              icon: '',
                                                              isDefault: Boolean(row.isDefault),
                                                          },
                                                      ]),
                                                  ),
                                              )
                                            : l.name,
                                    }))}
                                    selected={[to]}
                                    onChange={(v) => setTo(v[0] ?? to)}
                                />
                                <Button type="submit">{t('inventory.transfer_assets')}</Button>
                            </form>
                        ) : (
                            <form
                                className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    restore.transform((data) => ({ ...data, location_id: Number(data.location_id) }));
                                    restore.post(route('inventory.assets.restore', asset.id));
                                }}
                            >
                                <Label>{t('inventory.restore_asset')}</Label>
                                <Picker
                                    fallbackIcon={Warehouse}
                                    options={warehouses.map((w) => ({ value: String(w.id), label: warehouseLabel(t, w) }))}
                                    selected={[restoreWarehouse]}
                                    onChange={(v) => setRestoreWarehouse(v[0] ?? '')}
                                />
                                <Picker
                                    fallbackIcon={MapPin}
                                    options={restoreLocations.map((l) => ({
                                        value: String(l.id),
                                        label: l.key
                                            ? locLabel(
                                                  t,
                                                  l.key,
                                                  Object.fromEntries(
                                                      locations.map((row) => [
                                                          row.key ?? String(row.id),
                                                          {
                                                              key: row.key ?? String(row.id),
                                                              name: row.name,
                                                              icon: '',
                                                              isDefault: Boolean(row.isDefault),
                                                          },
                                                      ]),
                                                  ),
                                              )
                                            : l.name,
                                    }))}
                                    selected={[restore.data.location_id]}
                                    onChange={(v) => restore.setData('location_id', v[0] ?? '')}
                                />
                                <Button type="submit">{t('inventory.restore_ownership')}</Button>
                            </form>
                        )}
                        {asset.possessed ? (
                            <form
                                className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    setAsk({
                                        title: t('inventory.close_asset'),
                                        description: t('inventory.close_confirm'),
                                        confirmLabel: t('inventory.close_asset'),
                                        run: () => close.post(route('inventory.assets.close', asset.id), { onFinish: () => setAsk(null) }),
                                    });
                                }}
                            >
                                <Label>{t('inventory.close_asset')}</Label>
                                <p className="text-muted-foreground text-xs">{t('inventory.correction_vs_lifecycle')}</p>
                                <div className="flex flex-wrap gap-2">
                                    {['sold', 'disposed', 'lost'].map((value) => (
                                        <Button
                                            key={value}
                                            type="button"
                                            variant={close.data.status === value ? 'default' : 'outline'}
                                            onClick={() => close.setData('status', value)}
                                        >
                                            {t(`inventory.asset_status_${value}`)}
                                        </Button>
                                    ))}
                                </div>
                                <Input type="date" value={close.data.closed_on} onChange={(e) => close.setData('closed_on', e.target.value)} />
                                <Label htmlFor="close-reason">
                                    {t('inventory.close_reason_label')}
                                    <RequiredMark />
                                </Label>
                                <Input
                                    id="close-reason"
                                    value={close.data.reason}
                                    onChange={(e) => close.setData('reason', e.target.value)}
                                    placeholder={t('inventory.close_reason')}
                                    className="text-base md:text-sm"
                                />
                                <Input
                                    value={close.data.close_notes}
                                    onChange={(e) => close.setData('close_notes', e.target.value)}
                                    placeholder={t('inventory.notes_label')}
                                    className="text-base md:text-sm"
                                />
                                <Input
                                    value={close.data.sale_amount}
                                    onChange={(e) => close.setData('sale_amount', e.target.value)}
                                    placeholder={t('inventory.sale_amount')}
                                    className="text-base md:text-sm"
                                />
                                <Picker
                                    fallbackIcon={Package}
                                    options={currencies}
                                    selected={[close.data.sale_currency]}
                                    onChange={(v) => close.setData('sale_currency', v[0] ?? close.data.sale_currency)}
                                />
                                <Input
                                    value={close.data.sale_recipient}
                                    onChange={(e) => close.setData('sale_recipient', e.target.value)}
                                    placeholder={t('inventory.sale_recipient')}
                                    className="text-base md:text-sm"
                                />
                                <InputError message={close.errors.reason} />
                                <Button type="submit" variant="outline">
                                    {t('inventory.close_asset')}
                                </Button>
                            </form>
                        ) : (
                            <p className="text-sm">
                                {asset.closeReason || assetStatusLabel(t, asset)}
                                {asset.saleAmount != null && asset.saleCurrency ? ` · ${money(asset.saleAmount, asset.saleCurrency)}` : ''}
                            </p>
                        )}
                    </>
                ) : null}

                {section === 'history' ? (
                    <section className="flex flex-col gap-2">
                        <h2 className="text-primary text-sm font-medium">{t('inventory.asset_history')}</h2>
                        {(asset.timeline ?? history).length === 0 ? (
                            <p className="text-muted-foreground text-sm">{t('inventory.no_movements')}</p>
                        ) : null}
                        {(asset.timeline ?? []).map((row, i) => (
                            <p key={`${row.kind}-${i}`} className="bg-surface-card rounded-xl border px-3 py-2 text-sm">
                                {t(`inventory.asset_action_${row.action}`) !== `inventory.asset_action_${row.action}`
                                    ? t(`inventory.asset_action_${row.action}`)
                                    : row.title || row.action}
                                {row.toStatus ? ` · ${t(`inventory.asset_status_${row.toStatus}`)}` : ''}
                                {row.eventOn ? ` · ${invDate(row.eventOn)}` : ''}
                                {row.recordedAt ? ` · ${t('inventory.recorded_at')} ${invDate(row.recordedAt)}` : ''}
                            </p>
                        ))}
                        <InventoryLoadMore
                            page={historyPage}
                            href={`/m/inventory/assets/${asset.id}`}
                            query={{ maint_page: maintenancePage?.page, doc_page: documentPage?.page, photo_page: photoPage?.page }}
                            pageParam="history_page"
                        />
                    </section>
                ) : null}
                <ConfirmDialog
                    open={ask !== null}
                    title={ask?.title ?? ''}
                    description={ask?.description ?? ''}
                    confirmLabel={ask?.confirmLabel ?? t('inventory.save')}
                    cancelLabel={t('inventory.cancel')}
                    pending={asking || close.processing || purchase.processing || warranty.processing}
                    onCancel={() => {
                        if (!asking) setAsk(null);
                    }}
                    onConfirm={() => ask?.run()}
                />
            </div>
        </AppLayout>
    );
}
