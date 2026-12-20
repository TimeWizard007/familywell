import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Package, Plus, Search } from 'lucide-react';
import { FormEventHandler, useState } from 'react';

import InputError from '@/components/input-error';
import { ScanLink } from '@/components/scan-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { qtyLabel } from '@/lib/exact-qty';
import { useT } from '@/lib/i18n';
import { byKey, catLabel, type InvCategory } from '@/lib/inventory';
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

type Props = { products: ProductRow[]; query: string; archived: boolean; categories: InvCategory[] };

export default function InventoryProducts({ products, query, archived, categories }: Props) {
    const t = useT();
    const catMap = byKey(categories);
    const [adding, setAdding] = useState(false);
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

                {adding ? <CreateForm onDone={() => setAdding(false)} /> : null}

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
                                            qtyLabel(p.quantity, t('inventory.qty_unknown')),
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </span>
                                </span>
                            </Link>
                        ))}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}

function CreateForm({ onDone }: { onDone: () => void }) {
    const t = useT();
    const form = useForm({ name: '', stock_unit: 'pieces', min_quantity: '0' });
    const submit: FormEventHandler = (e) => {
        e.preventDefault();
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
                className="text-base md:text-sm"
            />
            <InputError message={form.errors.name} />
            <Button type="submit" disabled={form.processing || form.data.name.trim() === ''}>
                {t('inventory.save')}
            </Button>
        </form>
    );
}
