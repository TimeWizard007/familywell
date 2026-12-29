import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { useCallback, useState } from 'react';

import InputError from '@/components/input-error';
import { InventoryScanner, type ScanHit } from '@/components/inventory-scanner';
import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { qtyLabel, trimQty } from '@/lib/exact-qty';
import { useT, type TFn } from '@/lib/i18n';
import { assetStatusLabel, invDate, locLabel, locationCrumb, unitLabel, warehouseLabel, type InvLocation } from '@/lib/inventory';
import { useInventoryRealtime } from '@/lib/inventory-realtime';
import { xsrf } from '@/lib/save';
import { readScanDraft, safeAppPath, writeScanDraft } from '@/lib/scan-draft';
import type { BreadcrumbItem } from '@/types';

type ProductOpt = { id: number; publicId: string; name: string; brand: string | null; packages: { id: number; name: string }[] };
type Result = Record<string, unknown> & { kind?: string };

export default function InventoryScanPage({
    intent,
    returnTo,
    familyId,
    products,
    offEnabled = false,
    offImagesEnabled = false,
}: {
    intent?: string | null;
    returnTo: string;
    familyId?: number;
    products: ProductOpt[];
    offEnabled?: boolean;
    offImagesEnabled?: boolean;
}) {
    const t = useT();
    useInventoryRealtime(familyId);
    const [result, setResult] = useState<Result | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [pendingTransfer, setPendingTransfer] = useState<{ locationId: number; label: string } | null>(null);
    const [scannerKey, setScannerKey] = useState(0);
    const create = useForm({
        name: '',
        barcode: '',
        format: 'ean13',
        stock_unit: 'pieces',
        confirm: false,
        brand: '',
        description: '',
        category: '',
        category_contract: 'canonical',
        package_quantity: '',
        package_unit: '',
        confirm_package: false,
        accept_off: false,
        accept_image: false,
        tracking_mode: 'consumable',
    });
    const [offBusy, setOffBusy] = useState(false);
    const [offResult, setOffResult] = useState<Result | null>(null);
    const assign = useForm({ product_id: '', barcode: '', format: 'ean13', package_id: '', package_name: '', package_stock: '1', confirm: false });
    const back = safeAppPath(returnTo, '/m/inventory');
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.scan_title'), href: '/m/inventory/scan' },
    ];

    const lookup = useCallback(
        async (hit: ScanHit) => {
            setBusy(true);
            setError(null);
            try {
                const shopping = intent === 'shopping';
                const res = await fetch(shopping ? '/m/shopping/scan/resolve' : '/m/inventory/scan/resolve', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': xsrf(),
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({ code: hit.code, format: hit.format === 'qr' ? null : hit.format }),
                });
                const data = (await res.json()) as Result & { message?: string; errors?: { code?: string[] } };
                if (!res.ok) {
                    setError(data.errors?.code?.[0] || data.message || t('inventory.scan_invalid'));
                    setResult(null);
                    setScannerKey((n) => n + 1);
                    return;
                }
                setResult(data);
                if (data.kind === 'unknown') {
                    setOffResult(null);
                    create.setData({
                        name: '',
                        barcode: String(data.code ?? hit.code),
                        format: String(data.format ?? hit.format ?? 'ean13'),
                        stock_unit: 'pieces',
                        confirm: false,
                        brand: '',
                        description: '',
                        category: '',
                        category_contract: 'canonical',
                        package_quantity: '',
                        package_unit: '',
                        confirm_package: false,
                        accept_off: false,
                        accept_image: false,
                        tracking_mode: 'consumable',
                    });
                    assign.setData({
                        product_id: '',
                        barcode: String(data.code ?? hit.code),
                        format: String(data.format ?? hit.format ?? 'ean13'),
                        package_id: '',
                        package_name: '',
                        package_stock: '1',
                        confirm: false,
                    });
                }
            } catch {
                setError(t('inventory.scan_invalid'));
            } finally {
                setBusy(false);
            }
        },
        [assign, create, intent, t],
    );

    const again = () => {
        setResult(null);
        setError(null);
        setOffResult(null);
    };

    const lookupOff = async () => {
        if (!result || result.kind !== 'unknown') {
            return;
        }
        setOffBusy(true);
        setError(null);
        try {
            const res = await fetch('/m/inventory/scan/off', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': xsrf(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ code: result.code, format: result.format }),
            });
            const data = (await res.json()) as Result & { message?: string; errors?: { code?: string[] } };
            if (!res.ok) {
                setError(data.errors?.code?.[0] || data.message || t('inventory.off_unavailable'));
                return;
            }
            setOffResult(data);
            const suggestion = data.suggestion as {
                name?: string;
                brand?: string;
                description?: string;
                category?: string;
                packageQuantity?: string;
                packageUnit?: string;
                packageResolved?: boolean;
            } | null;
            if (suggestion) {
                create.setData('name', suggestion.name ?? '');
                create.setData('brand', suggestion.brand ?? '');
                create.setData('description', suggestion.description ?? '');
                create.setData('category', suggestion.category ?? '');
                create.setData('package_quantity', suggestion.packageResolved ? String(suggestion.packageQuantity ?? '') : '');
                create.setData('package_unit', suggestion.packageResolved ? String(suggestion.packageUnit ?? '') : '');
                create.setData('accept_off', false);
                create.setData('accept_image', false);
            }
        } catch {
            setError(t('inventory.off_unavailable'));
        } finally {
            setOffBusy(false);
        }
    };

    const applyLocation = (locationId: number, archived: boolean, label?: string) => {
        if (archived) {
            setError(t('inventory.scan_archived_location'));
            return;
        }
        const draft = readScanDraft();
        if (intent === 'asset-transfer' && draft?.assetInternalId) {
            setPendingTransfer({ locationId, label: label || String(locationId) });
            return;
        }
        writeScanDraft({
            returnTo: back,
            intent,
            locationId,
            fromLocationId: intent === 'transfer-from' ? locationId : undefined,
            toLocationId: intent === 'transfer-to' || intent === 'receive' || intent === 'putaway' ? locationId : undefined,
        });
        router.visit(back);
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('inventory.scan_title')} />
            <div className="mx-auto flex w-full max-w-lg flex-col gap-4 p-4 pb-24">
                <Link href={back} className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.scan_cancel')}
                </Link>
                <header>
                    <h1 className="font-heading text-primary text-2xl">{t('inventory.scan_title')}</h1>
                    <p className="text-muted-foreground text-sm">{t('inventory.scan_subtitle')}</p>
                </header>
                {!result ? <InventoryScanner key={scannerKey} paused={busy} onScan={(hit) => void lookup(hit)} /> : null}
                {error ? <p className="text-destructive text-sm">{error}</p> : null}
                {pendingTransfer ? (
                    <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                        <p className="text-sm">{t('inventory.scan_transfer_review')}</p>
                        <p className="text-muted-foreground truncate text-sm">{pendingTransfer.label}</p>
                        <Button
                            type="button"
                            className="min-h-11"
                            onClick={() => {
                                const draft = readScanDraft();
                                if (!draft?.assetInternalId) return;
                                router.post(
                                    '/m/inventory/assets/transfer',
                                    {
                                        asset_ids: [draft.assetInternalId],
                                        to_location_id: pendingTransfer.locationId,
                                        idempotency_key: `scan:${draft.assetInternalId}:${pendingTransfer.locationId}`,
                                    },
                                    { onSuccess: () => router.visit(`/m/inventory/assets/${draft.assetPublicId}`) },
                                );
                            }}
                        >
                            {t('inventory.transfer_assets')}
                        </Button>
                    </section>
                ) : null}
                {result?.kind === 'product' ? <KnownProduct result={result} intent={intent} returnTo={back} onAgain={again} /> : null}
                {result?.kind === 'asset' ? <KnownAsset result={result} intent={intent} returnTo={back} onAgain={again} /> : null}
                {result?.kind === 'unknown' ? (
                    <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                        <h2 className="text-primary text-sm font-medium">{t('inventory.scan_unknown_title')}</h2>
                        <p className="text-muted-foreground text-sm">
                            {String(result.code ?? '')} · {String(result.format ?? '')}
                        </p>
                        <p className="text-muted-foreground text-xs">{t('inventory.off_local_catalog')}</p>
                        <Label>{t('inventory.tracking_mode')}</Label>
                        <Picker
                            searchable={false}
                            options={[
                                { value: 'consumable', label: t('inventory.tracking_consumable') },
                                { value: 'durable', label: t('inventory.tracking_durable') },
                                { value: 'asset', label: t('inventory.tracking_asset') },
                            ]}
                            selected={[create.data.tracking_mode ?? 'consumable']}
                            onChange={(v) => create.setData('tracking_mode', v[0] ?? 'consumable')}
                        />
                        {offEnabled ? (
                            <Button type="button" variant="outline" className="min-h-11" disabled={offBusy} onClick={() => void lookupOff()}>
                                {t('inventory.off_lookup')}
                            </Button>
                        ) : null}
                        {offResult?.kind === 'not_found' ? <p className="text-sm">{t('inventory.off_not_found')}</p> : null}
                        {offResult?.kind === 'unavailable' ? <p className="text-sm">{t('inventory.off_unavailable')}</p> : null}
                        {offResult?.kind === 'local' ? <p className="text-sm">{t('inventory.off_local_owned')}</p> : null}
                        {offResult?.kind === 'suggestion' ? (
                            <div className="border-border flex flex-col gap-2 rounded-lg border p-3">
                                <p className="text-primary text-sm font-medium">{t('inventory.off_suggestion')}</p>
                                <p className="text-muted-foreground text-xs">{t('inventory.off_attribution')}</p>
                                {create.data.package_quantity ? null : (
                                    <p className="text-muted-foreground text-xs">{t('inventory.off_package_unresolved')}</p>
                                )}
                                <Label>{t('inventory.brand_label')}</Label>
                                <Input
                                    value={create.data.brand}
                                    onChange={(e) => create.setData('brand', e.target.value)}
                                    className="text-base md:text-sm"
                                />
                                <Label>{t('inventory.description_label')}</Label>
                                <Input
                                    value={create.data.description}
                                    onChange={(e) => create.setData('description', e.target.value)}
                                    className="text-base md:text-sm"
                                />
                                <Label>{t('inventory.category_label')}</Label>
                                <Input
                                    value={create.data.category}
                                    onChange={(e) => create.setData('category', e.target.value)}
                                    className="text-base md:text-sm"
                                />
                                <Label>{t('inventory.package_name')}</Label>
                                <div className="flex gap-2">
                                    <Input
                                        value={create.data.package_quantity}
                                        onChange={(e) => create.setData('package_quantity', e.target.value)}
                                        inputMode="decimal"
                                        className="text-base md:text-sm"
                                    />
                                    <Input
                                        value={create.data.package_unit}
                                        onChange={(e) => create.setData('package_unit', e.target.value)}
                                        className="text-base md:text-sm"
                                    />
                                </div>
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={create.data.confirm_package}
                                        onChange={(e) => create.setData('confirm_package', e.target.checked)}
                                    />
                                    {t('inventory.off_confirm_package')}
                                </label>
                                <label className="flex items-center gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={create.data.accept_off}
                                        onChange={(e) => {
                                            create.setData('accept_off', e.target.checked);
                                            if (!e.target.checked) {
                                                create.setData('accept_image', false);
                                            }
                                        }}
                                    />
                                    {t('inventory.off_accept_suggestion')}
                                </label>
                                {offImagesEnabled && offResult.hasImage ? (
                                    <label className="flex items-center gap-2 text-sm">
                                        <input
                                            type="checkbox"
                                            checked={create.data.accept_image}
                                            disabled={!create.data.accept_off}
                                            onChange={(e) => create.setData('accept_image', e.target.checked)}
                                        />
                                        {t('inventory.off_accept_image')}
                                    </label>
                                ) : null}
                            </div>
                        ) : null}
                        <form
                            className="flex flex-col gap-2"
                            onSubmit={(e) => {
                                e.preventDefault();
                                create.post('/m/inventory/scan/create');
                            }}
                        >
                            <Label>{t('inventory.name_label')}</Label>
                            <Input
                                value={create.data.name}
                                onChange={(e) => create.setData('name', e.target.value)}
                                className="text-base md:text-sm"
                            />
                            <label className="flex items-center gap-2 text-sm">
                                <input type="checkbox" checked={create.data.confirm} onChange={(e) => create.setData('confirm', e.target.checked)} />
                                {t('inventory.scan_confirm_create')}
                            </label>
                            <InputError message={create.errors.name || create.errors.barcode || create.errors.confirm} />
                            <Button type="submit" disabled={create.processing || !create.data.confirm}>
                                {t('inventory.scan_create_product')}
                            </Button>
                        </form>
                        <form
                            className="flex flex-col gap-2"
                            onSubmit={(e) => {
                                e.preventDefault();
                                assign.transform((data) => ({
                                    ...data,
                                    product_id: Number(data.product_id),
                                    package_id: data.package_id ? Number(data.package_id) : null,
                                }));
                                assign.post('/m/inventory/scan/assign');
                            }}
                        >
                            <Picker
                                options={products.map((p) => ({ value: String(p.id), label: p.brand ? `${p.name} · ${p.brand}` : p.name }))}
                                selected={[assign.data.product_id]}
                                onChange={(v) => assign.setData('product_id', v[0] ?? '')}
                            />
                            {(products.find((p) => String(p.id) === assign.data.product_id)?.packages.length ?? 0) > 0 ? (
                                <Picker
                                    options={[
                                        { value: '', label: t('inventory.scan_package_product') },
                                        ...(products.find((p) => String(p.id) === assign.data.product_id)?.packages ?? []).map((pack) => ({
                                            value: String(pack.id),
                                            label: pack.name,
                                        })),
                                    ]}
                                    selected={[assign.data.package_id]}
                                    onChange={(v) => assign.setData('package_id', v[0] ?? '')}
                                />
                            ) : null}
                            <Input
                                value={assign.data.package_name}
                                onChange={(e) => assign.setData('package_name', e.target.value)}
                                placeholder={t('inventory.package_name')}
                                className="text-base md:text-sm"
                            />
                            <Input
                                value={assign.data.package_stock}
                                onChange={(e) => assign.setData('package_stock', e.target.value)}
                                inputMode="decimal"
                                className="text-base md:text-sm"
                            />
                            <label className="flex items-center gap-2 text-sm">
                                <input type="checkbox" checked={assign.data.confirm} onChange={(e) => assign.setData('confirm', e.target.checked)} />
                                {t('inventory.scan_confirm_assign')}
                            </label>
                            <InputError message={assign.errors.barcode || assign.errors.product_id || assign.errors.confirm} />
                            <Button type="submit" variant="outline" disabled={assign.processing || !assign.data.confirm || !assign.data.product_id}>
                                {t('inventory.scan_assign_product')}
                            </Button>
                        </form>
                        <Button type="button" variant="ghost" onClick={again}>
                            {t('inventory.scan_again')}
                        </Button>
                    </section>
                ) : null}
                {result?.kind === 'location' ? <LocationResult result={result} intent={intent} onUse={applyLocation} onAgain={again} /> : null}
                {result?.kind === 'warehouse' ? <WarehouseResult result={result} intent={intent} onUse={applyLocation} onAgain={again} /> : null}
                {result?.kind === 'missing' ? (
                    <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                        <p className="text-sm">{String(result.message ?? t('inventory.scan_unknown_qr'))}</p>
                        <Button type="button" onClick={again}>
                            {t('inventory.scan_again')}
                        </Button>
                    </section>
                ) : null}
            </div>
        </AppLayout>
    );
}

