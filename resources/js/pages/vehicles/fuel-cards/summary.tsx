import { Link } from '@inertiajs/react';

import { FuelCardMeters } from '@/components/vehicles/fuel-card-meter';
import { Button } from '@/components/ui/button';
import { renewsOn, type FuelCard } from '@/lib/fuel-cards';
import { dayText, useT } from '@/lib/i18n';

import { FuelCardGlyph } from './glyph';

export function FuelCardSummary({ card }: { card: FuelCard }) {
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
                    {period && (
                        <p className="text-muted-foreground text-xs">
                            {t('vehicles.fuel_card_renews', { date: dayText(renewsOn(period.endsOn)) })}
                        </p>
                    )}
                </div>
            </div>
            {period && <FuelCardMeters card={card} period={period} />}
            <div className="flex flex-wrap gap-2">
                <Button asChild size="sm">
                    <Link href={quickAddHref(card)}>{t('vehicles.fuel_card_quick_add')}</Link>
                </Button>
                <Button asChild size="sm" variant="outline">
                    <Link href={`/m/vehicles/fuel-cards/${card.id}`}>{t('vehicles.fuel_card_history')}</Link>
                </Button>
            </div>
        </article>
    );
}

export function quickAddHref(card: FuelCard): string {
    if (card.vehicleId) return `/m/vehicles/${card.vehicleId}/fuel?card=${card.id}`;
    return `/m/vehicles/fuel-cards/${card.id}`;
}
