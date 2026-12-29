import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';

import { InventoryLoadMore, type InventoryPageMeta } from '@/components/inventory-load-more';
import { ScanLink } from '@/components/scan-link';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { trimQty } from '@/lib/exact-qty';
import { useT } from '@/lib/i18n';
import { assetStatusLabel, byKey, invDate, locLabel, locationCrumb, unitLabel, type InvLocation } from '@/lib/inventory';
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
    descendantStock = [],
    assets = [],
    stockPage,
    assetPage,
    descendantPage,
    familyId,
}: {
    location: {
        id: number;
        name: string;
        parentName?: string | null;
        archived: boolean;
        publicId: string;
        depth: number;
        key?: string;
        isDefault?: boolean;
        warehouse?: { key?: string | null; name?: string } | null;
        breadcrumb?: InvLocation['breadcrumb'];
    };
    stock: StockRow[];
    descendantStock?: (StockRow & { locationId?: number })[];
    assets?: { id: string; name: string | null; product: string | null; serialNumber: string | null; status: string; presentationStatus?: string | null }[];
    stockPage?: InventoryPageMeta;
    assetPage?: InventoryPageMeta;
    descendantPage?: InventoryPageMeta;
    familyId?: number;
}) {
    const t = useT();
    useInventoryRealtime(familyId);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.locations_title'), href: '/m/inventory/locations' },
        {
            title: location.key
                ? locLabel(t, location.key, byKey([{ key: location.key, name: location.name, icon: '', isDefault: Boolean(location.isDefault) }]))
                : location.name,
            href: `/m/inventory/l/${location.publicId}`,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head
                title={
                    location.key
                        ? locLabel(
                              t,
                              location.key,
                              byKey([{ key: location.key, name: location.name, icon: '', isDefault: Boolean(location.isDefault) }]),
                          )
                        : location.name
                }
            />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4 pb-24">
                <Link href="/m/inventory/locations" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.locations_title')}
                </Link>
                <header className="flex items-start justify-between gap-3">
                    <div className="min-w-0">
                        <h1 className="font-heading text-primary truncate text-2xl">
                            {location.key
                                ? locLabel(
                                      t,
                                      location.key,
                                      byKey([{ key: location.key, name: location.name, icon: '', isDefault: Boolean(location.isDefault) }]),
                                  )
                                : location.name}
                        </h1>
                        {location.parentName ? <p className="text-muted-foreground text-sm">{location.parentName}</p> : null}
                        {location.breadcrumb?.locations ? (
                            <p className="text-muted-foreground truncate text-xs">
                                {locationCrumb(
                                    t,
                                    {
                                        key: location.key ?? '',
                                        name: location.name,
                                        icon: '',
                                        isDefault: Boolean(location.isDefault),
                                        breadcrumb: { warehouse: location.warehouse, locations: location.breadcrumb.locations },
                                    },
                                    {},
                                )}
                            </p>
                        ) : null}
                        {location.archived ? <p className="text-destructive text-sm">{t('inventory.scan_archived_location')}</p> : null}
                    </div>
                    <ScanLink intent="putaway" returnTo={`/m/inventory/l/${location.publicId}`} label={t('inventory.scan_action')} />
                </header>
                <h2 className="text-primary text-sm font-medium">{t('inventory.location_direct_stock')}</h2>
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
                                {trimQty(row.quantity)} {row.unit ? unitLabel(t, row.unit) : ''}
                                {row.expiresOn ? ` · ${invDate(row.expiresOn)}` : ` · ${t('inventory.undated')}`}
                                {row.lotCode ? ` · ${row.lotCode}` : ''}
                            </p>
                        </li>
                    ))}
                </ul>
                <InventoryLoadMore
                    page={stockPage}
                    href={`/m/inventory/l/${location.publicId}`}
                    query={{ asset_page: assetPage?.page, descendant_page: descendantPage?.page }}
                    pageParam="stock_page"
                />
                {descendantStock.length > 0 ? (
                    <>
                        <h2 className="text-primary text-sm font-medium">{t('inventory.location_descendant_stock')}</h2>
                        <ul className="flex flex-col gap-2">
                            {descendantStock.map((row, i) => (
                                <li key={`d-${row.publicId}-${i}`} className="bg-surface-card rounded-xl border px-3 py-2">
                                    {row.publicId ? (
                                        <Link
                                            href={`/m/inventory/products/${row.publicId}`}
                                            className="text-primary block truncate text-sm font-medium"
                                        >
                                            {row.product}
                                        </Link>
                                    ) : (
                                        <span className="block truncate text-sm">{row.product}</span>
                                    )}
                                    <p className="text-muted-foreground truncate text-xs">
                                        {trimQty(row.quantity)} {row.unit ? unitLabel(t, row.unit) : ''}
                                        {row.expiresOn ? ` · ${invDate(row.expiresOn)}` : ` · ${t('inventory.undated')}`}
                                    </p>
                                </li>
                            ))}
                        </ul>
                        <InventoryLoadMore
                            page={descendantPage}
                            href={`/m/inventory/l/${location.publicId}`}
                            query={{ stock_page: stockPage?.page, asset_page: assetPage?.page }}
                            pageParam="descendant_page"
                        />
                    </>
                ) : null}
                <h2 className="text-primary text-sm font-medium">{t('inventory.assets_title')}</h2>
                {assets.length === 0 ? <p className="text-muted-foreground text-sm">{t('inventory.no_assets')}</p> : null}
                <ul className="flex flex-col gap-2">
                    {assets.map((asset) => (
                        <li key={asset.id} className="bg-surface-card rounded-xl border px-3 py-2">
                            <Link href={`/m/inventory/assets/${asset.id}`} className="text-primary block truncate text-sm font-medium">
                                {asset.name || asset.product}
                            </Link>
                            <p className="text-muted-foreground truncate text-xs">
                                {[asset.product, asset.serialNumber, assetStatusLabel(t, asset)].filter(Boolean).join(' · ')}
                            </p>
                        </li>
                    ))}
                </ul>
                <InventoryLoadMore
                    page={assetPage}
                    href={`/m/inventory/l/${location.publicId}`}
                    query={{ stock_page: stockPage?.page, descendant_page: descendantPage?.page }}
                    pageParam="asset_page"
                />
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
