import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Plus } from 'lucide-react';
import { FormEventHandler, useState } from 'react';

import { IconPicker } from '@/components/icon-picker';
import InputError from '@/components/input-error';
import { InventoryLoadMore, type InventoryPageMeta } from '@/components/inventory-load-more';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { CATEGORY_COLORS } from '@/lib/categories';
import { trimQty } from '@/lib/exact-qty';
import { useT } from '@/lib/i18n';
import { assetStatusLabel, byKey, invDate, locLabel, locationCrumb, signedQtyWithUnit, unitLabel, warehouseLabel, type InvLocation } from '@/lib/inventory';
import { useInventoryRealtime } from '@/lib/inventory-realtime';
import type { BreadcrumbItem } from '@/types';

type Loc = InvLocation & {
    id: number;
    name: string;
    publicId: string;
    archived: boolean;
    breadcrumb?: { locations: { name: string; key?: string }[] };
};
type Stock = { product: string; publicId: string; quantity: string; unit: string | null; location: string | null; expiresOn: string | null };
type Movement = {
    id: number;
    product: string | null;
    productId: string | null;
    location: string | null;
    type: string | null;
    delta: string;
    unit: string | null;
};
type Warehouse = {
    id: number;
    publicId: string;
    key: string | null;
    name: string;
    icon: string;
    color: string;
    isDefault: boolean;
    archived: boolean;
    description?: string | null;
};

