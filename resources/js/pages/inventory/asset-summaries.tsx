import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';

import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { useInventoryRealtime } from '@/lib/inventory-realtime';
import { money } from '@/lib/money';
import type { BreadcrumbItem } from '@/types';

export default function InventoryAssetSummaries({
    summaries,
    warehouses = [],
    familyId,
}: {
    summaries: {
        possessed: number;
        closed: number;
        repair: number;
        unknownPrice: number;
        byCategory: Record<string, number>;
        byWarehouse: Record<string, number>;
        acquisition: Record<string, number>;
        maintenance: Record<string, number>;
    };
    warehouses?: { id: number; name: string }[];
    familyId?: number;
}) {
    const t = useT();
    useInventoryRealtime(familyId);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.assets_title'), href: '/m/inventory/assets' },
        { title: t('inventory.asset_summaries'), href: '/m/inventory/assets/summaries' },
    ];
    const warehouseName = (id: string) => warehouses.find((w) => String(w.id) === id)?.name ?? id;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('inventory.asset_summaries')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4 pb-24">
                <Link href="/m/inventory/assets" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.assets_title')}
                </Link>
                <h1 className="font-heading text-primary text-2xl">{t('inventory.asset_summaries')}</h1>
                <p className="text-muted-foreground text-sm">{t('inventory.acquisition_not_value')}</p>
                <section className="bg-surface-card grid grid-cols-2 gap-3 rounded-xl border p-4">
                    <p className="text-sm">
                        <span className="text-muted-foreground block text-xs">{t('inventory.possessed_assets')}</span>
                        {summaries.possessed}
                    </p>
                    <p className="text-sm">
                        <span className="text-muted-foreground block text-xs">{t('inventory.closed_assets')}</span>
                        {summaries.closed}
                    </p>
                    <p className="text-sm">
                        <span className="text-muted-foreground block text-xs">{t('inventory.assets_under_repair')}</span>
                        {summaries.repair}
                    </p>
                    <p className="text-sm">
                        <span className="text-muted-foreground block text-xs">{t('inventory.unknown_prices')}</span>
                        {summaries.unknownPrice}
                    </p>
                </section>
                <section className="bg-surface-card flex flex-col gap-2 rounded-xl border p-4">
                    <h2 className="text-primary text-sm font-medium">{t('inventory.acquisition_cost')}</h2>
                    {Object.entries(summaries.acquisition).map(([currency, amount]) => (
                        <p key={currency} className="text-sm">
                            {money(amount, currency)}
                        </p>
                    ))}
                    {Object.keys(summaries.acquisition).length === 0 ? <p className="text-muted-foreground text-sm">{t('inventory.price_unknown')}</p> : null}
                </section>
                <section className="bg-surface-card flex flex-col gap-2 rounded-xl border p-4">
                    <h2 className="text-primary text-sm font-medium">{t('inventory.maintenance_cost')}</h2>
                    {Object.entries(summaries.maintenance).map(([currency, amount]) => (
                        <p key={currency} className="text-sm">
                            {money(amount, currency)}
                        </p>
                    ))}
                </section>
                <section className="bg-surface-card flex flex-col gap-2 rounded-xl border p-4">
                    <h2 className="text-primary text-sm font-medium">{t('inventory.by_warehouse')}</h2>
                    {Object.entries(summaries.byWarehouse).map(([id, count]) => (
                        <p key={id} className="text-sm">
                            {warehouseName(id)} · {count}
                        </p>
                    ))}
                </section>
            </div>
        </AppLayout>
    );
}
