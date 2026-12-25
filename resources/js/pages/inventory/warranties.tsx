import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Search } from 'lucide-react';

import { InventoryLoadMore, type InventoryPageMeta } from '@/components/inventory-load-more';
import { Picker } from '@/components/picker';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { invDate } from '@/lib/inventory';
import { useInventoryRealtime } from '@/lib/inventory-realtime';
import type { BreadcrumbItem } from '@/types';

type Row = {
    id: string;
    name: string | null;
    product: string | null;
    warrantyStatus?: string;
    warrantyExpiresOn?: string | null;
    warrantyProvider?: string | null;
    warehouse: string | null;
};

export default function InventoryWarranties({
    assets,
    query,
    filters,
    warehouses = [],
    categories = [],
    familyId,
    page,
}: {
    assets: Row[];
    page?: InventoryPageMeta;
    query: string;
    filters: { status?: string | null; warehouse?: number | null; category?: string | null };
    warehouses?: { id: number; name: string }[];
    categories?: { key: string; name: string }[];
    familyId?: number;
}) {
    const t = useT();
    useInventoryRealtime(familyId);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.assets_title'), href: '/m/inventory/assets' },
        { title: t('inventory.warranties_title'), href: '/m/inventory/assets/warranties' },
    ];
    const apply = (next: Record<string, string>) => {
        router.get(
            '/m/inventory/assets/warranties',
            {
                q: next.q ?? query,
                status: next.status ?? filters.status ?? '',
                warehouse: next.warehouse ?? (filters.warehouse ? String(filters.warehouse) : ''),
                category: next.category ?? filters.category ?? '',
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('inventory.warranties_title')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4 pb-24">
                <Link href="/m/inventory/assets" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.assets_title')}
                </Link>
                <h1 className="font-heading text-primary text-2xl">{t('inventory.warranties_title')}</h1>
                <div className="relative">
                    <Search className="text-muted-foreground absolute top-2.5 left-3 size-4" />
                    <Input
                        defaultValue={query}
                        placeholder={t('inventory.search_assets')}
                        className="pl-9 text-base md:text-sm"
                        onBlur={(e) => apply({ q: e.target.value })}
                    />
                </div>
                <div className="grid grid-cols-2 gap-2">
                    <Picker
                        searchable={false}
                        options={['all', 'active', 'expiring', 'expired', 'upcoming', 'none'].map((s) => ({
                            value: s,
                            label: t(`inventory.warranty_filter_${s}`),
                        }))}
                        selected={[filters.status || 'all']}
                        onChange={(v) => apply({ status: v[0] ?? 'all' })}
                    />
                    <Picker
                        options={[
                            { value: '', label: t('inventory.all_warehouses') },
                            ...warehouses.map((w) => ({ value: String(w.id), label: w.name })),
                        ]}
                        selected={[filters.warehouse ? String(filters.warehouse) : '']}
                        onChange={(v) => apply({ warehouse: v[0] ?? '' })}
                    />
                    <Picker
                        options={[{ value: '', label: t('inventory.all_categories') }, ...categories.map((c) => ({ value: c.key, label: c.name }))]}
                        selected={[filters.category ?? '']}
                        onChange={(v) => apply({ category: v[0] ?? '' })}
                    />
                </div>
                {assets.map((asset) => (
                    <Link key={asset.id} href={`/m/inventory/assets/${asset.id}`} className="bg-surface-card block min-w-0 rounded-xl border p-3">
                        <p className="truncate text-sm font-medium">{asset.name || asset.product}</p>
                        <p className="text-muted-foreground truncate text-xs">
                            {t(`inventory.warranty_status_${asset.warrantyStatus ?? 'unknown'}`)}
                            {asset.warrantyExpiresOn ? ` · ${invDate(asset.warrantyExpiresOn)}` : ''}
                            {asset.warrantyProvider ? ` · ${asset.warrantyProvider}` : ''}
                        </p>
                    </Link>
                ))}
                <InventoryLoadMore
                    page={page}
                    href="/m/inventory/assets/warranties"
                    query={{ q: query, status: filters.status, warehouse: filters.warehouse, category: filters.category }}
                />
            </div>
        </AppLayout>
    );
}