export default function InventoryWarehousePage({
    warehouse,
    locations,
    stock,
    assets = [],
    query,
    movements,
    stockPage,
    assetPage,
    movePage,
    canManage,
    familyId,
}: {
    warehouse: Warehouse;
    locations: Loc[];
    stock: Stock[];
    assets?: { id: string; name: string | null; product: string | null; location: string | null; status: string; presentationStatus?: string | null }[];
    query: string;
    movements: Movement[];
    stockPage?: InventoryPageMeta;
    assetPage?: InventoryPageMeta;
    movePage?: InventoryPageMeta;
    canManage: boolean;
    warehouses: { id: number; name: string }[];
    familyId?: number;
}) {
    const t = useT();
    useInventoryRealtime(familyId);
    const title = warehouseLabel(t, warehouse);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.warehouses_title'), href: '/m/inventory/warehouses' },
        { title, href: `/m/inventory/w/${warehouse.publicId}` },
    ];
    const [q, setQ] = useState(query);
    const locMap = byKey(locations);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4 pb-24">
                <Link href="/m/inventory/warehouses" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.warehouses_title')}
                </Link>
                <header className="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                    <div className="min-w-0">
                        <h1 className="font-heading text-primary truncate text-2xl">{title}</h1>
                        {warehouse.description ? <p className="text-muted-foreground text-sm">{warehouse.description}</p> : null}
                        {warehouse.archived ? <p className="text-destructive text-sm">{t('inventory.warehouse_archived')}</p> : null}
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button type="button" variant="outline" asChild>
                            <Link href={`/m/inventory/locations?warehouse=${warehouse.id}`}>{t('inventory.view_locations')}</Link>
                        </Button>
                        <Button type="button" variant="outline" asChild>
                            <Link href="/m/inventory/receive">{t('inventory.receive_stock')}</Link>
                        </Button>
                    </div>
                </header>
                <form
                    className="flex flex-col gap-2 sm:flex-row"
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.get(`/m/inventory/warehouses/${warehouse.publicId}`, { q }, { preserveState: true });
                    }}
                >
                    <Input
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        placeholder={t('inventory.search_warehouse')}
                        className="w-full min-w-0 text-base md:text-sm"
                    />
                    <Button type="submit" variant="outline">
                        {t('inventory.search_action')}
                    </Button>
                </form>
                <section className="flex flex-col gap-2">
                    <h2 className="text-primary text-sm font-medium">{t('inventory.locations_title')}</h2>
                    {locations.length === 0 ? <p className="text-muted-foreground text-sm">{t('inventory.warehouse_empty')}</p> : null}
                    {locations.map((l) => (
                        <Link key={l.id} href={`/m/inventory/l/${l.publicId}`} className="bg-surface-card rounded-xl border px-3 py-2">
                            <span className="block truncate text-sm font-medium">{locLabel(t, l.key, locMap)}</span>
                            <span className="text-muted-foreground block truncate text-xs">{locationCrumb(t, l, locMap)}</span>
                        </Link>
                    ))}
                </section>
                <section className="flex flex-col gap-2">
                    <h2 className="text-primary text-sm font-medium">{t('inventory.warehouse_contents')}</h2>
                    {stock.length === 0 ? <p className="text-muted-foreground text-sm">{t('inventory.scan_location_empty')}</p> : null}
                    {stock.map((row, i) => (
                        <Link
                            key={`${row.publicId}-${i}`}
                            href={`/m/inventory/products/${row.publicId}`}
                            className="bg-surface-card rounded-xl border px-3 py-2"
                        >
                            <span className="block truncate text-sm font-medium">{row.product}</span>
                            <span className="text-muted-foreground block truncate text-xs">
                                {trimQty(row.quantity)} {row.unit ? unitLabel(t, row.unit) : ''} · {row.location}
                                {row.expiresOn ? ` · ${invDate(row.expiresOn)}` : ''}
                            </span>
                        </Link>
                    ))}
                    <InventoryLoadMore
                        page={stockPage}
                        href={`/m/inventory/warehouses/${warehouse.publicId}`}
                        query={{ q: query, asset_page: assetPage?.page, move_page: movePage?.page }}
                        pageParam="stock_page"
                    />
                </section>
                <section className="flex flex-col gap-2">
                    <h2 className="text-primary text-sm font-medium">{t('inventory.assets_title')}</h2>
                    {assets.length === 0 ? <p className="text-muted-foreground text-sm">{t('inventory.no_assets')}</p> : null}
                    {assets.map((asset) => (
                        <Link key={asset.id} href={`/m/inventory/assets/${asset.id}`} className="bg-surface-card rounded-xl border px-3 py-2">
                            <span className="block truncate text-sm font-medium">{asset.name || asset.product}</span>
                            <span className="text-muted-foreground block truncate text-xs">
                                {[asset.product, asset.location, assetStatusLabel(t, asset)].filter(Boolean).join(' · ')}
                            </span>
                        </Link>
                    ))}
                    <InventoryLoadMore
                        page={assetPage}
                        href={`/m/inventory/warehouses/${warehouse.publicId}`}
                        query={{ q: query, stock_page: stockPage?.page, move_page: movePage?.page }}
                        pageParam="asset_page"
                    />
                </section>
                <section className="flex flex-col gap-2">
                    <h2 className="text-primary text-sm font-medium">{t('inventory.warehouse_history')}</h2>
                    {movements.length === 0 ? <p className="text-muted-foreground text-sm">{t('inventory.no_movements')}</p> : null}
                    {movements.map((m) => (
                        <div key={m.id} className="bg-surface-card rounded-xl border px-3 py-2">
                            <span className="block truncate text-sm font-medium">
                                {m.productId ? (
                                    <Link href={`/m/inventory/products/${m.productId}`} className="hover:underline">
                                        {m.product}
                                    </Link>
                                ) : (
                                    m.product
                                )}
                            </span>
                            <span className="text-muted-foreground block truncate text-xs">
                                {m.type ? t(`inventory.movement_${m.type}`) : ''} · {signedQtyWithUnit(t, m.delta, m.unit)}
                                {m.location ? ` · ${m.location}` : ''}
                            </span>
                        </div>
                    ))}
                    <InventoryLoadMore
                        page={movePage}
                        href={`/m/inventory/warehouses/${warehouse.publicId}`}
                        query={{ q: query, stock_page: stockPage?.page, asset_page: assetPage?.page }}
                        pageParam="move_page"
                    />
                </section>
                {canManage ? <WarehouseAdmin warehouse={warehouse} /> : null}
                {canManage ? <AddLocation warehouseId={warehouse.id} /> : null}
            </div>
        </AppLayout>
    );
}

