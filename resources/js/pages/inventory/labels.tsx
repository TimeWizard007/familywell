import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import QRCode from 'qrcode';
import { FormEvent, useEffect, useMemo, useState } from 'react';

import { InventoryLoadMore, type InventoryPageMeta } from '@/components/inventory-load-more';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { locLabel, warehouseLabel } from '@/lib/inventory';
import { paginateLabels, PRESET_3X8, PRESET_4X10, PRESET_THERMAL, sheetFits, type LabelSheet } from '@/lib/label-layout';
import type { BreadcrumbItem } from '@/types';

import '../../../css/labels-print.css';

type LabelItem = {
    id: string;
    name: string;
    brand?: string | null;
    package?: string | null;
    model?: string | null;
    assetTag?: string | null;
    serialNumber?: string | null;
    qrUrl: string;
    kind: 'product' | 'location' | 'warehouse' | 'asset';
};

export default function InventoryLabels({
    products,
    locations,
    warehouses = [],
    assets = [],
    productPage,
    locationPage,
    warehousePage,
    assetPage,
    query = '',
}: {
    products: { id: string; name: string; brand: string | null; package: string | null; qrUrl: string }[];
    locations: { id: string; key?: string; name: string; isDefault?: boolean; qrUrl: string }[];
    warehouses?: { id: string; key?: string | null; name: string; qrUrl: string }[];
    assets?: { id: string; name: string; model: string | null; assetTag: string | null; serialNumber: string | null; qrUrl: string }[];
    productPage?: InventoryPageMeta;
    locationPage?: InventoryPageMeta;
    warehousePage?: InventoryPageMeta;
    assetPage?: InventoryPageMeta;
    query?: string;
    familyId?: number;
}) {
    const t = useT();
    const [preset, setPreset] = useState<'3x8' | '4x10' | 'custom' | 'thermal'>('3x8');
    const [sheet, setSheet] = useState<LabelSheet>({ ...PRESET_3X8 });
    const [picked, setPicked] = useState<LabelItem[]>([]);
    const [q, setQ] = useState(query);
    const [showBrand, setShowBrand] = useState(true);
    const [showPackage, setShowPackage] = useState(true);
    const [showId, setShowId] = useState(false);
    const [showSerial, setShowSerial] = useState(false);
    const [svgs, setSvgs] = useState<Record<string, string>>({});
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.labels_title'), href: '/m/inventory/labels' },
    ];
    const selected = (kind: LabelItem['kind'], id: string) => picked.some((item) => item.kind === kind && item.id === id);
    const toggle = (item: LabelItem) =>
        setPicked((cur) =>
            cur.some((row) => row.kind === item.kind && row.id === item.id)
                ? cur.filter((row) => !(row.kind === item.kind && row.id === item.id))
                : [...cur, item],
        );
    const pageQuery = {
        q: query || undefined,
        product_page: productPage?.page,
        location_page: locationPage?.page,
        warehouse_page: warehousePage?.page,
        asset_page: assetPage?.page,
    };
    const search = (e: FormEvent) => {
        e.preventDefault();
        router.get('/m/inventory/labels', { q }, { preserveState: true });
    };

    const items = picked;

    const pages = useMemo(() => paginateLabels(items, sheet), [items, sheet]);

    useEffect(() => {
        let cancelled = false;
        const run = async () => {
            const next: Record<string, string> = {};
            for (const item of items) {
                next[item.id] = await QRCode.toString(item.qrUrl, {
                    type: 'svg',
                    margin: 4,
                    errorCorrectionLevel: 'M',
                    color: { dark: '#000000', light: '#ffffff' },
                });
            }
            if (!cancelled) setSvgs(next);
        };
        void run();
        return () => {
            cancelled = true;
        };
    }, [items]);

    const applyPreset = (next: typeof preset) => {
        setPreset(next);
        if (next === '3x8') setSheet({ ...PRESET_3X8, copies: sheet.copies, startIndex: sheet.startIndex });
        if (next === '4x10') setSheet({ ...PRESET_4X10, copies: sheet.copies, startIndex: sheet.startIndex });
        if (next === 'thermal') setSheet({ ...PRESET_THERMAL, copies: sheet.copies });
        if (next === 'custom') setSheet((cur) => ({ ...cur, thermal: false, pageWidth: 210, pageHeight: 297 }));
    };

    const num = (key: keyof LabelSheet, value: string) => {
        const n = Number(value.replace(',', '.'));
        if (!Number.isFinite(n)) return;
        setSheet((cur) => ({ ...cur, [key]: n }));
        setPreset(sheet.thermal ? 'thermal' : 'custom');
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('inventory.labels_title')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4 pb-24">
                <div className="no-print flex flex-col gap-4">
                    <Link href="/m/inventory" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                        <ArrowLeft className="size-4" /> {t('inventory.title')}
                    </Link>
                    <header>
                        <h1 className="font-heading text-primary text-2xl">{t('inventory.labels_title')}</h1>
                        <p className="text-muted-foreground text-sm">{t('inventory.labels_subtitle')}</p>
                    </header>
                    <div className="flex flex-wrap gap-2">
                        {(['3x8', '4x10', 'custom', 'thermal'] as const).map((key) => (
                            <Button key={key} type="button" variant={preset === key ? 'default' : 'outline'} onClick={() => applyPreset(key)}>
                                {t(`inventory.labels_preset_${key}`)}
                            </Button>
                        ))}
                    </div>
                    <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                        <Field label={t('inventory.labels_width')} value={sheet.labelWidth} onChange={(v) => num('labelWidth', v)} />
                        <Field label={t('inventory.labels_height')} value={sheet.labelHeight} onChange={(v) => num('labelHeight', v)} />
                        <Field
                            label={t('inventory.labels_margin')}
                            value={sheet.marginTop}
                            onChange={(v) =>
                                setSheet((cur) => ({
                                    ...cur,
                                    marginTop: Number(v) || 0,
                                    marginBottom: Number(v) || 0,
                                    marginLeft: Number(v) || 0,
                                    marginRight: Number(v) || 0,
                                }))
                            }
                        />
                        <Field
                            label={t('inventory.labels_gap_x')}
                            value={sheet.gapX}
                            onChange={(v) => setSheet((cur) => ({ ...cur, gapX: Number(v.replace(',', '.')) || 0 }))}
                        />
                        <Field
                            label={t('inventory.labels_gap_y')}
                            value={sheet.gapY}
                            onChange={(v) => setSheet((cur) => ({ ...cur, gapY: Number(v.replace(',', '.')) || 0 }))}
                        />
                        <Field label={t('inventory.labels_copies')} value={sheet.copies} onChange={(v) => num('copies', v)} />
                        <Field label={t('inventory.labels_start')} value={sheet.startIndex} onChange={(v) => num('startIndex', v)} />
                    </div>
                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox checked={showBrand} onCheckedChange={(v) => setShowBrand(Boolean(v))} /> {t('inventory.labels_show_brand')}
                    </label>
                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox checked={showPackage} onCheckedChange={(v) => setShowPackage(Boolean(v))} /> {t('inventory.labels_show_package')}
                    </label>
                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox checked={showId} onCheckedChange={(v) => setShowId(Boolean(v))} /> {t('inventory.labels_show_id')}
                    </label>
                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox checked={showSerial} onCheckedChange={(v) => setShowSerial(Boolean(v))} /> {t('inventory.labels_show_serial')}
                    </label>
                    {!sheetFits(sheet) ? <p className="text-destructive text-sm">{t('inventory.labels_fit_error')}</p> : null}
                    <p className="text-muted-foreground text-xs">{t('inventory.labels_print_hint')}</p>
                    <form className="flex flex-col gap-2 sm:flex-row" onSubmit={search}>
                        <Input
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                            placeholder={t('inventory.search_action')}
                            className="w-full min-w-0 text-base md:text-sm"
                        />
                        <Button type="submit" variant="outline">
                            {t('inventory.search_action')}
                        </Button>
                    </form>
                    <section className="flex flex-col gap-2">
                        <h2 className="text-primary text-sm font-medium">{t('inventory.labels_products')}</h2>
                        {products.map((p) => (
                            <label key={p.id} className="flex items-center gap-2 text-sm">
                                <Checkbox checked={selected('product', p.id)} onCheckedChange={() => toggle({ ...p, kind: 'product' })} />
                                <span className="min-w-0 truncate">{p.name}</span>
                            </label>
                        ))}
                        <InventoryLoadMore
                            page={productPage}
                            href="/m/inventory/labels"
                            query={{ ...pageQuery, product_page: undefined }}
                            pageParam="product_page"
                        />
                    </section>
                    <section className="flex flex-col gap-2">
                        <h2 className="text-primary text-sm font-medium">{t('inventory.labels_warehouses')}</h2>
                        {warehouses.map((w) => (
                            <label key={w.id} className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={selected('warehouse', w.id)}
                                    onCheckedChange={() => toggle({ id: w.id, name: warehouseLabel(t, w), qrUrl: w.qrUrl, kind: 'warehouse' })}
                                />
                                <span className="min-w-0 truncate">{warehouseLabel(t, w)}</span>
                            </label>
                        ))}
                        <InventoryLoadMore
                            page={warehousePage}
                            href="/m/inventory/labels"
                            query={{ ...pageQuery, warehouse_page: undefined }}
                            pageParam="warehouse_page"
                        />
                    </section>
                    <section className="flex flex-col gap-2">
                        <h2 className="text-primary text-sm font-medium">{t('inventory.labels_assets')}</h2>
                        {assets.map((a) => (
                            <label key={a.id} className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={selected('asset', a.id)}
                                    onCheckedChange={() =>
                                        toggle({
                                            id: a.id,
                                            name: a.name,
                                            model: a.model,
                                            assetTag: a.assetTag,
                                            serialNumber: a.serialNumber,
                                            qrUrl: a.qrUrl,
                                            kind: 'asset',
                                        })
                                    }
                                />
                                <span className="min-w-0 truncate">
                                    {a.name}
                                    {a.assetTag ? ` · ${a.assetTag}` : ''}
                                </span>
                            </label>
                        ))}
                        <InventoryLoadMore
                            page={assetPage}
                            href="/m/inventory/labels"
                            query={{ ...pageQuery, asset_page: undefined }}
                            pageParam="asset_page"
                        />
                    </section>
                    <section className="flex flex-col gap-2">
                        <h2 className="text-primary text-sm font-medium">{t('inventory.labels_locations')}</h2>
                        {locations.map((l) => (
                            <label key={l.id} className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={selected('location', l.id)}
                                    onCheckedChange={() =>
                                        toggle({
                                            id: l.id,
                                            name: l.key
                                                ? locLabel(t, l.key, {
                                                      [l.key]: { key: l.key, name: l.name, icon: '', isDefault: Boolean(l.isDefault) },
                                                  })
                                                : l.name,
                                            qrUrl: l.qrUrl,
                                            kind: 'location',
                                        })
                                    }
                                />
                                <span className="min-w-0 truncate">
                                    {l.key
                                        ? locLabel(t, l.key, { [l.key]: { key: l.key, name: l.name, icon: '', isDefault: Boolean(l.isDefault) } })
                                        : l.name}
                                </span>
                            </label>
                        ))}
                        <InventoryLoadMore
                            page={locationPage}
                            href="/m/inventory/labels"
                            query={{ ...pageQuery, location_page: undefined }}
                            pageParam="location_page"
                        />
                    </section>
                    <Button type="button" className="min-h-11" disabled={items.length === 0 || !sheetFits(sheet)} onClick={() => window.print()}>
                        {t('inventory.labels_print')}
                    </Button>
                    {items.length === 0 ? <p className="text-muted-foreground text-sm">{t('inventory.labels_empty')}</p> : null}
                </div>

                <style>{`@page { size: ${sheet.pageWidth}mm ${sheet.pageHeight}mm; margin: 0; }`}</style>
                <div id="fw-label-print" data-scroll-x className="max-w-full overflow-x-auto">
                    <p className="no-print text-muted-foreground mb-2 text-xs">{t('inventory.labels_preview')}</p>
                    {pages.map((page) => (
                        <div
                            key={page.page}
                            className="fw-label-page mb-4 border"
                            style={{ width: `${sheet.pageWidth}mm`, height: `${sheet.pageHeight}mm`, maxWidth: '100%' }}
                        >
                            {page.labels.map(({ item, slot }) => (
                                <div
                                    key={`${item.id}-${slot.index}-${slot.page}`}
                                    className="fw-label"
                                    style={{
                                        left: `${slot.x}mm`,
                                        top: `${slot.y}mm`,
                                        width: `${sheet.labelWidth}mm`,
                                        height: `${sheet.labelHeight}mm`,
                                    }}
                                >
                                    <span dangerouslySetInnerHTML={{ __html: svgs[item.id] ?? '' }} />
                                    <div className="fw-label-text">
                                        <div className="fw-label-name">{item.name}</div>
                                        {showBrand && item.brand ? <div>{item.brand}</div> : null}
                                        {showPackage && item.package ? <div>{item.package}</div> : null}
                                        {item.kind === 'asset' && item.model ? <div>{item.model}</div> : null}
                                        {item.kind === 'asset' && item.assetTag ? <div>{item.assetTag}</div> : null}
                                        {showSerial && item.serialNumber ? <div>{item.serialNumber}</div> : null}
                                        {showId ? <div>{item.id.slice(-8)}</div> : null}
                                    </div>
                                </div>
                            ))}
                        </div>
                    ))}
                </div>
            </div>
        </AppLayout>
    );
}

function Field({ label, value, onChange }: { label: string; value: number; onChange: (value: string) => void }) {
    return (
        <div className="grid gap-1">
            <Label className="text-muted-foreground text-xs">{label}</Label>
            <Input value={String(value)} onChange={(e) => onChange(e.target.value)} inputMode="decimal" className="text-base md:text-sm" />
        </div>
    );
}
