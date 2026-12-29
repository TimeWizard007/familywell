import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, ChevronDown, MapPin, Package, Plus, Search, Warehouse } from 'lucide-react';
import { FormEventHandler, useEffect, useMemo, useState } from 'react';

import InputError from '@/components/input-error';
import { RequiredMark } from '@/components/required-mark';
import { InventoryLoadMore, type InventoryPageMeta } from '@/components/inventory-load-more';
import { ProductNameSuggest, type ProductSuggestion } from '@/components/product-name-suggest';
import { Picker } from '@/components/picker';
import { ScanLink } from '@/components/scan-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { openNewOnArrival } from '@/lib/create-intent';
import { qtyLabel } from '@/lib/exact-qty';
import { useT } from '@/lib/i18n';
import {
    byKey,
    CANONICAL_STOCK_UNITS,
    catLabel,
    createUnitLabel,
    locLabel,
    unitLabel,
    warehouseLabel,
    type InvCategory,
    type InvLocation,
} from '@/lib/inventory';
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
type LocationOpt = InvLocation & { id: number };
type UnitOpt = { id: number; key: string; name: string };
type Props = {
    products: ProductRow[];
    query: string;
    archived: boolean;
    categories: InvCategory[];
    warehouses?: WarehouseOpt[];
    locations?: LocationOpt[];
    warehouseId?: number | null;
    page?: InventoryPageMeta;
    units?: UnitOpt[];
    canManage?: boolean;
    status?: string | null;
};

