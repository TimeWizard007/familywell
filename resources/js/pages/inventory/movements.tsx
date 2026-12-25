import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';

import { InventoryLoadMore, type InventoryPageMeta } from '@/components/inventory-load-more';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { invDate, signedQtyWithUnit } from '@/lib/inventory';
import { useInventoryRealtime } from '@/lib/inventory-realtime';
import type { BreadcrumbItem } from '@/types';

type Movement = {
    id: number;
    type: string;
    product: string | null;
    productId: string | null;
    unit: string | null;
    note: string | null;
    user: string | null;
    at: string | null;
    canReverse: boolean;
    lines: { delta: string }[];
};

export default function InventoryMovements({ movements, familyId, page }: { movements: Movement[]; familyId?: number; page?: InventoryPageMeta }) {
    const t = useT();
    useInventoryRealtime(familyId);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.movements_title'), href: '/m/inventory/movements' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('inventory.movements_title')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4">
                <Link href="/m/inventory" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.back_to_inventory')}
                </Link>
                <h1 className="font-heading text-primary text-2xl">{t('inventory.movements_title')}</h1>
                {movements.length === 0 ? <p className="text-muted-foreground text-sm">{t('inventory.no_movements')}</p> : null}
                {movements.map((m) => (
                    <div key={m.id} className="bg-surface-card flex items-start justify-between gap-3 rounded-xl border p-3">
                        <div className="min-w-0">
                            <p className="truncate text-sm font-medium">
                                {m.productId ? (
                                    <Link href={`/m/inventory/products/${m.productId}`} className="hover:underline">
                                        {m.product}
                                    </Link>
                                ) : (
                                    m.product
                                )}
                            </p>
                            <p className="text-muted-foreground truncate text-xs">
                                {t(`inventory.movement_${m.type}`)} ·{' '}
                                {m.lines.map((l) => signedQtyWithUnit(t, l.delta, m.unit)).join(', ') || signedQtyWithUnit(t, '0', m.unit)}
                                {m.user ? ` · ${m.user}` : ''}
                                {m.at ? ` · ${invDate(m.at)}` : ''}
                            </p>
                        </div>
                        {m.canReverse ? (
                            <Button type="button" variant="outline" size="sm" onClick={() => router.post(route('inventory.movements.reverse', m.id))}>
                                {t('inventory.reverse_movement')}
                            </Button>
                        ) : null}
                    </div>
                ))}
                <InventoryLoadMore page={page} href="/m/inventory/movements" />
            </div>
        </AppLayout>
    );
}
