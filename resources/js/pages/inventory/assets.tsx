import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, MapPin, Package, Plus, Search, Tag, Warehouse } from 'lucide-react';

import { InventoryLoadMore, type InventoryPageMeta } from '@/components/inventory-load-more';
import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { assetStatusLabel, locLabel, warehouseLabel } from '@/lib/inventory';
import { useInventoryRealtime } from '@/lib/inventory-realtime';
import type { BreadcrumbItem } from '@/types';

type AssetRow = {
    id: string;
    name: string | null;
    product: string | null;
    brand: string | null;
    serialNumber: string | null;
    assetTag: string | null;
    status: string;
    presentationStatus?: string | null;
    condition: string | null;
    location: string | null;
    locationKey?: string | null;
    locationIsDefault?: boolean;
    warehouse: string | null;
    warehouseKey?: string | null;
};
type Filters = {
    product?: string | null;
    category?: string | null;
    warehouse?: number | null;
    location?: number | null;
    status?: string | null;
    condition?: string | null;
    warranty?: string | null;
    maintenance?: string | null;
};

export default function InventoryAssets({
    assets,
    query,
    filters,
    products = [],
    categories = [],
    warehouses = [],
    locations = [],
    familyId,
    page,
}: {
    assets: AssetRow[];
    page?: InventoryPageMeta;
    query: string;
    filters: Filters;
    products?: { id: string; name: string }[];
    categories?: { key: string; name: string }[];
    warehouses?: { id: number; name: string }[];
    locations?: { id: number; name: string; warehouseId?: number | null }[];
    familyId?: number;
}) {
    const t = useT();
    useInventoryRealtime(familyId);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.assets_title'), href: '/m/inventory/assets' },
    ];
    const apply = (next: Record<string, string>) => {
        const params = new URLSearchParams();
        const values = {
            q: query,
            product: filters.product ?? '',
            category: filters.category ?? '',
            warehouse: filters.warehouse ? String(filters.warehouse) : '',
            location: filters.location ? String(filters.location) : '',
            status: filters.status ?? '',
            condition: filters.condition ?? '',
            warranty: filters.warranty ?? '',
            maintenance: filters.maintenance ?? '',
            ...next,
        };
        Object.entries(values).forEach(([key, value]) => {
            if (value) params.set(key, value);
        });
        router.get('/m/inventory/assets', Object.fromEntries(params), { preserveState: true, preserveScroll: true });
    };
    const visibleLocations = locations.filter((l) => !filters.warehouse || l.warehouseId === filters.warehouse);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('inventory.assets_title')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4 pb-24">
                <Link href="/m/inventory" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.title')}
                </Link>
                <header className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="min-w-0">
                        <h1 className="font-heading text-primary text-2xl">{t('inventory.assets_title')}</h1>
                        <p className="text-muted-foreground text-sm">{t('inventory.assets_subtitle')}</p>
                    </div>
                    <Button type="button" asChild>
                        <Link href="/m/inventory/assets/register">
                            <Plus className="size-4" /> {t('inventory.register_asset')}
                        </Link>
                    </Button>
                </header>
                <div className="flex flex-wrap gap-2">
                    <Link href="/m/inventory/assets/warranties" className="text-primary text-sm underline">
                        {t('inventory.warranties_title')}
                    </Link>
                    <Link href="/m/inventory/assets/maintenance" className="text-primary text-sm underline">
                        {t('inventory.maintenance_title')}
                    </Link>
                    <Link href="/m/inventory/assets/summaries" className="text-primary text-sm underline">
                        {t('inventory.asset_summaries')}
                    </Link>
                </div>
                <form
                    method="get"
                    action="/m/inventory/assets"
                    className="flex flex-col gap-2 sm:flex-row"
                    onSubmit={(e) => {
                        e.preventDefault();
                        const q = new FormData(e.currentTarget).get('q');
                        apply({ q: String(q ?? '') });
                    }}
                >
                    <div className="relative min-w-0 flex-1">
                        <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                        <Input name="q" defaultValue={query} placeholder={t('inventory.search_assets')} className="pl-9 text-base md:text-sm" />
                    </div>
                    <Button type="submit" variant="outline">
                        {t('inventory.search')}
                    </Button>
                </form>
                <div className="grid grid-cols-2 gap-2">
                    <div className="flex min-w-0 flex-col gap-1">
                        <Label>{t('inventory.products_title')}</Label>
                        <Picker
                            fallbackIcon={Package}
                            options={[{ value: '', label: t('inventory.filter_all') }, ...products.map((p) => ({ value: p.id, label: p.name }))]}
                            selected={[filters.product ?? '']}
                            onChange={(v) => apply({ product: v[0] ?? '' })}
                        />
                    </div>
                    <div className="flex min-w-0 flex-col gap-1">
                        <Label>{t('inventory.filter_category')}</Label>
                        <Picker
                            fallbackIcon={Tag}
                            options={[{ value: '', label: t('inventory.filter_all') }, ...categories.map((c) => ({ value: c.key, label: c.name }))]}
                            selected={[filters.category ?? '']}
                            onChange={(v) => apply({ category: v[0] ?? '' })}
                        />
                    </div>
                    <div className="flex min-w-0 flex-col gap-1">
                        <Label>{t('inventory.view_warehouses')}</Label>
                        <Picker
                            fallbackIcon={Warehouse}
                            options={[
                                { value: '', label: t('inventory.filter_all') },
                                ...warehouses.map((w) => ({ value: String(w.id), label: w.name })),
                            ]}
                            selected={[filters.warehouse ? String(filters.warehouse) : '']}
                            onChange={(v) => apply({ warehouse: v[0] ?? '', location: '' })}
                        />
                    </div>
                    <div className="flex min-w-0 flex-col gap-1">
                        <Label>{t('inventory.filter_location')}</Label>
                        <Picker
                            fallbackIcon={MapPin}
                            options={[
                                { value: '', label: t('inventory.filter_all') },
                                ...visibleLocations.map((l) => ({ value: String(l.id), label: l.name })),
                            ]}
                            selected={[filters.location ? String(filters.location) : '']}
                            onChange={(v) => apply({ location: v[0] ?? '' })}
                        />
                    </div>
                    <div className="flex min-w-0 flex-col gap-1">
                        <Label>{t('inventory.filter_status')}</Label>
                        <Picker
                            searchable={false}
                            fallbackIcon={Package}
                            options={[
                                { value: '', label: t('inventory.filter_all') },
                                ...['active', 'storage', 'repair', 'retired', 'sold', 'disposed', 'lost'].map((status) => ({
                                    value: status,
                                    label: t(`inventory.asset_status_${status}`),
                                })),
                            ]}
                            selected={[filters.status ?? '']}
                            onChange={(v) => apply({ status: v[0] ?? '' })}
                        />
                    </div>
                    <div className="flex min-w-0 flex-col gap-1">
                        <Label>{t('inventory.asset_condition')}</Label>
                        <Picker
                            searchable={false}
                            fallbackIcon={Package}
                            options={[
                                { value: '', label: t('inventory.filter_all') },
                                ...['new', 'good', 'fair', 'poor', 'broken'].map((condition) => ({
                                    value: condition,
                                    label: t(`inventory.asset_condition_${condition}`),
                                })),
                            ]}
                            selected={[filters.condition ?? '']}
                            onChange={(v) => apply({ condition: v[0] ?? '' })}
                        />
                    </div>
                    <div className="flex min-w-0 flex-col gap-1">
                        <Label>{t('inventory.warranty')}</Label>
                        <Picker
                            searchable={false}
                            fallbackIcon={Package}
                            options={[
                                { value: '', label: t('inventory.filter_all') },
                                ...['active', 'expiring', 'expired', 'upcoming', 'unknown'].map((status) => ({
                                    value: status,
                                    label: t(`inventory.warranty_status_${status}`),
                                })),
                            ]}
                            selected={[filters.warranty ?? '']}
                            onChange={(v) => apply({ warranty: v[0] ?? '' })}
                        />
                    </div>
                    <div className="flex min-w-0 flex-col gap-1">
                        <Label>{t('inventory.maintenance_title')}</Label>
                        <Picker
                            searchable={false}
                            fallbackIcon={Package}
                            options={[
                                { value: '', label: t('inventory.filter_all') },
                                { value: 'due', label: t('inventory.maintenance_bucket_today') },
                                { value: 'overdue', label: t('inventory.maintenance_bucket_overdue') },
                                { value: 'repair', label: t('inventory.assets_under_repair') },
                            ]}
                            selected={[filters.maintenance ?? '']}
                            onChange={(v) => apply({ maintenance: v[0] ?? '' })}
                        />
                    </div>
                </div>
                {assets.length === 0 ? (
                    <p className="text-muted-foreground bg-surface-card rounded-xl border px-4 py-10 text-center text-sm">
                        {t('inventory.no_assets')}
                    </p>
                ) : (
                    <div className="flex flex-col gap-2">
                        {assets.map((asset) => (
                            <Link key={asset.id} href={`/m/inventory/assets/${asset.id}`} className="bg-surface-card rounded-xl border px-3 py-3">
                                <span className="text-primary block truncate text-sm font-medium">{asset.name || asset.product}</span>
                                <span className="text-muted-foreground block truncate text-xs">
                                    {[
                                        asset.product,
                                        asset.brand,
                                        asset.serialNumber,
                                        asset.assetTag,
                                        assetStatusLabel(t, asset),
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
                                        .join(' · ')}
                                </span>
                            </Link>
                        ))}
                    </div>
                )}
                <InventoryLoadMore page={page} href="/m/inventory/assets" query={{ q: query, ...filters }} />
            </div>
        </AppLayout>
    );
}