export default function InventoryProducts({
    products,
    query,
    archived,
    categories,
    warehouses = [],
    locations = [],
    warehouseId = null,
    page,
    units = [],
    canManage = false,
    status = null,
}: Props) {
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
                {status ? (
                    <p role="status" className="text-primary text-sm">
                        {status}
                    </p>
                ) : null}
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

                {adding ? (
                    <CreateForm
                        categories={categories}
                        warehouses={warehouses}
                        locations={locations}
                        units={units}
                        canManage={canManage}
                        onDone={() => setAdding(false)}
                    />
                ) : null}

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

function CreateForm({
    categories,
    warehouses,
    locations,
    units,
    canManage,
    onDone,
}: {
    categories: InvCategory[];
    warehouses: WarehouseOpt[];
    locations: LocationOpt[];
    units: UnitOpt[];
    canManage: boolean;
    onDone: () => void;
}) {
    const t = useT();
    const [cats, setCats] = useState(categories);
    const [categoryError, setCategoryError] = useState<string | null>(null);
    useEffect(() => {
        setCats(categories);
    }, [categories]);
    const catMap = byKey(cats);
    const locMap = byKey(locations);
    const defaultWarehouse = warehouses.find((w) => w.key === 'home') ?? warehouses[0];
    const defaultLocation = locations.find((l) => l.warehouseId === defaultWarehouse?.id) ?? locations[0];
    const form = useForm({
        name: '',
        category: '',
        quantity: '1',
        stock_unit: 'pieces',
        warehouse_id: defaultWarehouse ? String(defaultWarehouse.id) : '',
        default_location_id: defaultLocation ? String(defaultLocation.id) : '',
        min_quantity: '0',
        tracking_mode: 'consumable',
        model: '',
        auto_replenish: true,
        category_contract: 'canonical',
        update_remembered_category: false,
    });
    const [rememberedCategory, setRememberedCategory] = useState<string | null>(null);
    const applySuggestion = (suggestion: ProductSuggestion) => {
        const known = cats.find((c) => c.key === suggestion.category && !c.archived);
        form.setData({
            ...form.data,
            name: suggestion.name,
            category: known && (form.data.category === '' || form.data.category === rememberedCategory) ? known.key : form.data.category,
            update_remembered_category: false,
        });
        setRememberedCategory(suggestion.category);
    };
    const [trackingOpen, setTrackingOpen] = useState(false);
    const sourceUnits = units.length > 0 ? units : CANONICAL_STOCK_UNITS.map((key) => ({ id: 0, key, name: key }));
    const unitOptions = sourceUnits
        .filter((unit) => (CANONICAL_STOCK_UNITS as readonly string[]).includes(unit.key) || unit.key === form.data.stock_unit)
        .map((unit) => ({
            value: unit.key,
            label: createUnitLabel(t, unit.key, form.data.quantity),
        }));
    const visibleLocations = useMemo(
        () => locations.filter((location) => !form.data.warehouse_id || String(location.warehouseId ?? '') === form.data.warehouse_id),
        [locations, form.data.warehouse_id],
    );
    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            category: data.category || null,
            quantity: data.tracking_mode === 'asset' ? null : data.quantity.replace(',', '.'),
            stock_unit: data.tracking_mode === 'asset' ? 'pieces' : data.stock_unit,
            warehouse_id: data.warehouse_id ? Number(data.warehouse_id) : null,
            default_location_id: data.default_location_id ? Number(data.default_location_id) : null,
            auto_replenish: data.tracking_mode === 'consumable' ? data.auto_replenish : false,
            update_remembered_category: data.update_remembered_category,
        }));
        form.post(route('inventory.products.store'), { onSuccess: onDone });
    };
    return (
        <form onSubmit={submit} className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
            <Label htmlFor="product-name">
                {t('inventory.name_label')}
                <RequiredMark />
            </Label>
            <ProductNameSuggest
                id="product-name"
                value={form.data.name}
                endpoint="/m/inventory/products/suggestions"
                maxLength={255}
                autoFocus
                onChange={(name) => form.setData({ ...form.data, name, update_remembered_category: false })}
                onPick={applySuggestion}
                onExactMatch={applySuggestion}
            />
            <InputError message={form.errors.name} />
            <Label htmlFor="product-category">{t('inventory.category_label')}</Label>
            <Picker
                id="product-category"
                searchable
                fallbackIcon={Package}
                options={[
                    { value: '', label: t('inventory.no_category') },
                    ...cats.filter((c) => !c.archived).map((c) => ({ value: c.key, label: catLabel(t, c.key, catMap) })),
                ]}
                selected={[form.data.category]}
                onChange={(v) => form.setData({ ...form.data, category: v[0] ?? '', update_remembered_category: false })}
                createActionLabel={canManage ? t('inventory.add_category') : undefined}
                onCreate={
                    canManage
                        ? (name) =>
                              new Promise<string | null>((resolve) => {
                                  setCategoryError(null);
                                  router.post(
                                      route('inventory.categories.store'),
                                      { name },
                                      {
                                          preserveScroll: true,
                                          preserveState: true,
                                          onSuccess: (page) => {
                                              const next = ((page.props as { categories?: InvCategory[] }).categories ?? []) as InvCategory[];
                                              setCats(next.length ? next : cats);
                                              const match =
                                                  next.find((c) => c.name === name) ?? next.find((c) => catLabel(t, c.key, byKey(next)) === name);
                                              resolve(match?.key ?? null);
                                          },
                                          onError: (errors) => {
                                              setCategoryError(typeof errors.name === 'string' ? errors.name : t('inventory.add_category'));
                                              resolve(null);
                                          },
                                      },
                                  );
                              })
                        : undefined
                }
            />
            <InputError message={form.errors.category || categoryError || undefined} />
            {rememberedCategory && form.data.category !== rememberedCategory ? (
                <label className="flex items-start gap-2 text-sm">
                    <Checkbox
                        checked={form.data.update_remembered_category}
                        onCheckedChange={(checked) => form.setData('update_remembered_category', checked === true)}
                    />
                    <span>{t('inventory.update_remembered_category')}</span>
                </label>
            ) : null}
            {form.data.tracking_mode !== 'asset' ? (
                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <Label htmlFor="product-quantity">{t('inventory.quantity_label')}</Label>
                        <Input
                            id="product-quantity"
                            value={form.data.quantity}
                            onChange={(e) => form.setData('quantity', e.target.value)}
                            inputMode="decimal"
                            className="text-base md:text-sm"
                        />
                        <InputError message={form.errors.quantity} />
                    </div>
                    <div>
                        <Label htmlFor="product-unit">{t('inventory.stock_unit_label')}</Label>
                        <Picker
                            id="product-unit"
                            searchable={false}
                            fallbackIcon={Package}
                            options={unitOptions}
                            selected={[form.data.stock_unit]}
                            onChange={(v) => form.setData('stock_unit', v[0] ?? 'pieces')}
                        />
                        <InputError message={form.errors.stock_unit} />
                    </div>
                    <p className="text-muted-foreground text-xs sm:col-span-2">
                        {form.data.quantity.trim() === ''
                            ? t('inventory.qty_unknown')
                            : `${form.data.quantity} ${createUnitLabel(t, form.data.stock_unit, form.data.quantity)}`}
                    </p>
                </div>
            ) : (
                <p className="text-muted-foreground text-xs">{t('inventory.asset_register_after_create')}</p>
            )}
            {warehouses.length > 0 ? (
                <>
                    <Label htmlFor="product-warehouse">{t('inventory.warehouse_label')}</Label>
                    <Picker
                        id="product-warehouse"
                        searchable={false}
                        fallbackIcon={Warehouse}
                        options={warehouses.map((w) => ({ value: String(w.id), label: warehouseLabel(t, w) }))}
                        selected={[form.data.warehouse_id]}
                        onChange={(v) => {
                            const warehouseId = v[0] ?? '';
                            const first = locations.find((l) => String(l.warehouseId ?? '') === warehouseId);
                            form.setData({
                                ...form.data,
                                warehouse_id: warehouseId,
                                default_location_id: first ? String(first.id) : '',
                            });
                        }}
                    />
                    <InputError message={form.errors.warehouse_id} />
                </>
            ) : null}
            {visibleLocations.length > 0 ? (
                <>
                    <Label htmlFor="product-location">{t('inventory.location_label')}</Label>
                    <Picker
                        id="product-location"
                        searchable
                        fallbackIcon={MapPin}
                        options={visibleLocations.map((location) => ({
                            value: String(location.id),
                            label: locLabel(t, location.key, locMap),
                        }))}
                        selected={[form.data.default_location_id]}
                        onChange={(v) => form.setData('default_location_id', v[0] ?? '')}
                    />
                    <InputError message={form.errors.default_location_id} />
                </>
            ) : null}
            <Collapsible open={trackingOpen} onOpenChange={setTrackingOpen}>
                <CollapsibleTrigger asChild>
                    <button
                        type="button"
                        className="border-border flex min-h-11 w-full items-center justify-between rounded-xl border px-3 py-2 text-left"
                    >
                        <span>
                            <span className="text-primary block text-sm font-medium">{t('inventory.tracking_advanced')}</span>
                            <span className="text-muted-foreground block text-xs">{t(`inventory.tracking_${form.data.tracking_mode}`)}</span>
                        </span>
                        <ChevronDown className={`size-4 shrink-0 transition-transform ${trackingOpen ? 'rotate-180' : ''}`} />
                    </button>
                </CollapsibleTrigger>
                <CollapsibleContent className="flex flex-col gap-2 pt-2">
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
                    <InputError message={form.errors.tracking_mode} />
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
                </CollapsibleContent>
            </Collapsible>
            <Button type="submit" disabled={form.processing || form.data.name.trim() === ''}>
                {t('inventory.save_product')}
            </Button>
        </form>
    );
}
