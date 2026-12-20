import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';

import { ScanLink } from '@/components/scan-link';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { trimQty } from '@/lib/exact-qty';
import { useT } from '@/lib/i18n';
import { useInventoryRealtime } from '@/lib/inventory-realtime';
import type { BreadcrumbItem } from '@/types';

type StockRow = {
    product: string | null;
    publicId: string | null;
    quantity: string;
    unit: string | null;
    expiresOn: string | null;
    lotCode: string | null;
    batchKind: string | null;
};

export default function InventoryLocationPage({
    location,
    stock,
    familyId,
}: {
    location: { id: number; name: string; parentName?: string | null; archived: boolean; publicId: string; depth: number };
    stock: StockRow[];
    familyId?: number;
}) {
    const t = useT();
    useInventoryRealtime(familyId);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.locations_title'), href: '/m/inventory/locations' },
        { title: location.name, href: `/m/inventory/l/${location.publicId}` },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={location.name} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4">
                <Link href="/m/inventory/locations" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.locations_title')}
                </Link>
                <header className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h1 className="font-heading text-primary truncate text-2xl">{location.name}</h1>
                        {location.parentName ? <p className="text-muted-foreground text-sm">{location.parentName}</p> : null}
                        {location.archived ? <p className="text-destructive text-sm">{t('inventory.scan_archived_location')}</p> : null}
                    </div>
                    <ScanLink intent="putaway" returnTo={`/m/inventory/l/${location.publicId}`} label={t('inventory.scan_action')} />
                </header>
                {stock.length === 0 ? <p className="text-muted-foreground text-sm">{t('inventory.scan_location_empty')}</p> : null}
                <ul className="flex flex-col gap-2">
                    {stock.map((row, i) => (
                        <li key={`${row.publicId}-${i}`} className="bg-surface-card rounded-xl border px-3 py-2">
                            {row.publicId ? (
                                <Link href={`/m/inventory/products/${row.publicId}`} className="text-primary block truncate text-sm font-medium">
                                    {row.product}
                                </Link>
                            ) : (
                                <span className="block truncate text-sm">{row.product}</span>
                            )}
                            <p className="text-muted-foreground truncate text-xs">
                                {trimQty(row.quantity)} {row.unit}
                                {row.expiresOn ? ` · ${row.expiresOn}` : ` · ${t('inventory.undated')}`}
                                {row.lotCode ? ` · ${row.lotCode}` : ''}
                            </p>
                        </li>
                    ))}
                </ul>
                {!location.archived ? (
                    <div className="flex flex-wrap gap-2">
                        <Button type="button" variant="outline" asChild>
                            <Link href={`/m/inventory/scan?intent=receive&return=${encodeURIComponent(`/m/inventory/l/${location.publicId}`)}`}>
                                {t('inventory.receive_stock')}
                            </Link>
                        </Button>
                        <Button type="button" variant="outline" asChild>
                            <Link href="/m/inventory/labels">{t('inventory.labels_title')}</Link>
                        </Button>
                    </div>
                ) : null}
            </div>
        </AppLayout>
    );
}
