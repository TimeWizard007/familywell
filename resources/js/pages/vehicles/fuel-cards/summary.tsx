import { Link } from '@inertiajs/react';
import { Lock, Users } from 'lucide-react';

import { Button } from '@/components/ui/button';
import { FuelCardMeters } from '@/components/vehicles/fuel-card-meter';
import { renewsOn, type FuelCard } from '@/lib/fuel-cards';
import { dayText, useT } from '@/lib/i18n';

import { FuelCardGlyph } from './glyph';
import { FuelCardRefuelButton, type FuelVehicleOpt } from './refuel';

export function FuelCardVisibility({ card }: { card: Pick<FuelCard, 'visibility'> }) {
    const t = useT();
    const privateCard = (card.visibility ?? 'private') === 'private';
    const Icon = privateCard ? Lock : Users;
    return (
        <span className="text-muted-foreground inline-flex items-center gap-1 text-xs">
            <Icon className="size-3.5" aria-hidden />
            {privateCard ? t('vehicles.fuel_card_private') : t('vehicles.fuel_card_shared')}
        </span>
    );
}

export function FuelCardSummary({
    card,
    vehicles = [],
    currencies = [],
    defaultCurrency,
    today,
    canExpense = true,
}: {
    card: FuelCard;
    vehicles?: FuelVehicleOpt[];
    currencies?: string[];
    defaultCurrency?: string;
    today?: string;
    canExpense?: boolean;
}) {
    const t = useT();
    const period = card.currentPeriod;
    return (
        <article className="bg-surface-card flex flex-col gap-3 rounded-2xl border p-4">
            <div className="flex items-start gap-3">
                <FuelCardGlyph card={card} />
                <div className="min-w-0 flex-1">
                    <Link href={`/m/vehicles/fuel-cards/${card.id}`} className="text-primary block truncate font-medium">
                        {card.name}
                    </Link>
                    <p className="text-muted-foreground text-xs">
                        {card.fundingSource === 'employer' ? t('vehicles.fuel_card_employer') : t('vehicles.fuel_card_personal')}
                        {period ? ` · ${dayText(period.startsOn)} – ${dayText(period.endsOn)}` : ''}
                    </p>
                    <FuelCardVisibility card={card} />
                    {period && (
                        <p className="text-muted-foreground text-xs">{t('vehicles.fuel_card_renews', { date: dayText(renewsOn(period.endsOn)) })}</p>
                    )}
                </div>
            </div>
            {period && <FuelCardMeters card={card} period={period} />}
            <div className="flex flex-wrap gap-2">
                <FuelCardRefuelButton
                    card={card}
                    vehicles={vehicles}
                    size="sm"
                    currencies={currencies}
                    defaultCurrency={defaultCurrency}
                    today={today}
                    canExpense={canExpense}
                />
                <Button asChild size="sm" variant="outline">
                    <Link href={`/m/vehicles/fuel-cards/${card.id}`}>{t('vehicles.fuel_card_history')}</Link>
                </Button>
            </div>
        </article>
    );
}
