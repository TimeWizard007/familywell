import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Camera, MapPin, Package, Tag } from 'lucide-react';
import { FormEventHandler, useEffect, useRef, useState } from 'react';

import { ConfirmDialog } from '@/components/confirm-dialog';
import { InventoryLoadMore, type InventoryPageMeta } from '@/components/inventory-load-more';
import { ScanLink } from '@/components/scan-link';

import InputError from '@/components/input-error';
import { LocaleDateHint } from '@/components/locale-date-hint';
import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { compressImage, makeThumbnail } from '@/lib/compress-image';
import { trimQty } from '@/lib/exact-qty';
import { useT } from '@/lib/i18n';
import {
    assetStatusLabel,
    byKey,
    catLabel,
    invDate,
    locLabel,
    locationCrumb,
    qtyWithUnit,
    signedQtyWithUnit,
    unitOptionLabel,
    type InvCategory,
    type InvLocation,
} from '@/lib/inventory';
import { useInventoryRealtime } from '@/lib/inventory-realtime';
import { backClick } from '@/lib/nav-origin';
import { clearScanDraft, readScanDraft } from '@/lib/scan-draft';
import type { BreadcrumbItem } from '@/types';

type Unit = { id: number; key: string; name: string; kind: string; scale: number };
type Loc = {
    key: string;
    name: string;
    publicId?: string | null;
    id?: number;
    breadcrumb?: { warehouse?: { name?: string } | null; locations?: { name: string }[] };
};
type Product = {
    id: string;
    name: string;
    brand: string | null;
    description: string | null;
    notes: string | null;
    category: string | null;
    stockUnit: Unit | null;
    purchaseUnit: Unit | null;
    purchaseToStock: string | null;
    defaultLocationId: number | null;
    defaultPackageId: number | null;
    minQuantity: string | null;
    targetQuantity: string | null;
    shop: string | null;
    quantity: string | null;
    archived: boolean;
    photoUrl: string | null;
    legacyItemId?: number | null;
    trackingMode?: 'consumable' | 'durable' | 'asset';
    model?: string | null;
    offAttribution?: string | null;
    offSourceUrl?: string | null;
    imageAttribution?: string | null;
    packages: { id: number; name: string; purchaseUnit: string | null; stockQuantity: string; locked: boolean }[];
    barcodes: { id: number; code: string; format: string; gtin14: string | null; packageId: number | null }[];
};

type StockBalance = {
    id: number;
    locationId: number;
    location: string | null;
    locationKey?: string | null;
    batchId: number;
    kind: string | null;
    expiresOn: string | null;
    receivedOn: string | null;
    lotCode: string | null;
    quantity: string;
    expired: boolean;
};
type Stock = {
    stockState: string;
    onHand: string | null;
    usable: string | null;
    expired: string;
    balances: StockBalance[];
};
type Movement = {
    id: number;
    type: string;
    note: string | null;
    user: string | null;
    at: string | null;
    canReverse: boolean;
    lines: { delta: string; batchId: number; locationId: number }[];
};
type AssetRow = {
    id: string;
    name: string | null;
    product: string | null;
    serialNumber: string | null;
    status: string;
    presentationStatus?: string | null;
    location: string | null;
    locationKey?: string | null;
    warehouse?: string | null;
    possessed?: boolean;
    warrantyStatus?: string;
    plans?: { completed: boolean; dueOn: string | null }[];
};
type Props = {
    product: Product;
    stock: Stock;
    assets?: AssetRow[];
    assetPage?: InventoryPageMeta;
    assetCounts?: { possessed: number; expiring: number; upcoming: number };
    movements: Movement[];
    movementPage?: InventoryPageMeta;
    familyId?: number;
    units: Unit[];
    categories: InvCategory[];
    locations: (Loc & InvLocation & { id?: number })[];
    canManage?: boolean;
    status?: string | null;
};