function WarehouseAdmin({ warehouse }: { warehouse: Warehouse }) {
    const t = useT();
    const form = useForm({
        name: warehouse.name,
        description: warehouse.description ?? '',
        icon: warehouse.icon,
        color: warehouse.color,
    });
    const save: FormEventHandler = (e) => {
        e.preventDefault();
        form.patch(route('inventory.warehouses.update', warehouse.id));
    };
    return (
        <section className="bg-surface-card flex flex-col gap-2 rounded-xl border p-4">
            <form onSubmit={save} className="flex flex-col gap-2">
                <Label htmlFor="wh-edit-name">{t('inventory.rename_warehouse')}</Label>
                <div className="flex items-start gap-2">
                    <IconPicker
                        value={form.data.icon}
                        onChange={(icon) => form.setData('icon', icon ?? 'warehouse')}
                        ariaLabel={t('inventory.change_icon')}
                    />
                    <Input
                        id="wh-edit-name"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        className="text-base md:text-sm"
                    />
                </div>
                <InputError message={form.errors.name} />
                <Label htmlFor="wh-edit-description">{t('inventory.warehouse_description')}</Label>
                <Input
                    id="wh-edit-description"
                    value={form.data.description}
                    onChange={(e) => form.setData('description', e.target.value)}
                    maxLength={255}
                    className="text-base md:text-sm"
                />
                <Label>{t('inventory.warehouse_color')}</Label>
                <div className="flex flex-wrap gap-2">
                    {CATEGORY_COLORS.map((hex) => (
                        <button
                            key={hex}
                            type="button"
                            aria-label={hex}
                            onClick={() => form.setData('color', hex)}
                            className={`size-7 rounded-full border ${form.data.color === hex ? 'border-primary ring-primary/40 ring-2' : 'border-transparent'}`}
                            style={{ background: hex }}
                        />
                    ))}
                </div>
                <Button type="submit" disabled={form.processing}>
                    {t('inventory.save')}
                </Button>
            </form>
            {!warehouse.isDefault && !warehouse.archived ? (
                <Button type="button" variant="outline" onClick={() => router.post(route('inventory.warehouses.default', warehouse.id))}>
                    {t('inventory.set_default_warehouse')}
                </Button>
            ) : null}
            {warehouse.archived ? (
                <Button type="button" variant="outline" onClick={() => router.post(route('inventory.warehouses.restore', warehouse.id))}>
                    {t('inventory.restore_warehouse')}
                </Button>
            ) : (
                <Button type="button" variant="outline" onClick={() => router.post(route('inventory.warehouses.archive', warehouse.id))}>
                    {t('inventory.archive_warehouse')}
                </Button>
            )}
        </section>
    );
}

function AddLocation({ warehouseId }: { warehouseId: number }) {
    const t = useT();
    const form = useForm({ name: '', warehouse_id: warehouseId, parent_id: '' as string | number });
    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        form.post(route('inventory.locations.store'), { preserveScroll: true, onSuccess: () => form.reset('name') });
    };
    return (
        <form onSubmit={submit} className="bg-surface-card flex flex-col gap-2 rounded-xl border p-4">
            <Label htmlFor="wh-loc-name">{t('inventory.add_location')}</Label>
            <div className="flex gap-2">
                <Input
                    id="wh-loc-name"
                    value={form.data.name}
                    onChange={(e) => form.setData('name', e.target.value)}
                    className="text-base md:text-sm"
                />
                <Button type="submit" disabled={form.processing || form.data.name.trim() === ''}>
                    <Plus className="size-4" /> {t('common.add')}
                </Button>
            </div>
            <InputError message={form.errors.name} />
        </form>
    );
}
