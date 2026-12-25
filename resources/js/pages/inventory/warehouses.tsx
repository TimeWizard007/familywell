import { openNewOnArrival } from '@/lib/create-intent';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, ChevronDown, ChevronUp, Plus, Warehouse } from 'lucide-react';
import { FormEventHandler, useEffect, useRef } from 'react';

import InputError from '@/components/input-error';
import { LucideIcon } from '@/components/lucide-icon';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { warehouseLabel } from '@/lib/inventory';
import { useInventoryRealtime } from '@/lib/inventory-realtime';
import { backClick } from '@/lib/nav-origin';
import type { BreadcrumbItem } from '@/types';

type WarehouseRow = {
    id: number;
    publicId: string;
    key: string | null;
    name: string;
    icon: string;
    color: string;
    isDefault: boolean;
    archived: boolean;
    locationCount: number;
    productCount: number;
    attention: number;
    href: string;
};

export default function InventoryWarehouses({
    warehouses,
    archived,
    canManage,
    familyId,
}: {
    warehouses: WarehouseRow[];
    archived: boolean;
    canManage: boolean;
    familyId?: number;
}) {
    const t = useT();
    useInventoryRealtime(familyId);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.warehouses_title'), href: '/m/inventory/warehouses' },
    ];

    const move = (index: number, direction: -1 | 1) => {
        const next = index + direction;
        if (next < 0 || next >= warehouses.length) return;
        const ids = warehouses.map((w) => w.id);
        [ids[index], ids[next]] = [ids[next], ids[index]];
        router.post(route('inventory.warehouses.reorder'), { ids });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('inventory.warehouses_title')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4 pb-24">
                <Link onClick={backClick} href="/m/inventory" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.title')}
                </Link>
                <header className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div className="min-w-0">
                        <h1 className="font-heading text-primary text-2xl">{t('inventory.warehouses_title')}</h1>
                        <p className="text-muted-foreground text-sm">{t('inventory.warehouses_subtitle')}</p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button type="button" variant="outline" asChild>
                            <Link href={archived ? '/m/inventory/warehouses' : '/m/inventory/warehouses?archived=1'}>
                                {archived ? t('inventory.warehouses_active') : t('inventory.warehouses_archived')}
                            </Link>
                        </Button>
                        <Button type="button" variant="outline" asChild>
                            <Link href="/m/inventory/locations">{t('inventory.view_locations')}</Link>
                        </Button>
                    </div>
                </header>
                {canManage && !archived ? <AddWarehouse /> : null}
                {warehouses.length === 0 ? (
                    <p className="text-muted-foreground bg-surface-card rounded-xl border px-4 py-10 text-center text-sm">
                        {t('inventory.no_warehouses')}
                    </p>
                ) : (
                    <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                        {warehouses.map((w, index) => (
                            <div key={w.id} className="bg-surface-card flex items-start gap-3 rounded-xl border p-4">
                                <Link href={w.href} className="flex min-w-0 flex-1 items-start gap-3">
                                    <span
                                        className="flex size-10 shrink-0 items-center justify-center rounded-lg"
                                        style={{ background: `${w.color}22`, color: w.color }}
                                    >
                                        <LucideIcon name={w.icon} className="size-5" fallback={<Warehouse className="size-5" />} />
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="flex items-center gap-2">
                                            <span className="truncate font-medium">{warehouseLabel(t, w)}</span>
                                            {w.isDefault ? (
                                                <span className="text-muted-foreground text-xs">{t('inventory.warehouse_default')}</span>
                                            ) : null}
                                        </span>
                                        <span className="text-muted-foreground block text-xs leading-snug">
                                            {t('inventory.warehouse_summary', {
                                                products: w.productCount,
                                                locations: w.locationCount,
                                                attention: w.attention,
                                            })}
                                        </span>
                                    </span>
                                </Link>
                                {canManage && !archived ? (
                                    <span className="flex shrink-0 flex-col">
                                        <button
                                            type="button"
                                            aria-label={t('inventory.warehouse_move_up')}
                                            disabled={index === 0}
                                            onClick={() => move(index, -1)}
                                            className="text-muted-foreground hover:text-primary flex size-8 items-center justify-center disabled:opacity-30"
                                        >
                                            <ChevronUp className="size-4" />
                                        </button>
                                        <button
                                            type="button"
                                            aria-label={t('inventory.warehouse_move_down')}
                                            disabled={index === warehouses.length - 1}
                                            onClick={() => move(index, 1)}
                                            className="text-muted-foreground hover:text-primary flex size-8 items-center justify-center disabled:opacity-30"
                                        >
                                            <ChevronDown className="size-4" />
                                        </button>
                                    </span>
                                ) : null}
                            </div>
                        ))}
                    </div>
                )}
                {canManage ? null : <p className="text-muted-foreground text-xs">{t('inventory.manage_hint_admins')}</p>}
            </div>
        </AppLayout>
    );
}

function AddWarehouse() {
    const t = useT();
    const form = useForm({ name: '', description: '' });
    const nameRef = useRef<HTMLInputElement>(null);
    useEffect(() => {
        if (openNewOnArrival()) nameRef.current?.focus();
    }, []);
    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        form.post(route('inventory.warehouses.store'), { onSuccess: () => form.reset() });
    };
    return (
        <form onSubmit={submit} className="bg-surface-card flex flex-col gap-2 rounded-xl border p-4">
            <Label htmlFor="inv-wh-name">{t('inventory.add_warehouse')}</Label>
            <div className="flex flex-col gap-2 sm:flex-row">
                <Input
                    id="inv-wh-name"
                    ref={nameRef}
                    value={form.data.name}
                    onChange={(e) => form.setData('name', e.target.value)}
                    placeholder={t('inventory.warehouse_name_placeholder')}
                    maxLength={80}
                    className="text-base md:text-sm"
                />
                <Button type="submit" disabled={form.processing || form.data.name.trim() === ''}>
                    <Plus className="size-4" /> {t('common.add')}
                </Button>
            </div>
            <InputError message={form.errors.name} />
        </form>
    );
}