export default function InventoryProductPage({
    product,
    stock,
    assets = [],
    assetPage,
    assetCounts,
    movements,
    movementPage,
    familyId,
    units,
    categories,
    locations,
    canManage = false,
    status = null,
}: Props) {
    const t = useT();
    const pageErrors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const catMap = byKey(categories);
    const locMap = byKey(locations);
    const [categoryError, setCategoryError] = useState<string | null>(null);
    const [confirm, setConfirm] = useState<'archive' | 'restore' | 'delete' | 'reverse' | null>(null);
    const [pending, setPending] = useState(false);
    const [reverseId, setReverseId] = useState<number | null>(null);
    const [actionError, setActionError] = useState<string | null>(null);
    useInventoryRealtime(familyId);
    const file = useRef<HTMLInputElement>(null);
    const form = useForm({
        name: product.name,
        brand: product.brand ?? '',
        description: product.description ?? '',
        notes: product.notes ?? '',
        category: product.category ?? '',
        stock_unit: product.stockUnit?.key ?? 'pieces',
        purchase_unit: product.purchaseUnit?.key ?? product.stockUnit?.key ?? 'pieces',
        purchase_to_stock: trimQty(product.purchaseToStock) || '1',
        default_location_id: product.defaultLocationId ? String(product.defaultLocationId) : '',
        min_quantity: trimQty(product.minQuantity) || '0',
        target_quantity: trimQty(product.targetQuantity),
        shop: product.shop ?? '',
        tracking_mode: product.trackingMode ?? 'consumable',
        model: product.model ?? '',
    });
    const pack = useForm({ name: '', purchase_unit: product.purchaseUnit?.key ?? product.stockUnit?.key ?? 'pieces', stock_quantity: '1' });
    const barcode = useForm({ barcode: '', format: '', package_id: '' });
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.products_title'), href: '/m/inventory/products' },
        { title: product.name, href: `/m/inventory/products/${product.id}` },
    ];

    const save: FormEventHandler = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            default_location_id: data.default_location_id ? Number(data.default_location_id) : null,
            target_quantity: data.target_quantity || null,
            category_contract: 'canonical',
        }));
        form.patch(route('inventory.products.update', product.id));
    };

    const upload = async (f: File) => {
        const photo = await compressImage(f, 1_200_000);
        const thumb = await makeThumbnail(f, 640);
        router.post(
            route('inventory.products.photo.upload', product.id),
            { photo, photo_thumb: thumb ?? undefined },
            { forceFormData: true, preserveScroll: true },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={product.name} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4">
                <Link onClick={backClick} href="/m/inventory/products" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.products_title')}
                </Link>

                <header className="flex items-start gap-3">
                    {product.photoUrl ? (
                        <img src={product.photoUrl} alt="" className="size-16 shrink-0 rounded-xl object-cover" />
                    ) : (
                        <button
                            type="button"
                            onClick={() => file.current?.click()}
                            className="border-border text-muted-foreground flex size-16 shrink-0 items-center justify-center rounded-xl border border-dashed"
                        >
                            <Camera className="size-5" />
                        </button>
                    )}
                    <div className="min-w-0">
                        <h1 className="font-heading text-primary truncate text-2xl">{product.name}</h1>
                        <p className="text-muted-foreground text-sm">
                            {t('inventory.current')}:{' '}
                            {stock.onHand == null ? t('inventory.qty_unknown') : qtyWithUnit(t, stock.onHand, product.stockUnit?.key)}
                        </p>
                    </div>
                </header>
                {product.offAttribution ? (
                    <p className="text-muted-foreground text-xs">
                        {t('inventory.off_product_attribution')}
                        {product.offSourceUrl ? (
                            <>
                                {' '}
                                <a href={product.offSourceUrl} className="underline" rel="noreferrer" target="_blank">
                                    {product.offAttribution}
                                </a>
                            </>
                        ) : null}
                        {product.imageAttribution ? ` · ${product.imageAttribution}` : ''}
                    </p>
                ) : null}
                <input
                    ref={file}
                    type="file"
                    accept="image/*"
                    className="hidden"
                    onChange={(e) => e.target.files?.[0] && void upload(e.target.files[0])}
                />

                <div className="flex flex-wrap gap-2">
                    <Button type="button" variant="outline" onClick={() => document.getElementById('product-edit')?.scrollIntoView({ behavior: 'smooth', block: 'start' })}>
                        {t('inventory.edit')}
                    </Button>
                    {product.archived ? (
                        <Button type="button" variant="outline" onClick={() => setConfirm('restore')}>
                            {t('inventory.restore_product')}
                        </Button>
                    ) : (
                        <Button type="button" variant="outline" onClick={() => setConfirm('archive')}>
                            {t('inventory.archive_product')}
                        </Button>
                    )}
                    {product.legacyItemId ? (
                        <Button type="button" variant="outline" onClick={() => setConfirm('delete')}>
                            {t('inventory.delete_item')}
                        </Button>
                    ) : null}
                    <ScanLink intent="lookup" returnTo={`/m/inventory/products/${product.id}`} label={t('inventory.scan_action')} />
                    <Link
                        href="/m/inventory/labels"
                        className="border-border text-primary hover:bg-surface inline-flex min-h-9 items-center rounded-lg border px-3 text-sm"
                    >
                        {t('inventory.labels_title')}
                    </Link>
                </div>

                {product.trackingMode === 'asset' ? (
                    <section className="bg-surface-card flex flex-col gap-2 rounded-xl border p-4">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="text-primary text-sm font-medium">{t('inventory.assets_title')}</h2>
                            <Button type="button" variant="outline" asChild>
                                <Link href={`/m/inventory/assets/register?product=${product.id}`}>{t('inventory.register_asset')}</Link>
                            </Button>
                        </div>
                        <p className="text-muted-foreground text-xs">{t('inventory.asset_stock_restricted')}</p>
                        <p className="text-muted-foreground text-xs">
                            {t('inventory.possessed_assets')}:{' '}
                            {assetCounts?.possessed ??
                                assets.filter((a) => a.possessed !== false && !['sold', 'disposed', 'lost'].includes(a.status)).length}
                            {' · '}
                            {t('inventory.warranty_status_expiring')}:{' '}
                            {assetCounts?.expiring ?? assets.filter((a) => a.warrantyStatus === 'expiring').length}
                            {' · '}
                            {t('inventory.upcoming_maintenance')}:{' '}
                            {assetCounts?.upcoming ?? assets.filter((a) => (a.plans ?? []).some((p) => !p.completed)).length}
                        </p>
                        {assets.length === 0 ? <p className="text-muted-foreground text-sm">{t('inventory.no_assets')}</p> : null}
                        {assets.map((asset) => (
                            <Link key={asset.id} href={`/m/inventory/assets/${asset.id}`} className="rounded-lg border px-3 py-2">
                                <span className="text-primary block truncate text-sm font-medium">{asset.name || asset.product}</span>
                                <span className="text-muted-foreground block truncate text-xs">
                                    {[
                                        asset.serialNumber,
                                        assetStatusLabel(t, asset),
                                        asset.locationKey ? locLabel(t, asset.locationKey, locMap) : asset.location,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                            </Link>
                        ))}
                        <InventoryLoadMore
                            page={assetPage}
                            href={`/m/inventory/products/${product.id}`}
                            query={{ page: movementPage?.page }}
                            pageParam="asset_page"
                        />
                    </section>
                ) : (
                    <StockPanel product={product} stock={stock} locations={locations} />
                )}

                <form id="product-edit" onSubmit={save} className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                    <Field label={t('inventory.name_label')} error={form.errors.name}>
                        <Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} className="text-base md:text-sm" />
                    </Field>
                    <Field label={t('inventory.brand_label')} error={form.errors.brand}>
                        <Input value={form.data.brand} onChange={(e) => form.setData('brand', e.target.value)} className="text-base md:text-sm" />
                    </Field>
                    <Field label={t('inventory.model_label')} error={form.errors.model}>
                        <Input value={form.data.model} onChange={(e) => form.setData('model', e.target.value)} className="text-base md:text-sm" />
                    </Field>
                    <Field label={t('inventory.tracking_mode')} error={form.errors.tracking_mode}>
                        <Picker
                            searchable={false}
                            fallbackIcon={Package}
                            options={[
                                { value: 'consumable', label: t('inventory.tracking_consumable') },
                                { value: 'durable', label: t('inventory.tracking_durable') },
                                { value: 'asset', label: t('inventory.tracking_asset') },
                            ]}
                            selected={[form.data.tracking_mode]}
                            onChange={(v) => form.setData('tracking_mode', (v[0] as typeof form.data.tracking_mode) ?? 'consumable')}
                        />
                    </Field>
                    <Field label={t('inventory.description_label')} error={form.errors.description}>
                        <Input
                            value={form.data.description}
                            onChange={(e) => form.setData('description', e.target.value)}
                            className="text-base md:text-sm"
                        />
                    </Field>
                    <Field label={t('inventory.category_label')} error={form.errors.category || categoryError || undefined}>
                        <Picker
                            searchable
                            fallbackIcon={Tag}
                            options={[
                                { value: '', label: t('inventory.no_category') },
                                ...categories.map((c) => ({ value: c.key, label: catLabel(t, c.key, catMap) })),
                            ]}
                            selected={[form.data.category]}
                            onChange={(v) => form.setData('category', v[0] ?? '')}
                            createActionLabel={canManage ? t('inventory.add_category') : undefined}
                            onCreate={
                                canManage
                                    ? (name) =>
                                          new Promise<string | null>((resolve) => {
                                              setCategoryError(null);
                                              router.post(
                                                  route('inventory.categories.store'),
                                                  { name },
                                                  {
                                                      preserveScroll: true,
                                                      preserveState: true,
                                                      onSuccess: (page) => {
                                                          const next = ((page.props as { categories?: InvCategory[] }).categories ??
                                                              []) as InvCategory[];
                                                          const match =
                                                              next.find((c) => c.name === name) ??
                                                              next.find((c) => catLabel(t, c.key, byKey(next)) === name);
                                                          resolve(match?.key ?? null);
                                                      },
                                                      onError: (errors) => {
                                                          setCategoryError(
                                                              typeof errors.name === 'string' ? errors.name : t('inventory.add_category'),
                                                          );
                                                          resolve(null);
                                                      },
                                                  },
                                              );
                                          })
                                    : undefined
                            }
                        />
                    </Field>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <Field label={t('inventory.stock_unit_label')} error={form.errors.stock_unit}>
                            <Picker
                                searchable={false}
                                fallbackIcon={Package}
                                options={units.map((u) => ({ value: u.key, label: unitOptionLabel(t, u) }))}
                                selected={[form.data.stock_unit]}
                                onChange={(v) => form.setData('stock_unit', v[0] ?? 'pieces')}
                            />
                        </Field>
                        <Field label={t('inventory.purchase_unit_label')} error={form.errors.purchase_unit}>
                            <Picker
                                searchable={false}
                                fallbackIcon={Package}
                                options={units.map((u) => ({ value: u.key, label: unitOptionLabel(t, u) }))}
                                selected={[form.data.purchase_unit]}
                                onChange={(v) => form.setData('purchase_unit', v[0] ?? 'pieces')}
                            />
                        </Field>
                    </div>
                    <Field label={t('inventory.purchase_to_stock_label')} error={form.errors.purchase_to_stock}>
                        <Input
                            value={form.data.purchase_to_stock}
                            onChange={(e) => form.setData('purchase_to_stock', e.target.value)}
                            inputMode="decimal"
                            className="text-base md:text-sm"
                        />
                    </Field>
                    <Field label={t('inventory.location_label')} error={form.errors.default_location_id}>
                        <Picker
                            fallbackIcon={MapPin}
                            options={[
                                { value: '', label: t('inventory.no_location') },
                                ...locations.map((l) => ({
                                    value: String((l as { id?: number }).id ?? ''),
                                    label: locationCrumb(t, l, locMap),
                                })),
                            ]}
                            selected={[form.data.default_location_id]}
                            onChange={(v) => form.setData('default_location_id', v[0] ?? '')}
                            onCreate={
                                canManage
                                    ? (name) => {
                                          router.post(route('inventory.locations.store'), { name }, { preserveScroll: true });
                                      }
                                    : undefined
                            }
                        />
                    </Field>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <Field label={t('inventory.min_quantity_label')} error={form.errors.min_quantity}>
                            <Input
                                value={form.data.min_quantity}
                                onChange={(e) => form.setData('min_quantity', e.target.value)}
                                inputMode="decimal"
                                className="text-base md:text-sm"
                            />
                        </Field>
                        <Field label={t('inventory.target_quantity_label')} error={form.errors.target_quantity}>
                            <Input
                                value={form.data.target_quantity}
                                onChange={(e) => form.setData('target_quantity', e.target.value)}
                                inputMode="decimal"
                                className="text-base md:text-sm"
                            />
                        </Field>
                    </div>
                    <Field label={t('inventory.notes_label')} error={form.errors.notes}>
                        <Input value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} className="text-base md:text-sm" />
                    </Field>
                    <Button type="submit" disabled={form.processing}>
                        {t('inventory.save')}
                    </Button>
                </form>

                <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                    <h2 className="text-primary text-sm font-medium">{t('inventory.packages_title')}</h2>
                    {product.packages.map((p) => (
                        <div key={p.id} className="flex items-center justify-between gap-2 text-sm">
                            <span className="min-w-0 truncate">
                                {p.name} · {qtyWithUnit(t, p.stockQuantity, product.stockUnit?.key)}
                                {product.defaultPackageId === p.id ? ` · ${t('inventory.default_package')}` : ''}
                            </span>
                            {!p.locked ? (
                                <button
                                    type="button"
                                    className="text-muted-foreground text-xs"
                                    onClick={() => router.delete(route('inventory.products.packages.destroy', [product.id, p.id]))}
                                >
                                    {t('inventory.remove')}
                                </button>
                            ) : null}
                        </div>
                    ))}
                    <form
                        className="flex flex-col gap-2 sm:flex-row"
                        onSubmit={(e) => {
                            e.preventDefault();
                            pack.post(route('inventory.products.packages.store', product.id), {
                                preserveScroll: true,
                                onSuccess: () => pack.reset(),
                            });
                        }}
                    >
                        <Input
                            value={pack.data.name}
                            onChange={(e) => pack.setData('name', e.target.value)}
                            placeholder={t('inventory.package_name')}
                            className="text-base md:text-sm"
                        />
                        <Input
                            value={pack.data.stock_quantity}
                            onChange={(e) => pack.setData('stock_quantity', e.target.value)}
                            inputMode="decimal"
                            className="text-base md:text-sm"
                        />
                        <Button type="submit" variant="outline">
                            {t('inventory.add_package')}
                        </Button>
                    </form>
                    <InputError message={pack.errors.stock_quantity || pack.errors.name} />
                </section>

                <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                    <h2 className="text-primary text-sm font-medium">{t('inventory.barcodes_title')}</h2>
                    {product.barcodes.map((b) => (
                        <div key={b.id} className="flex items-center justify-between gap-2 text-sm">
                            <span className="min-w-0 truncate">
                                {b.code} · {b.format}
                                {b.packageId ? ` · ${product.packages.find((p) => p.id === b.packageId)?.name ?? ''}` : ''}
                            </span>
                            <button
                                type="button"
                                className="text-muted-foreground text-xs"
                                onClick={() => router.delete(route('inventory.products.barcodes.destroy', [product.id, b.id]))}
                            >
                                {t('inventory.remove')}
                            </button>
                        </div>
                    ))}
                    <form
                        className="flex flex-col gap-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            barcode.transform((data) => ({
                                ...data,
                                format: data.format || null,
                                package_id: data.package_id ? Number(data.package_id) : null,
                            }));
                            barcode.post(route('inventory.products.barcodes.store', product.id), {
                                preserveScroll: true,
                                onSuccess: () => barcode.reset(),
                            });
                        }}
                    >
                        <Input
                            value={barcode.data.barcode}
                            onChange={(e) => barcode.setData('barcode', e.target.value)}
                            placeholder={t('inventory.barcode_placeholder')}
                            className="text-base md:text-sm"
                        />
                        <Picker
                            searchable={false}
                            fallbackIcon={Tag}
                            options={[
                                { value: '', label: t('inventory.barcode_format_auto') },
                                { value: 'ean8', label: 'EAN-8' },
                                { value: 'ean13', label: 'EAN-13' },
                                { value: 'upca', label: 'UPC-A' },
                                { value: 'upce', label: 'UPC-E' },
                            ]}
                            selected={[barcode.data.format]}
                            onChange={(v) => barcode.setData('format', v[0] ?? '')}
                        />
                        {product.packages.length > 0 ? (
                            <Picker
                                searchable={false}
                                fallbackIcon={Package}
                                options={[
                                    { value: '', label: t('inventory.barcode_product_level') },
                                    ...product.packages.map((p) => ({ value: String(p.id), label: p.name })),
                                ]}
                                selected={[barcode.data.package_id]}
                                onChange={(v) => barcode.setData('package_id', v[0] ?? '')}
                            />
                        ) : null}
                        <Button type="submit" variant="outline">
                            {t('inventory.add_barcode')}
                        </Button>
                    </form>
                    <InputError message={barcode.errors.barcode || barcode.errors.format} />
                </section>

                <section className="bg-surface-card flex flex-col gap-2 rounded-xl border p-4">
                    <div className="flex items-center justify-between gap-2">
                        <h2 className="text-primary text-sm font-medium">{t('inventory.movement_history')}</h2>
                        <Link href="/m/inventory/movements" className="text-muted-foreground text-xs">
                            {t('inventory.view_movements')}
                        </Link>
                    </div>
                    {movements.length === 0 ? <p className="text-muted-foreground text-sm">{t('inventory.no_movements')}</p> : null}
                    <InventoryLoadMore page={movementPage} href={`/m/inventory/products/${product.id}`} query={{ asset_page: assetPage?.page }} />
                    {movements.map((m) => (
                        <div key={m.id} className="flex items-start justify-between gap-2 text-sm">
                            <span className="min-w-0 truncate">
                                {t(`inventory.movement_${m.type}`)} ·{' '}
                                {m.lines.map((l) => signedQtyWithUnit(t, l.delta, product.stockUnit?.key)).join(', ') ||
                                    signedQtyWithUnit(t, '0', product.stockUnit?.key)}
                            </span>
                            {m.canReverse ? (
                                <button
                                    type="button"
                                    className="text-muted-foreground text-xs"
                                    onClick={() => {
                                        setReverseId(m.id);
                                        setConfirm('reverse');
                                    }}
                                >
                                    {t('inventory.reverse_movement')}
                                </button>
                            ) : null}
                        </div>
                    ))}
                </section>

                {status ? (
                    <p role="status" className="text-primary text-sm">
                        {status}
                    </p>
                ) : null}

                <div className="flex flex-wrap gap-2">
                    {product.archived ? (
                        <Button type="button" variant="outline" onClick={() => setConfirm('restore')}>
                            {t('inventory.restore_product')}
                        </Button>
                    ) : (
                        <Button type="button" variant="outline" onClick={() => setConfirm('archive')}>
                            {t('inventory.archive_product')}
                        </Button>
                    )}
                    {product.legacyItemId ? (
                        <Button type="button" variant="outline" onClick={() => setConfirm('delete')}>
                            {t('inventory.delete_item')}
                        </Button>
                    ) : null}
                    <InputError message={actionError || pageErrors.product || pageErrors.movement_id} className="w-full" />
                    {product.trackingMode === 'asset' && (assetCounts?.possessed ?? 0) > 0 ? (
                        <p className="text-muted-foreground w-full text-xs">{t('inventory.product_has_assets')}</p>
                    ) : null}
                    {product.photoUrl ? (
                        <Button type="button" variant="ghost" onClick={() => file.current?.click()}>
                            {t('inventory.change_photo')}
                        </Button>
                    ) : null}
                </div>
                <ConfirmDialog
                    open={confirm !== null}
                    title={
                        confirm === 'delete'
                            ? t('inventory.delete_item')
                            : confirm === 'archive'
                              ? t('inventory.archive_product')
                              : confirm === 'restore'
                                ? t('inventory.restore_product')
                                : t('inventory.reverse_movement')
                    }
                    description={
                        confirm === 'delete'
                            ? t('inventory.delete_product_confirm')
                            : confirm === 'archive'
                              ? t('inventory.archive_product_confirm')
                              : confirm === 'restore'
                                ? t('inventory.restore_product_confirm')
                                : t('inventory.reverse_movement_confirm')
                    }
                    confirmLabel={
                        confirm === 'delete'
                            ? t('inventory.confirm_delete')
                            : confirm === 'archive'
                              ? t('inventory.archive_product')
                              : confirm === 'restore'
                                ? t('inventory.restore_product')
                                : t('inventory.reverse_movement')
                    }
                    cancelLabel={t('inventory.cancel')}
                    pending={pending}
                    destructive={confirm === 'delete'}
                    onCancel={() => {
                        if (!pending) {
                            setConfirm(null);
                            setReverseId(null);
                        }
                    }}
                    onConfirm={() => {
                        setPending(true);
                        setActionError(null);
                        const done = {
                            onFinish: () => {
                                setPending(false);
                                setConfirm(null);
                                setReverseId(null);
                            },
                            onError: (errors: Record<string, string>) => {
                                setActionError(errors.product || errors.movement_id || errors.correction || t('inventory.delete_failed'));
                            },
                        };
                        if (confirm === 'delete' && product.legacyItemId) {
                            router.delete(`${route('inventory.items.destroy', product.legacyItemId)}?return_to=products`, done);
                            return;
                        }
                        if (confirm === 'archive') {
                            router.post(route('inventory.products.archive', product.id), {}, done);
                            return;
                        }
                        if (confirm === 'restore') {
                            router.post(route('inventory.products.restore', product.id), {}, done);
                            return;
                        }
                        if (confirm === 'reverse' && reverseId) {
                            router.post(route('inventory.movements.reverse', reverseId), {}, done);
                        }
                    }}
                />
            </div>
        </AppLayout>
    );
}