function KnownProduct({ result, intent, returnTo, onAgain }: { result: Result; intent?: string | null; returnTo: string; onAgain: () => void }) {
    const t = useT();
    const product = result.product as {
        id: number;
        publicId: string;
        name: string;
        brand: string | null;
        photoUrl: string | null;
        archived: boolean;
        unit: string | null;
        href: string;
        legacyItemId?: number | null;
    };
    const pack = result.package as { id: number; name: string; stockQuantity: string } | null;
    const stock = result.stock as
        | { onHand: string | null; balances: { location: string | null; quantity: string; expiresOn: string | null; expired: boolean }[] }
        | undefined;
    const go = (action: string) => {
        writeScanDraft({
            returnTo,
            intent: action,
            productPublicId: product.publicId,
            productId: product.id,
            productName: product.name,
            packageId: pack?.id ?? null,
            packageQuantity: pack?.stockQuantity ?? null,
            shoppingProductId: action === 'shopping' ? product.id : undefined,
        });
        if (action === 'shopping') {
            router.visit(intent === 'shopping' ? safeAppPath(returnTo, '/m/shopping') : '/m/shopping');
            return;
        }
        router.visit(product.href);
    };

    return (
        <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
            <div className="flex items-start gap-3">
                {product.photoUrl ? <img src={product.photoUrl} alt="" className="size-14 rounded-xl object-cover" /> : null}
                <div className="min-w-0">
                    <h2 className="text-primary truncate text-lg font-medium">{product.name}</h2>
                    {product.brand ? <p className="text-muted-foreground truncate text-sm">{product.brand}</p> : null}
                    {product.archived ? <p className="text-destructive text-sm">{t('inventory.scan_archived_product')}</p> : null}
                </div>
            </div>
            {pack ? (
                <p className="text-sm">
                    {t('inventory.scan_package')}: {pack.name} · {trimQty(pack.stockQuantity)}{' '}
                    {product.unit ? unitLabel(t, String(product.unit)) : ''}
                </p>
            ) : null}
            {(result.product as { trackingMode?: string }).trackingMode === 'asset' ? (
                <p className="text-muted-foreground text-sm">{t('inventory.asset_registration_required')}</p>
            ) : null}
            {stock ? (
                <p className="text-sm">
                    {t('inventory.current')}:{' '}
                    {stock.onHand == null
                        ? t('inventory.qty_unknown')
                        : `${qtyLabel(stock.onHand, t('inventory.qty_unknown'))}${product.unit ? ` ${unitLabel(t, String(product.unit))}` : ''}`}
                </p>
            ) : null}
            {stock?.balances?.length ? (
                <ul className="text-muted-foreground flex flex-col gap-1 text-xs">
                    {stock.balances.map((b, i) => (
                        <li key={i} className="truncate">
                            {b.location ?? '—'} · {trimQty(b.quantity)}
                            {product.unit ? ` ${unitLabel(t, String(product.unit))}` : ''}
                            {b.expiresOn ? ` · ${invDate(b.expiresOn)}` : ''}
                            {b.expired ? ` · ${t('inventory.state_expired')}` : ''}
                        </li>
                    ))}
                </ul>
            ) : null}
            <div className="flex flex-wrap gap-2">
                {!product.archived ? (
                    <>
                        <Button
                            type="button"
                            className="min-h-11"
                            onClick={() =>
                                (result.product as { trackingMode?: string }).trackingMode === 'asset'
                                    ? router.visit(`/m/inventory/receive`)
                                    : go('receive')
                            }
                        >
                            {(result.product as { trackingMode?: string }).trackingMode === 'asset'
                                ? t('inventory.register_asset')
                                : t('inventory.receive_stock')}
                        </Button>
                        <Button type="button" variant="outline" className="min-h-11" onClick={() => go('consume')}>
                            {t('inventory.consume_stock')}
                        </Button>
                        <Button type="button" variant="outline" className="min-h-11" onClick={() => go('transfer')}>
                            {t('inventory.transfer_stock')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            className="min-h-11"
                            onClick={() => go(intent === 'shopping' ? 'shopping' : 'shopping')}
                        >
                            {t('inventory.add_to_shopping')}
                        </Button>
                    </>
                ) : null}
                <Button type="button" variant="outline" className="min-h-11" onClick={() => router.visit(product.href)}>
                    {t('inventory.scan_view_product')}
                </Button>
                <Button type="button" variant="ghost" className="min-h-11" onClick={onAgain}>
                    {t('inventory.scan_again')}
                </Button>
            </div>
        </section>
    );
}

function KnownAsset({ result, intent, returnTo, onAgain }: { result: Result; intent?: string | null; returnTo: string; onAgain: () => void }) {
    const t = useT();
    const asset = result.asset as {
        id: string;
        internalId?: number;
        name: string | null;
        product: string | null;
        status: string;
        presentationStatus?: string | null;
        possessed?: boolean;
        location?: string | null;
        warehouse?: string | null;
        warrantyStatus?: string;
    };
    const historical = Boolean(result.historical) || asset.possessed === false;
    const startTransfer = () => {
        writeScanDraft({
            returnTo,
            intent: 'asset-transfer',
            assetPublicId: asset.id,
            assetInternalId: asset.internalId,
            assetName: asset.name || asset.product || '',
        });
        router.visit(`/m/inventory/scan?intent=asset-transfer&return=${encodeURIComponent(`/m/inventory/assets/${asset.id}`)}`);
    };

    return (
        <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
            <h2 className="text-primary truncate text-lg font-medium">{asset.name || asset.product}</h2>
            <p className="text-muted-foreground truncate text-sm">
                {[asset.product, assetStatusLabel(t, asset), asset.warehouse, asset.location].filter(Boolean).join(' · ')}
            </p>
            {historical ? (
                <p className="text-sm">{t('inventory.asset_historical_status', { status: assetStatusLabel(t, asset) })}</p>
            ) : null}
            {asset.warrantyStatus ? <p className="text-muted-foreground text-xs">{t(`inventory.warranty_status_${asset.warrantyStatus}`)}</p> : null}
            <div className="flex flex-wrap gap-2">
                <Button type="button" className="min-h-11" onClick={() => router.visit(`/m/inventory/assets/${asset.id}`)}>
                    {t('inventory.asset_details')}
                </Button>
                {asset.location ? (
                    <Button
                        type="button"
                        variant="outline"
                        className="min-h-11"
                        onClick={() => router.visit(String(result.locationHref || `/m/inventory/assets/${asset.id}`))}
                    >
                        {t('inventory.scan_view_location')}
                    </Button>
                ) : null}
                {!historical && result.canTransfer ? (
                    <Button type="button" variant="outline" className="min-h-11" onClick={startTransfer}>
                        {t('inventory.transfer_assets')}
                    </Button>
                ) : null}
                <Button type="button" variant="outline" className="min-h-11" onClick={() => router.visit(`/m/inventory/assets/${asset.id}#warranty`)}>
                    {t('inventory.warranties_title')}
                </Button>
                <Button type="button" variant="outline" className="min-h-11" onClick={() => router.visit(`/m/inventory/assets/${asset.id}#service`)}>
                    {t('inventory.maintenance_title')}
                </Button>
                <Button type="button" variant="outline" className="min-h-11" onClick={() => router.visit(`/m/inventory/assets/${asset.id}#files`)}>
                    {t('inventory.asset_section_files')}
                </Button>
                <Button type="button" variant="ghost" className="min-h-11" onClick={onAgain}>
                    {t('inventory.scan_again')}
                </Button>
            </div>
            {intent === 'asset-transfer' ? <p className="text-muted-foreground text-xs">{t('inventory.scan_transfer_destination')}</p> : null}
        </section>
    );
}

function LocationResult({
    result,
    intent,
    onUse,
    onAgain,
}: {
    result: Result;
    intent?: string | null;
    onUse: (id: number, archived: boolean, label?: string) => void;
    onAgain: () => void;
}) {
    const t = useT();
    const location = result.location as {
        id: number;
        key?: string;
        name: string;
        isDefault?: boolean;
        parentName?: string | null;
        archived: boolean;
        href: string;
        depth?: number;
    };
    const stock = (result.stock as { product: string; quantity: string; unit: string | null; expiresOn: string | null }[]) ?? [];
    return (
        <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
            <h2 className="text-primary text-lg font-medium">{scanLocationLabel(t, location)}</h2>
            {location.parentName ? <p className="text-muted-foreground text-sm">{location.parentName}</p> : null}
            {Array.isArray((location as { breadcrumb?: { locations?: { name: string }[] } }).breadcrumb?.locations) ? (
                <p className="text-muted-foreground truncate text-xs">
                    {locationCrumb(
                        t,
                        {
                            key: (location as { key?: string }).key ?? '',
                            name: location.name,
                            icon: '',
                            isDefault: Boolean((location as { isDefault?: boolean }).isDefault),
                            breadcrumb: {
                                warehouse: (location as { warehouse?: InvLocation['breadcrumb'] extends { warehouse?: infer W } ? W : never })
                                    .warehouse,
                                locations: (location as { breadcrumb?: InvLocation['breadcrumb'] }).breadcrumb?.locations,
                            },
                        },
                        {},
                    )}
                </p>
            ) : null}
            {location.archived ? <p className="text-destructive text-sm">{t('inventory.scan_archived_location')}</p> : null}
            {stock.map((row, i) => (
                <p key={i} className="truncate text-sm">
                    {row.product} · {trimQty(row.quantity)} {row.unit ? unitLabel(t, row.unit) : ''}
                    {row.expiresOn ? ` · ${invDate(row.expiresOn)}` : ''}
                </p>
            ))}
            {result.stockHasMore ? <p className="text-muted-foreground text-sm">{t('inventory.scan_more_on_page')}</p> : null}
            {intent && intent !== 'lookup' && intent !== 'shopping' && !location.archived ? (
                <Button
                    type="button"
                    className="min-h-11"
                    onClick={() =>
                        onUse(
                            location.id,
                            location.archived,
                            locationCrumb(
                                t,
                                {
                                    key: (location as { key?: string }).key ?? '',
                                    name: location.name,
                                    icon: '',
                                    isDefault: Boolean((location as { isDefault?: boolean }).isDefault),
                                    breadcrumb: {
                                        warehouse: (location as { warehouse?: { key?: string | null; name?: string } }).warehouse,
                                        locations: (location as { breadcrumb?: { locations?: { key?: string; name: string }[] } }).breadcrumb
                                            ?.locations,
                                    },
                                },
                                {},
                            ) || location.name,
                        )
                    }
                >
                    {t('inventory.scan_use_location')}
                </Button>
            ) : null}
            <Button type="button" variant="outline" className="min-h-11" onClick={() => router.visit(location.href)}>
                {t('inventory.scan_open_location')}
            </Button>
            <Button type="button" variant="ghost" onClick={onAgain}>
                {t('inventory.scan_again')}
            </Button>
        </section>
    );
}

function scanLocationLabel(t: TFn, location: { key?: string; name: string; isDefault?: boolean }): string {
    if (!location.key) return location.name;
    return locLabel(t, location.key, {
        [location.key]: { key: location.key, name: location.name, icon: '', isDefault: Boolean(location.isDefault) },
    });
}

function WarehouseResult({
    result,
    intent,
    onUse,
    onAgain,
}: {
    result: Result;
    intent?: string | null;
    onUse: (id: number, archived: boolean, label?: string) => void;
    onAgain: () => void;
}) {
    const t = useT();
    const warehouse = result.warehouse as { name: string; key?: string | null; href: string; archived?: boolean };
    const locations =
        (result.locations as {
            id: number;
            key?: string;
            name: string;
            isDefault?: boolean;
            archived: boolean;
            breadcrumb?: InvLocation['breadcrumb'];
        }[]) ?? [];
    const needsLocation = Boolean(intent && intent !== 'lookup' && intent !== 'shopping');
    return (
        <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
            <h2 className="text-primary text-lg font-medium">{warehouseLabel(t, warehouse)}</h2>
            <p className="text-muted-foreground text-sm">{t('inventory.scan_warehouse_pick_location')}</p>
            {result.locationsHasMore ? <p className="text-muted-foreground text-sm">{t('inventory.scan_more_on_page')}</p> : null}
            {needsLocation
                ? locations.map((location) => (
                      <Button
                          key={location.id}
                          type="button"
                          variant="outline"
                          className="min-h-11 justify-start"
                          onClick={() =>
                              onUse(
                                  location.id,
                                  location.archived,
                                  locationCrumb(
                                      t,
                                      {
                                          key: location.key ?? '',
                                          name: location.name,
                                          icon: '',
                                          isDefault: Boolean(location.isDefault),
                                          breadcrumb: location.breadcrumb,
                                      },
                                      {},
                                  ) || scanLocationLabel(t, location),
                              )
                          }
                      >
                          {locationCrumb(
                              t,
                              {
                                  key: location.key ?? '',
                                  name: location.name,
                                  icon: '',
                                  isDefault: Boolean(location.isDefault),
                                  breadcrumb: location.breadcrumb,
                              },
                              {},
                          ) || scanLocationLabel(t, location)}
                      </Button>
                  ))
                : null}
            <Button type="button" variant="outline" className="min-h-11" onClick={() => router.visit(warehouse.href)}>
                {t('inventory.scan_open_warehouse')}
            </Button>
            <Button type="button" variant="ghost" onClick={onAgain}>
                {t('inventory.scan_again')}
            </Button>
        </section>
    );
}
