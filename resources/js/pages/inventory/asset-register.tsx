import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, MapPin, Package, Warehouse } from 'lucide-react';
import { FormEventHandler } from 'react';

import InputError from '@/components/input-error';
import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { locLabel, warehouseLabel, type InvLocation } from '@/lib/inventory';
import type { BreadcrumbItem } from '@/types';

type ProductOpt = { id: string; name: string; brand: string | null; model: string | null; defaultLocationId: number | null };
type Loc = InvLocation & { id: number };
type WarehouseOpt = { id: number; name: string; key?: string | null };

export default function InventoryAssetRegister({
    products,
    locations,
    warehouses,
}: {
    products: ProductOpt[];
    locations: Loc[];
    warehouses: WarehouseOpt[];
    categories: { key: string; name: string }[];
    familyId?: number;
}) {
    const t = useT();
    const params = new URLSearchParams(typeof window === 'undefined' ? '' : window.location.search);
    const initialProduct = params.get('product') ?? products[0]?.id ?? '';
    const initialLocation = String(products.find((p) => p.id === initialProduct)?.defaultLocationId ?? locations[0]?.id ?? '');
    const initialWarehouse = String(locations.find((l) => String(l.id) === initialLocation)?.warehouseId ?? warehouses[0]?.id ?? '');
    const form = useForm({
        product_id: initialProduct,
        name: '',
        brand: '',
        model: '',
        location_id: initialLocation,
        warehouse_id: initialWarehouse,
        count: '1',
        asset_name: '',
        asset_tag: '',
        serial_number: '',
        condition: '',
        notes: '',
        category_contract: 'canonical',
    });
    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            product_id: data.product_id || null,
            location_id: Number(data.location_id),
            warehouse_id: data.warehouse_id ? Number(data.warehouse_id) : null,
            count: Number(data.count || 1),
            condition: data.condition || null,
        }));
        form.post(route('inventory.assets.store'));
    };
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.assets_title'), href: '/m/inventory/assets' },
        { title: t('inventory.register_asset'), href: '/m/inventory/assets/register' },
    ];
    const visibleLocations = locations.filter((l) => !form.data.warehouse_id || String(l.warehouseId ?? '') === form.data.warehouse_id);
    const selectedProduct = products.find((p) => p.id === form.data.product_id);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('inventory.register_asset')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4 pb-24">
                <Link href="/m/inventory/assets" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.assets_title')}
                </Link>
                <h1 className="font-heading text-primary text-2xl">{t('inventory.register_asset')}</h1>
                <form onSubmit={submit} className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                    <Label htmlFor="asset-product">{t('inventory.products_title')}</Label>
                    <Picker
                        id="asset-product"
                        fallbackIcon={Package}
                        options={[
                            { value: '', label: t('inventory.asset_new_product') },
                            ...products.map((p) => ({
                                value: p.id,
                                label: p.name,
                                hint: [p.brand, p.model].filter(Boolean).join(' · ') || undefined,
                            })),
                        ]}
                        selected={[form.data.product_id]}
                        onChange={(v) => {
                            const id = v[0] ?? '';
                            const product = products.find((p) => p.id === id);
                            const locationId = String(product?.defaultLocationId ?? form.data.location_id);
                            const warehouseId = String(locations.find((l) => String(l.id) === locationId)?.warehouseId ?? form.data.warehouse_id);
                            form.setData({ ...form.data, product_id: id, location_id: locationId, warehouse_id: warehouseId });
                        }}
                    />
                    {selectedProduct ? (
                        <p className="text-muted-foreground text-xs">
                            {[selectedProduct.name, selectedProduct.brand, selectedProduct.model].filter(Boolean).join(' · ')}
                        </p>
                    ) : null}
                    {form.data.product_id === '' ? (
                        <>
                            <Label htmlFor="new-product-name">{t('inventory.name_label')}</Label>
                            <Input
                                id="new-product-name"
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                className="text-base md:text-sm"
                            />
                            <InputError message={form.errors.name} />
                            <Label htmlFor="new-product-brand">{t('inventory.brand_label')}</Label>
                            <Input
                                id="new-product-brand"
                                value={form.data.brand}
                                onChange={(e) => form.setData('brand', e.target.value)}
                                className="text-base md:text-sm"
                            />
                            <Label htmlFor="new-product-model">{t('inventory.model_label')}</Label>
                            <Input
                                id="new-product-model"
                                value={form.data.model}
                                onChange={(e) => form.setData('model', e.target.value)}
                                className="text-base md:text-sm"
                            />
                        </>
                    ) : null}
                    <Label htmlFor="asset-warehouse">{t('inventory.view_warehouses')}</Label>
                    <Picker
                        id="asset-warehouse"
                        fallbackIcon={Warehouse}
                        options={warehouses.map((w) => ({ value: String(w.id), label: warehouseLabel(t, w) }))}
                        selected={[form.data.warehouse_id]}
                        onChange={(v) => {
                            const warehouseId = v[0] ?? '';
                            const first = locations.find((l) => String(l.warehouseId ?? '') === warehouseId);
                            form.setData({ ...form.data, warehouse_id: warehouseId, location_id: first ? String(first.id) : form.data.location_id });
                        }}
                    />
                    <Label htmlFor="asset-location">{t('inventory.location_label')}</Label>
                    <Picker
                        id="asset-location"
                        fallbackIcon={MapPin}
                        options={visibleLocations.map((l) => ({
                            value: String(l.id),
                            label: locLabel(t, l.key, Object.fromEntries(locations.map((row) => [row.key, row]))),
                        }))}
                        selected={[form.data.location_id]}
                        onChange={(v) => form.setData('location_id', v[0] ?? '')}
                    />
                    <InputError message={form.errors.location_id} />
                    <Label htmlFor="asset-count">{t('inventory.asset_count')}</Label>
                    <Input
                        id="asset-count"
                        value={form.data.count}
                        onChange={(e) => form.setData('count', e.target.value)}
                        inputMode="numeric"
                        className="text-base md:text-sm"
                    />
                    <Label htmlFor="asset-friendly">{t('inventory.asset_name')}</Label>
                    <Input
                        id="asset-friendly"
                        value={form.data.asset_name}
                        onChange={(e) => form.setData('asset_name', e.target.value)}
                        className="text-base md:text-sm"
                    />
                    {Number(form.data.count) === 1 ? (
                        <>
                            <Label htmlFor="asset-serial">{t('inventory.serial_number')}</Label>
                            <Input
                                id="asset-serial"
                                value={form.data.serial_number}
                                onChange={(e) => form.setData('serial_number', e.target.value)}
                                className="text-base md:text-sm"
                            />
                            <InputError message={form.errors.serial_number} />
                            <Label htmlFor="asset-tag">{t('inventory.asset_tag')}</Label>
                            <Input
                                id="asset-tag"
                                value={form.data.asset_tag}
                                onChange={(e) => form.setData('asset_tag', e.target.value)}
                                className="text-base md:text-sm"
                            />
                            <InputError message={form.errors.asset_tag} />
                        </>
                    ) : (
                        <p className="text-muted-foreground text-xs">{t('inventory.asset_identical_help')}</p>
                    )}
                    <Label htmlFor="asset-condition">{t('inventory.asset_condition')}</Label>
                    <Picker
                        id="asset-condition"
                        searchable={false}
                        fallbackIcon={Package}
                        options={[
                            { value: '', label: t('inventory.asset_condition_optional') },
                            ...['new', 'good', 'fair', 'poor', 'broken'].map((c) => ({ value: c, label: t(`inventory.asset_condition_${c}`) })),
                        ]}
                        selected={[form.data.condition]}
                        onChange={(v) => form.setData('condition', v[0] ?? '')}
                    />
                    <Label htmlFor="asset-notes">{t('inventory.notes_label')}</Label>
                    <Input
                        id="asset-notes"
                        value={form.data.notes}
                        onChange={(e) => form.setData('notes', e.target.value)}
                        className="text-base md:text-sm"
                    />
                    <Button type="submit" disabled={form.processing}>
                        {t('inventory.register_asset')}
                    </Button>
                </form>
            </div>
        </AppLayout>
    );
}
