import {
    axisPercent,
    axisTone,
    formatLocalePercent,
    moneyMinor,
    statusLabel,
    toneClass,
    volumeTextCard,
    type FuelCard,
    type FuelCardPeriod,
} from '@/lib/fuel-cards';
import { useT } from '@/lib/i18n';

export function FuelCardMeters({ card, period }: { card: FuelCard; period: FuelCardPeriod }) {
    const t = useT();
    const showMoney = period.moneyAvailableMinor != null || period.moneyUsedMinor > 0;
    const showVolume = period.volumeAvailableNl != null || period.volumeUsedNl > 0;
    return (
        <div className="flex flex-col gap-3">
            {showMoney && (
                <AxisMeter
                    label={t('vehicles.fuel_card_axis_money')}
                    usedLabel={moneyMinor(period.moneyUsedMinor, card.currency)}
                    remainingLabel={
                        period.moneyRemainingMinor == null
                            ? t('vehicles.fuel_card_no_money_limit')
                            : period.moneyRemainingMinor < 0
                              ? t('vehicles.fuel_card_over_amount', { amount: moneyMinor(period.moneyOverspendMinor, card.currency) })
                              : t('vehicles.fuel_card_remaining_amount', { amount: moneyMinor(period.moneyRemainingMinor, card.currency) })
                    }
                    used={period.moneyUsedMinor}
                    available={period.moneyAvailableMinor}
                />
            )}
            {showVolume && (
                <AxisMeter
                    label={t('vehicles.fuel_card_axis_volume')}
                    usedLabel={volumeTextCard(period.volumeUsedNl, card.volumeUnit, t)}
                    remainingLabel={
                        period.volumeRemainingNl == null
                            ? t('vehicles.fuel_card_no_volume_limit')
                            : period.volumeRemainingNl < 0
                              ? t('vehicles.fuel_card_over_amount', { amount: volumeTextCard(period.volumeOverspendNl, card.volumeUnit, t) })
                              : t('vehicles.fuel_card_remaining_amount', { amount: volumeTextCard(period.volumeRemainingNl, card.volumeUnit, t) })
                    }
                    used={period.volumeUsedNl}
                    available={period.volumeAvailableNl}
                />
            )}
        </div>
    );
}

function AxisMeter({
    label,
    usedLabel,
    remainingLabel,
    used,
    available,
}: {
    label: string;
    usedLabel: string;
    remainingLabel: string;
    used: number;
    available: number | null;
}) {
    const t = useT();
    const unlimited = available == null;
    const pct = axisPercent(used, available);
    const tone = axisTone(used, available);
    const width = unlimited ? 0 : Math.min(100, pct ?? 0);

    return (
        <div className="flex flex-col gap-1">
            <div className="flex items-baseline justify-between gap-2 text-sm">
                <span className="text-primary min-w-0 truncate font-medium">{label}</span>
                <span className="text-muted-foreground shrink-0 tabular-nums">{usedLabel}</span>
            </div>
            {!unlimited && (
                <div
                    className="bg-muted h-2 overflow-hidden rounded-full"
                    role="progressbar"
                    aria-valuemin={0}
                    aria-valuemax={100}
                    aria-valuenow={Math.min(100, Math.round(pct ?? 0))}
                    aria-label={`${label}: ${statusLabel(t, tone, false)}`}
                >
                    <div className={`h-full ${toneClass(tone)}`} style={{ width: `${width}%` }} />
                </div>
            )}
            <p className="text-muted-foreground text-xs">
                {unlimited
                    ? t('vehicles.fuel_card_usage_only', { used: usedLabel })
                    : `${formatLocalePercent(pct ?? 0)} · ${statusLabel(t, tone, false)} · ${remainingLabel}`}
            </p>
        </div>
    );
}
