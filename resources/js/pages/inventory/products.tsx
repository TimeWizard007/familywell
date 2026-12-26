import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Package, Plus, Search } from 'lucide-react';
import { FormEventHandler, useState } from 'react';

import InputError from '@/components/input-error';
import { InventoryLoadMore, type InventoryPageMeta } from '@/components/inventory-load-more';
import { Picker } from '@/components/picker';
import { ScanLink } from '@/components/scan-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { openNewOnArrival } from '@/lib/create-intent';
import { qtyLabel } from '@/lib/exact-qty';
import { useT } from '@/lib/i18n';
import { byKey, CANONICAL_STOCK_UNITS, catLabel, unitLabel, unitOptionLabel, warehouseLabel, type InvCategory } from '@/lib/inventory';
import { backClick } from '@/lib/nav-origin';
import type { BreadcrumbItem } from '@/types';

type ProductRow = {
    id: string;
    name: string;
    brand: string | null;
    category: string | null;
    photoUrl: string | null;
    unit: string | null;
    quantity: string | null;
    archived: boolean;
};

type WarehouseOpt = { id: number; name: string; key?: string | null };
type UnitOpt = { id: number; key: string; name: string };
type Props = {
    products: ProductRow[];
    query: string;
    archived: boolean;
    categories: InvCategory[];
    warehouses?: WarehouseOpt[];
    warehouseId?: number | null;
    page?: InventoryPageMeta;
    units?: UnitOpt[];
};