function StockPanel({ product, stock, locations }: { product: Product; stock: Stock; locations: (Loc & InvLocation & { id?: number })[] }) {
    const t = useT();
    const locMap = byKey(locations);
    const [action, setAction] = useState<'receipt' | 'consume' | 'transfer' | 'waste' | 'correct' | 'reconcile'>('receipt');
    const [preview, setPreview] = useState<{
        allocation: { locationId: number; batchId: number; quantity: string; expiresOn: string | null; expired: boolean }[];
        allocationHash: string;
    } | null>(null);
    const [explicit, setExplicit] = useState(false);
    const [picked, setPicked] = useState<Record<string, string>>({});
    const form = useForm({
        quantity: '1',
        location_id: product.defaultLocationId ? String(product.defaultLocationId) : '',
        from_location_id: '',
        to_location_id: '',
        batch_id: stock.balances[0] ? String(stock.balances[0].batchId) : '',
        expires_on: '',
        lot_code: '',
        use_expired: false,
        reason: '',
        package_id: '',
        packages: '1',
        idempotency_key: '',
        allocation_hash: '',
    });
    const locOptions = locations
        .filter((l) => l.id)
        .map((l) => ({
            value: String(l.id),
            label: locationCrumb(t, l, locMap),
        }));

    useEffect(() => {
        const draft = readScanDraft();
        if (!draft || draft.productPublicId !== product.id) return;
        if (draft.intent === 'receive' || draft.intent === 'putaway') setAction('receipt');
        if (draft.intent === 'consume') setAction('consume');
        if (draft.intent === 'transfer' || draft.intent === 'transfer-from' || draft.intent === 'transfer-to') setAction('transfer');
        if (draft.packageId) form.setData('package_id', String(draft.packageId));
        if (draft.locationId && draft.intent !== 'transfer-from' && draft.intent !== 'transfer-to') {
            form.setData('location_id', String(draft.locationId));
        }
        if (draft.toLocationId) {
            form.setData('location_id', String(draft.toLocationId));
            form.setData('to_location_id', String(draft.toLocationId));
        }
        if (draft.fromLocationId) form.setData('from_location_id', String(draft.fromLocationId));
        clearScanDraft();
        // Prefill once from a scan; later edits stay local.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [product.id]);

    const xsrf = () => decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1] ?? '');

    const loadPreview = async () => {
        const batches = explicit
            ? stock.balances
                  .filter((b) => (picked[String(b.id)] ?? '') !== '' && (picked[String(b.id)] ?? '0') !== '0')
                  .map((b) => ({ batch_id: b.batchId, location_id: b.locationId, quantity: picked[String(b.id)] }))
            : null;
        const res = await fetch(`/m/inventory/products/${product.id}/fefo-preview`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            body: JSON.stringify({
                quantity: form.data.quantity,
                location_id: form.data.location_id ? Number(form.data.location_id) : null,
                use_expired: form.data.use_expired,
                batches,
            }),
        });
        if (!res.ok) return;
        const data = (await res.json()) as {
            allocation: { locationId: number; batchId: number; quantity: string; expiresOn: string | null; expired: boolean }[];
            allocationHash: string;
        };
        setPreview({ allocation: data.allocation, allocationHash: data.allocationHash });
        form.setData('allocation_hash', data.allocationHash);
    };

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            location_id: data.location_id ? Number(data.location_id) : null,
            from_location_id: data.from_location_id ? Number(data.from_location_id) : null,
            to_location_id: data.to_location_id ? Number(data.to_location_id) : null,
            batch_id: data.batch_id ? Number(data.batch_id) : null,
            expires_on: data.expires_on || null,
            lot_code: data.lot_code || null,
            package_id: data.package_id ? Number(data.package_id) : null,
            packages: data.package_id ? data.packages : null,
            quantity: data.package_id ? data.packages : data.quantity,
            allocation_hash: preview?.allocationHash || data.allocation_hash || null,
            batches:
                explicit && (action === 'consume' || action === 'waste')
                    ? preview?.allocation.map((row) => ({ batch_id: row.batchId, location_id: row.locationId, quantity: row.quantity }))
                    : null,
            idempotency_key: crypto.randomUUID(),
        }));
        const routeName =
            action === 'receipt'
                ? 'inventory.products.receive'
                : action === 'consume'
                  ? 'inventory.products.consume'
                  : action === 'transfer'
                    ? 'inventory.products.transfer'
                    : action === 'waste'
                      ? 'inventory.products.waste'
                      : action === 'reconcile'
                        ? 'inventory.products.reconcile'
                        : 'inventory.products.correct';
        form.post(route(routeName, product.id), { preserveScroll: true, onSuccess: () => setPreview(null) });
    };

    return (
        <section className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
            <h2 className="text-primary text-sm font-medium">{t('inventory.stock_title')}</h2>
            <div className="grid grid-cols-3 gap-2 text-sm">
                <div>
                    <p className="text-muted-foreground text-xs">{t('inventory.on_hand')}</p>
                    <p className="tabular-nums">
                        {stock.onHand == null ? t('inventory.qty_unknown') : qtyWithUnit(t, stock.onHand, product.stockUnit?.key)}
                    </p>
                </div>
                <div>
                    <p className="text-muted-foreground text-xs">{t('inventory.usable')}</p>
                    <p className="tabular-nums">
                        {stock.usable == null ? t('inventory.qty_unknown') : qtyWithUnit(t, stock.usable, product.stockUnit?.key)}
                    </p>
                </div>
                <div>
                    <p className="text-muted-foreground text-xs">{t('inventory.expired_qty')}</p>
                    <p className="tabular-nums">{qtyWithUnit(t, stock.expired || '0', product.stockUnit?.key)}</p>
                </div>
            </div>
            {stock.balances.map((b) => (
                <p key={b.id} className="text-muted-foreground truncate text-xs">
                    {b.locationKey ? locLabel(t, b.locationKey, locMap) : (b.location ?? '—')} · {qtyWithUnit(t, b.quantity, product.stockUnit?.key)}
                    {b.expiresOn ? ` · ${invDate(b.expiresOn)}` : ` · ${t('inventory.undated')}`}
                    {b.expired ? ` · ${t('inventory.state_expired')}` : ''}
                </p>
            ))}
            {!product.archived ? (
                <form onSubmit={submit} className="flex flex-col gap-2">
                    <Picker
                        searchable={false}
                        fallbackIcon={Package}
                        options={[
                            { value: 'receipt', label: t('inventory.receive_stock') },
                            { value: 'consume', label: t('inventory.consume_stock') },
                            { value: 'transfer', label: t('inventory.transfer_stock') },
                            { value: 'waste', label: t('inventory.waste_stock') },
                            { value: 'correct', label: t('inventory.correct_stock') },
                            { value: 'reconcile', label: t('inventory.reconcile_stock') },
                        ]}
                        selected={[action]}
                        onChange={(v) => setAction((v[0] as typeof action) ?? 'receipt')}
                    />
                    <Input
                        value={form.data.quantity}
                        onChange={(e) => form.setData('quantity', e.target.value)}
                        inputMode="decimal"
                        className="text-base md:text-sm"
                    />
                    {action === 'transfer' ? (
                        <>
                            <div className="flex items-center gap-2">
                                <div className="min-w-0 flex-1">
                                    <Picker
                                        fallbackIcon={MapPin}
                                        options={locOptions}
                                        selected={[form.data.from_location_id]}
                                        onChange={(v) => form.setData('from_location_id', v[0] ?? '')}
                                    />
                                </div>
                                <ScanLink
                                    intent="transfer-from"
                                    returnTo={`/m/inventory/products/${product.id}`}
                                    label={t('inventory.scan_action')}
                                />
                            </div>
                            <div className="flex items-center gap-2">
                                <div className="min-w-0 flex-1">
                                    <Picker
                                        fallbackIcon={MapPin}
                                        options={locOptions}
                                        selected={[form.data.to_location_id]}
                                        onChange={(v) => form.setData('to_location_id', v[0] ?? '')}
                                    />
                                </div>
                                <ScanLink intent="transfer-to" returnTo={`/m/inventory/products/${product.id}`} label={t('inventory.scan_action')} />
                            </div>
                            <Picker
                                searchable={false}
                                fallbackIcon={Package}
                                options={stock.balances.map((b) => ({
                                    value: String(b.batchId),
                                    label: `${b.locationKey ? locLabel(t, b.locationKey, locMap) : (b.location ?? '')} ${b.expiresOn ? invDate(b.expiresOn) : t('inventory.undated')}`,
                                }))}
                                selected={[form.data.batch_id]}
                                onChange={(v) => form.setData('batch_id', v[0] ?? '')}
                            />
                        </>
                    ) : (
                        <div className="flex items-center gap-2">
                            <div className="min-w-0 flex-1">
                                <Picker
                                    fallbackIcon={MapPin}
                                    options={[{ value: '', label: t('inventory.no_location') }, ...locOptions]}
                                    selected={[form.data.location_id]}
                                    onChange={(v) => form.setData('location_id', v[0] ?? '')}
                                />
                            </div>
                            <ScanLink
                                intent={action === 'receipt' ? 'receive' : action === 'consume' ? 'consume' : 'lookup'}
                                returnTo={`/m/inventory/products/${product.id}`}
                                label={t('inventory.scan_action')}
                            />
                        </div>
                    )}
                    {action === 'receipt' && product.trackingMode !== 'durable' ? (
                        <>
                            <Input
                                type="date"
                                value={form.data.expires_on}
                                onChange={(e) => form.setData('expires_on', e.target.value)}
                                className="text-base md:text-sm"
                            />
                            <LocaleDateHint value={form.data.expires_on} />
                            <Input
                                value={form.data.lot_code}
                                onChange={(e) => form.setData('lot_code', e.target.value)}
                                placeholder={t('inventory.lot_code')}
                                className="text-base md:text-sm"
                            />
                            {product.packages.length > 0 ? (
                                <Picker
                                    searchable={false}
                                    fallbackIcon={Package}
                                    options={[
                                        { value: '', label: t('inventory.stock_unit_label') },
                                        ...product.packages.map((p) => ({ value: String(p.id), label: p.name })),
                                    ]}
                                    selected={[form.data.package_id]}
                                    onChange={(v) => form.setData('package_id', v[0] ?? '')}
                                />
                            ) : null}
                            {form.data.package_id ? (
                                <Input
                                    value={form.data.packages}
                                    onChange={(e) => form.setData('packages', e.target.value)}
                                    inputMode="decimal"
                                    className="text-base md:text-sm"
                                />
                            ) : null}
                        </>
                    ) : null}
                    {action === 'consume' || action === 'waste' ? (
                        <>
                            <label className="text-muted-foreground flex items-center gap-2 text-xs">
                                <input
                                    type="checkbox"
                                    checked={form.data.use_expired}
                                    onChange={(e) => form.setData('use_expired', e.target.checked)}
                                />
                                {t('inventory.use_expired')}
                            </label>
                            <label className="text-muted-foreground flex items-center gap-2 text-xs">
                                <input type="checkbox" checked={explicit} onChange={(e) => setExplicit(e.target.checked)} />
                                {t('inventory.choose_batches')}
                            </label>
                            {explicit
                                ? stock.balances.map((b) => (
                                      <div key={b.id} className="flex items-center gap-2">
                                          <span className="text-muted-foreground min-w-0 flex-1 truncate text-xs">
                                              {b.locationKey ? locLabel(t, b.locationKey, locMap) : (b.location ?? '—')} ·{' '}
                                              {qtyWithUnit(t, b.quantity, product.stockUnit?.key)}
                                              {b.expiresOn ? ` · ${invDate(b.expiresOn)}` : ` · ${t('inventory.undated')}`}
                                          </span>
                                          <Input
                                              value={picked[String(b.id)] ?? ''}
                                              onChange={(e) => setPicked((prev) => ({ ...prev, [String(b.id)]: e.target.value }))}
                                              inputMode="decimal"
                                              className="w-20 text-base md:text-sm"
                                          />
                                      </div>
                                  ))
                                : null}
                            <Button type="button" variant="outline" onClick={() => void loadPreview()}>
                                {t('inventory.fefo_preview')}
                            </Button>
                            {preview ? (
                                <div className="text-muted-foreground flex flex-col gap-1 text-xs">
                                    <p>{t('inventory.allocation_title')}</p>
                                    {preview.allocation.map((row) => (
                                        <p key={`${row.locationId}-${row.batchId}`} className="truncate">
                                            {qtyWithUnit(t, row.quantity, product.stockUnit?.key)} ·{' '}
                                            {row.expiresOn ? invDate(row.expiresOn) : t('inventory.undated')}
                                            {row.expired ? ` · ${t('inventory.state_expired')}` : ''}
                                        </p>
                                    ))}
                                </div>
                            ) : null}
                        </>
                    ) : null}
                    {action === 'waste' ? (
                        <Input
                            value={form.data.reason}
                            onChange={(e) => form.setData('reason', e.target.value)}
                            placeholder={t('inventory.waste_reason')}
                            className="text-base md:text-sm"
                        />
                    ) : null}
                    <InputError message={form.errors.quantity || form.errors.use_expired || form.errors.location_id || form.errors.reason} />
                    <Button type="submit" disabled={form.processing}>
                        {t('inventory.save')}
                    </Button>
                </form>
            ) : null}
        </section>
    );
}

function Field({ label, error, children }: { label: string; error?: string; children: React.ReactNode }) {
    return (
        <div className="grid gap-1">
            <Label className="text-muted-foreground text-xs font-semibold tracking-widest uppercase">{label}</Label>
            {children}
            <InputError message={error} />
        </div>
    );
}
