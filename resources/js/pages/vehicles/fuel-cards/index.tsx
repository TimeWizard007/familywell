import { Head, Link } from '@inertiajs/react';
import { CreditCard, Plus } from 'lucide-react';

import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import { type FuelCard } from '@/lib/fuel-cards';
import { useT } from '@/lib/i18n';
import type { BreadcrumbItem } from '@/types';

import { FuelCardSummary } from './summary';

type Props = {
    cards: FuelCard[];
    canManage?: boolean;
    canCreate?: boolean;
    vehicles?: { id: number; name: string }[];
    currencies?: string[];
    defaultCurrency?: string;
    today?: string;
    canExpense?: boolean;
};

export default function FuelCardsIndex({
    cards,
    canManage = false,
    canCreate,
    vehicles = [],
    currencies = [],
    defaultCurrency,
    today,
    canExpense = true,
}: Props) {
    const showAdd = canCreate ?? canManage;
    const t = useT();
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('vehicles.title'), href: '/m/vehicles' },
        { title: t('vehicles.fuel_cards'), href: '/m/vehicles/fuel-cards' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('vehicles.fuel_cards')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4">
                <header className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-56 flex-1">
                        <h1 className="font-heading text-primary text-2xl">{t('vehicles.fuel_cards')}</h1>
                        <p className="text-muted-foreground text-sm">{t('vehicles.fuel_cards_subtitle')}</p>
                    </div>
                    <div className="flex shrink-0 flex-wrap gap-2">
                        <Button asChild variant="outline">
                            <Link href="/m/vehicles/fuel-conversions">{t('vehicles.fuel_conversions')}</Link>
                        </Button>
                        {showAdd && (
                            <Button asChild>
                                <Link href="/m/vehicles/fuel-cards/new">
                                    <Plus className="size-4" /> {t('vehicles.fuel_card_add')}
                                </Link>
                            </Button>
                        )}
                    </div>
                </header>
                {cards.length === 0 ? (
                    <div className="text-muted-foreground bg-surface-card flex flex-col items-center gap-2 rounded-2xl border px-4 py-10 text-center">
                        <CreditCard className="size-8 opacity-40" />
                        <p className="text-primary font-medium">{t('vehicles.fuel_cards_empty')}</p>
                    </div>
                ) : (
                    <div className="flex flex-col gap-3">
                        {cards.map((card) => (
                            <FuelCardSummary
                                key={card.id}
                                card={card}
                                vehicles={vehicles}
                                currencies={currencies}
                                defaultCurrency={defaultCurrency}
                                today={today}
                                canExpense={canExpense}
                            />
                        ))}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