export default function InventoryProducts({ products, query, archived, categories, warehouses = [], warehouseId = null, page, units = [] }: Props) {
    const t = useT();
    const catMap = byKey(categories);
    const [adding, setAdding] = useState(openNewOnArrival);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.products_title'), href: '/m/inventory/products' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('inventory.products_title')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4">
                <Link onClick={backClick} href="/m/inventory" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.title')}
                </Link>
                <header className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="min-w-0">
                        <h1 className="font-heading text-primary text-2xl">{t('inventory.products_title')}</h1>
                        <p className="text-muted-foreground text-sm">{t('inventory.products_subtitle')}</p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <ScanLink intent="lookup" returnTo="/m/inventory/products" label={t('inventory.scan_action')} />
                        <Button type="button" onClick={() => setAdding((v) => !v)}>
                            <Plus className="size-4" /> {t('inventory.add_product')}
                        </Button>
                    </div>
                </header>

                <form method="get" action="/m/inventory/products" className="flex gap-2">
                    {archived ? <input type="hidden" name="archived" value="1" /> : null}
                    {warehouseId ? <input type="hidden" name="warehouse" value={warehouseId} /> : null}
                    <div className="relative min-w-0 flex-1">
                        <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                        <Input name="q" defaultValue={query} placeholder={t('inventory.search_products')} className="pl-9 text-base md:text-sm" />
                    </div>
                    <Button type="submit" variant="outline">
                        {t('inventory.search')}
                    </Button>
                </form>

                <div className="flex gap-2" data-scroll-x>
                    <Link
                        href="/m/inventory/products"
                        className={`rounded-full border px-3 py-1.5 text-sm ${!archived ? 'border-primary bg-accent-strong text-accent-strong-foreground' : 'border-border text-primary'}`}
                    >
                        {t('inventory.products_active')}
                    </Link>
                    <Link
                        href="/m/inventory/products?archived=1"
                        className={`rounded-full border px-3 py-1.5 text-sm ${archived ? 'border-primary bg-accent-strong text-accent-strong-foreground' : 'border-border text-primary'}`}
                    >
                        {t('inventory.products_archived')}
                    </Link>
                </div>

                {warehouses.length > 0 ? (
                    <div className="flex flex-wrap gap-2" data-scroll-x>
                        <Link
                            href={archived ? '/m/inventory/products?archived=1' : '/m/inventory/products'}
                            className={`rounded-full border px-3 py-1 text-xs ${warehouseId ? '' : 'bg-primary text-primary-foreground'}`}
                        >
                            {t('inventory.all_warehouses')}
                        </Link>
                        {warehouses.map((w) => (
                            <Link
                                key={w.id}
                                href={`/m/inventory/products?warehouse=${w.id}${archived ? '&archived=1' : ''}`}
                                className={`rounded-full border px-3 py-1 text-xs ${warehouseId === w.id ? 'bg-primary text-primary-foreground' : ''}`}
                            >
                                {warehouseLabel(t, { key: w.key, name: w.name })}
                            </Link>
                        ))}
                    </div>
                ) : null}

                {adding ? <CreateForm units={units} onDone={() => setAdding(false)} /> : null}

                {products.length === 0 ? (
                    <p className="text-muted-foreground bg-surface-card rounded-xl border px-4 py-10 text-center text-sm">
                        {t('inventory.no_products')}
                    </p>
                ) : (
                    <div className="flex flex-col gap-2">
                        {products.map((p) => (
                            <Link
                                key={p.id}
                                href={`/m/inventory/products/${p.id}`}
                                className="bg-surface-card flex items-center gap-3 rounded-xl border px-3 py-3"
                            >
                                {p.photoUrl ? (
                                    <img src={p.photoUrl} alt="" className="size-10 shrink-0 rounded-lg object-cover" />
                                ) : (
                                    <span className="bg-accent-subtle text-primary flex size-10 shrink-0 items-center justify-center rounded-lg">
                                        <Package className="size-5" />
                                    </span>
                                )}
                                <span className="min-w-0 flex-1">
                                    <span className="text-primary block truncate text-sm font-medium">{p.name}</span>
                                    <span className="text-muted-foreground block truncate text-xs">
                                        {[
                                            p.brand,
                                            p.category ? catLabel(t, p.category, catMap) : null,
                                            p.quantity == null
                                                ? t('inventory.qty_unknown')
                                                : `${qtyLabel(p.quantity, t('inventory.qty_unknown'))}${p.unit ? ` ${unitLabel(t, p.unit)}` : ''}`,
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </span>
                                </span>
                            </Link>
                        ))}
                    </div>
                )}
                <InventoryLoadMore
                    page={page}
                    href="/m/inventory/products"
                    query={{ q: query, archived: archived ? 1 : undefined, warehouse: warehouseId }}
                />
            </div>
        </AppLayout>
    );
}

function CreateForm({ units, onDone }: { units: UnitOpt[]; onDone: () => void }) {
    const t = useT();
    const form = useForm({ name: '', stock_unit: 'pieces', min_quantity: '0', tracking_mode: 'consumable', model: '', auto_replenish: true });
    const sourceUnits = units.length > 0 ? units : CANONICAL_STOCK_UNITS.map((key) => ({ id: 0, key, name: key }));
    const unitOptions = sourceUnits
        .filter((unit) => (CANONICAL_STOCK_UNITS as readonly string[]).includes(unit.key) || unit.key === form.data.stock_unit)
        .map((unit) => ({
            value: unit.key,
            label: unitOptionLabel(t, unit),
        }));
    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            stock_unit: data.tracking_mode === 'asset' ? 'pieces' : data.stock_unit,
            auto_replenish: data.tracking_mode === 'consumable' ? data.auto_replenish : false,
        }));
        form.post(route('inventory.products.store'), { onSuccess: onDone });
    };
    return (
        <form onSubmit={submit} className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
            <Label htmlFor="product-name">{t('inventory.name_label')}</Label>
            <Input
                id="product-name"
                value={form.data.name}
                onChange={(e) => form.setData('name', e.target.value)}
                maxLength={255}
                autoFocus
                className="text-base md:text-sm"
            />
            <InputError message={form.errors.name} />
            <Label>{t('inventory.tracking_mode')}</Label>
            <div className="flex flex-col gap-2">
                {(['consumable', 'durable', 'asset'] as const).map((mode) => (
                    <button
                        key={mode}
                        type="button"
                        onClick={() => form.setData('tracking_mode', mode)}
                        className={`rounded-xl border px-3 py-2 text-left ${form.data.tracking_mode === mode ? 'border-primary bg-accent-subtle' : 'border-border'}`}
                    >
                        <span className="text-primary block text-sm font-medium">{t(`inventory.tracking_${mode}`)}</span>
                        <span className="text-muted-foreground block text-xs">{t(`inventory.tracking_${mode}_help`)}</span>
                    </button>
                ))}
            </div>
            <InputError message={form.errors.tracking_mode} />
            {form.data.tracking_mode !== 'asset' ? (
                <>
                    <Label htmlFor="product-unit">{t('inventory.stock_unit_label')}</Label>
                    <Picker
                        id="product-unit"
                        searchable={false}
                        fallbackIcon={Package}
                        options={unitOptions}
                        selected={[form.data.stock_unit]}
                        onChange={(v) => form.setData('stock_unit', v[0] ?? 'pieces')}
                    />
                </>
            ) : (
                <p className="text-muted-foreground text-xs">{t('inventory.asset_register_after_create')}</p>
            )}
            {form.data.tracking_mode !== 'consumable' ? (
                <>
                    <Label htmlFor="product-model">{t('inventory.model_label')}</Label>
                    <Input
                        id="product-model"
                        value={form.data.model}
                        onChange={(e) => form.setData('model', e.target.value)}
                        className="text-base md:text-sm"
                    />
                </>
            ) : null}
            <Button type="submit" disabled={form.processing || form.data.name.trim() === ''}>
                {t('inventory.save')}
            </Button>
        </form>
    );
}
