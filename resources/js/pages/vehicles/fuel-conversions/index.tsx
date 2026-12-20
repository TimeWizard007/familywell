import { Head, Link, router } from '@inertiajs/react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { moneyMinor } from '@/lib/fuel-cards';
import { dayText, useT } from '@/lib/i18n';
import type { BreadcrumbItem } from '@/types';

type Conversion = {
    id: number;
    status: string;
    spendId: number;
    fuelCardId: number;
    spend: {
        id: number;
        amount: number;
        currency: string;
        date: string | null;
        note: string | null;
        store: string | null;
        householdExcluded: boolean;
    } | null;
};

export default function FuelConversionsIndex({ conversions }: { conversions: Conversion[] }) {
    const t = useT();
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('vehicles.title'), href: '/m/vehicles' },
        { title: t('vehicles.fuel_cards'), href: '/m/vehicles/fuel-cards' },
        { title: t('vehicles.fuel_conversions'), href: '/m/vehicles/fuel-conversions' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('vehicles.fuel_conversions')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4">
                <header className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h1 className="font-heading text-primary text-2xl">{t('vehicles.fuel_conversions')}</h1>
                        <p className="text-muted-foreground text-sm">{t('vehicles.fuel_conversions_subtitle')}</p>
                    </div>
                    <Button asChild>
                        <Link href="/m/vehicles/fuel-conversions/new">{t('vehicles.fuel_conversion_start')}</Link>
                    </Button>
                </header>
                {conversions.length === 0 ? (
                    <p className="text-muted-foreground text-sm">{t('vehicles.fuel_conversions_empty')}</p>
                ) : (
                    <ul className="flex flex-col gap-2">
                        {conversions.map((row) => (
                            <li key={row.id} className="bg-surface-card flex flex-col gap-2 rounded-xl border p-3">
                                <div className="flex justify-between gap-2 text-sm">
                                    <span className="min-w-0 truncate">{row.spend?.note || row.spend?.store || `#${row.spendId}`}</span>
                                    <span className="shrink-0 tabular-nums">{row.spend ? moneyMinor(row.spend.amount, row.spend.currency) : ''}</span>
                                </div>
                                <p className="text-muted-foreground text-xs">
                                    {row.spend?.date ? dayText(row.spend.date) : ''} · {row.status === 'reversed' ? t('vehicles.fuel_conversion_status_reversed') : t('vehicles.fuel_conversion_status_converted')}
                                    {row.spend?.householdExcluded ? ` · ${t('vehicles.fuel_conversion_hidden_spend')}` : ''}
                                </p>
                                {row.status === 'converted' && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => {
                                            if (confirm(t('vehicles.fuel_conversion_reverse_confirm'))) {
                                                router.post(`/m/vehicles/fuel-conversions/${row.id}/reverse`);
                                            }
                                        }}
                                    >
                                        {t('vehicles.fuel_conversion_reverse')}
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </AppLayout>
    );
}
