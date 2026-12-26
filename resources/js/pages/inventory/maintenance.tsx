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

type Plan = {
    id: string;
    dueOn: string | null;
    title: string;
    state: string;
    asset: { id: string; name: string | null; product: string | null } | null;
};
type Recent = { id: string; servicedOn: string | null; title: string; asset: { id: string; name: string | null; product: string | null } | null };
type Repair = { id: string; name: string | null; product: string | null };

export default function InventoryMaintenance({
    overview,
    query,
    bucket,
    familyId,
    page,
    recentPage,
    repairPage,
}: {
    overview: { plans: Plan[]; recent: Recent[]; repair: Repair[] };
    page?: InventoryPageMeta;
    recentPage?: InventoryPageMeta;
    repairPage?: InventoryPageMeta;
    query: string;
    bucket?: string | null;
    familyId?: number;
}) {
    const t = useT();
    useInventoryRealtime(familyId);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.assets_title'), href: '/m/inventory/assets' },
        { title: t('inventory.maintenance_title'), href: '/m/inventory/assets/maintenance' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('inventory.maintenance_title')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4 pb-24">
                <Link href="/m/inventory/assets" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.assets_title')}
                </Link>
                <h1 className="font-heading text-primary text-2xl">{t('inventory.maintenance_title')}</h1>
                <div className="relative">
                    <Search className="text-muted-foreground absolute top-2.5 left-3 size-4" />
                    <Input
                        defaultValue={query}
                        placeholder={t('inventory.search_assets')}
                        className="pl-9 text-base md:text-sm"
                        onBlur={(e) =>
                            router.get('/m/inventory/assets/maintenance', { q: e.target.value, bucket: bucket ?? '' }, { preserveState: true })
                        }
                    />
                </div>
                <Picker
                    searchable={false}
                    options={['all', 'upcoming', 'today', 'overdue'].map((s) => ({ value: s, label: t(`inventory.maintenance_bucket_${s}`) }))}
                    selected={[bucket || 'all']}
                    onChange={(v) => router.get('/m/inventory/assets/maintenance', { q: query, bucket: v[0] ?? 'all' }, { preserveState: true })}
                />
                <section className="flex flex-col gap-2">
                    <h2 className="text-primary text-sm font-medium">{t('inventory.upcoming_maintenance')}</h2>
                    {overview.plans.length === 0 ? (
                        <p className="text-muted-foreground bg-surface-card rounded-xl border px-4 py-6 text-center text-sm">
                            {t('inventory.maintenance_empty_upcoming')}
                        </p>
                    ) : null}
                    {overview.plans.map((row) => (
                        <Link
                            key={row.id}
                            href={`/m/inventory/assets/${row.asset?.id ?? ''}`}
                            className="bg-surface-card block min-w-0 rounded-xl border p-3"
                        >
                            <p className="truncate text-sm font-medium">{row.title}</p>
                            <p className="text-muted-foreground truncate text-xs">
                                {row.dueOn ? invDate(row.dueOn) : ''} · {t(`inventory.maintenance_bucket_${row.state}`)} ·{' '}
                                {row.asset?.name || row.asset?.product}
                            </p>
                        </Link>
                    ))}
                </section>
                <section className="flex flex-col gap-2">
                    <h2 className="text-primary text-sm font-medium">{t('inventory.recent_maintenance')}</h2>
                    {overview.recent.length === 0 ? (
                        <p className="text-muted-foreground bg-surface-card rounded-xl border px-4 py-6 text-center text-sm">
                            {t('inventory.maintenance_empty_recent')}
                        </p>
                    ) : null}
                    {overview.recent.map((row) => (
                        <Link
                            key={row.id}
                            href={`/m/inventory/assets/${row.asset?.id ?? ''}`}
                            className="bg-surface-card block min-w-0 rounded-xl border p-3"
                        >
                            <p className="truncate text-sm">
                                {row.servicedOn ? invDate(row.servicedOn) : ''} · {row.title}
                            </p>
                        </Link>
                    ))}
                </section>
                <section className="flex flex-col gap-2">
                    <h2 className="text-primary text-sm font-medium">{t('inventory.assets_under_repair')}</h2>
                    {overview.repair.length === 0 ? (
                        <p className="text-muted-foreground bg-surface-card rounded-xl border px-4 py-6 text-center text-sm">
                            {t('inventory.maintenance_empty_repair')}
                        </p>
                    ) : null}
                    {overview.repair.map((row) => (
                        <Link key={row.id} href={`/m/inventory/assets/${row.id}`} className="bg-surface-card block min-w-0 rounded-xl border p-3">
                            <p className="truncate text-sm">{row.name || row.product}</p>
                        </Link>
                    ))}
                </section>
                {page && page.total > 0 ? (
                    <InventoryLoadMore
                        page={page}
                        href="/m/inventory/assets/maintenance"
                        query={{ q: query, bucket, recent_page: recentPage?.page, repair_page: repairPage?.page }}
                    />
                ) : null}
                {recentPage && recentPage.total > 0 ? (
                    <InventoryLoadMore
                        page={recentPage}
                        href="/m/inventory/assets/maintenance"
                        query={{ q: query, bucket, page: page?.page, repair_page: repairPage?.page }}
                        pageParam="recent_page"
                    />
                ) : null}
                {repairPage && repairPage.total > 0 ? (
                    <InventoryLoadMore
                        page={repairPage}
                        href="/m/inventory/assets/maintenance"
                        query={{ q: query, bucket, page: page?.page, recent_page: recentPage?.page }}
                        pageParam="repair_page"
                    />
                ) : null}
            </div>
        </AppLayout>
    );
}
