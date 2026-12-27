import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ResponsiveModal } from '@/components/ui/responsive-modal';
import { FuelCardMeters } from '@/components/vehicles/fuel-card-meter';
import AppLayout from '@/layouts/app-layout';
import {
    formatLocaleNumber,
    moneyMinor,
    parseLocaleDecimal,
    renewsOn,
    unitLabelCounted,
    volumeLimitInput,
    volumeTextCard,
    type FuelCard,
    type FuelCardAdjustment,
    type FuelCardPeriod,
} from '@/lib/fuel-cards';
import { dayText, useT } from '@/lib/i18n';
import type { BreadcrumbItem } from '@/types';

import { FuelCardGlyph } from './glyph';
import { FuelCardRefuelButton, FuelCardUsageModal, type FuelUsageEdit, type FuelVehicleOpt } from './refuel';
import { FuelCardVisibility } from './summary';

type HistoryRow = FuelUsageEdit & {
    kind?: 'usage' | 'linked' | 'fill';
    vehicleName?: string | null;
    liters?: number | null;
};

type Props = {
    card: FuelCard;
    periods: FuelCardPeriod[];
    adjustments: FuelCardAdjustment[];
    fills: HistoryRow[];
    history?: HistoryRow[];
    canManage: boolean;
    configEffectiveOn: string | null;
    vehicles?: FuelVehicleOpt[];
    currencies?: string[];
    defaultCurrency?: string;
    today?: string;
    canExpense?: boolean;
};

export default function FuelCardShow({
    card,
    periods,
    adjustments,
    fills,
    history,
    canManage,
    configEffectiveOn,
    vehicles = [],
    currencies = [],
    defaultCurrency,
    today,
    canExpense = true,
}: Props) {
    const t = useT();
    const [adjusting, setAdjusting] = useState(false);
    const [editing, setEditing] = useState<HistoryRow | null>(null);
    const startRefuel = typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('refuel') === '1';
    const rows = history ?? fills;
    const period = card.currentPeriod ?? periods[0];
    const previousPeriods = periods.filter((p) => p.id !== period?.id);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('vehicles.title'), href: '/m/vehicles' },
        { title: t('vehicles.fuel_cards'), href: '/m/vehicles/fuel-cards' },
        { title: card.name, href: `/m/vehicles/fuel-cards/${card.id}` },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={card.name} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4">
                <header className="flex items-start gap-3">
                    <FuelCardGlyph card={card} />
                    <div className="min-w-0 flex-1">
                        <h1 className="font-heading text-primary truncate text-2xl">{card.name}</h1>
                        <p className="text-muted-foreground text-sm">
                            {card.fundingSource === 'employer' ? t('vehicles.fuel_card_employer') : t('vehicles.fuel_card_personal')}
                            {card.archived ? ` · ${t('vehicles.fuel_card_archived')}` : ''}
                        </p>
                        <FuelCardVisibility card={card} />
                        {card.description && <p className="text-text-secondary mt-1 text-sm">{card.description}</p>}
                    </div>
                </header>

                {period && (
                    <section className="bg-surface-card flex flex-col gap-3 rounded-2xl border p-4">
                        <p className="text-muted-foreground text-sm">
                            {dayText(period.startsOn)} – {dayText(period.endsOn)} ·{' '}
                            {t('vehicles.fuel_card_renews', { date: dayText(renewsOn(period.endsOn)) })}
                        </p>
                        <FuelCardMeters card={card} period={period} />
                    </section>
                )}

                <div className="flex flex-wrap gap-2">
                    <FuelCardRefuelButton
                        card={card}
                        vehicles={vehicles}
                        defaultOpen={startRefuel}
                        currencies={currencies}
                        defaultCurrency={defaultCurrency}
                        today={today}
                        canExpense={canExpense}
                    />
                    {canManage && !card.archived && (
                        <>
                            <Button asChild variant="outline">
                                <Link href={`/m/vehicles/fuel-cards/${card.id}/edit`}>{t('vehicles.fuel_card_settings')}</Link>
                            </Button>
                            <Button type="button" variant="outline" onClick={() => setAdjusting(true)}>
                                {t('vehicles.fuel_card_adjust')}
                            </Button>
                            <Button type="button" variant="outline" onClick={() => router.post(`/m/vehicles/fuel-cards/${card.id}/archive`)}>
                                {t('vehicles.fuel_card_archive')}
                            </Button>
                        </>
                    )}
                    {canManage && card.archived && (
                        <Button type="button" onClick={() => router.post(`/m/vehicles/fuel-cards/${card.id}/restore`)}>
                            {t('vehicles.fuel_card_restore')}
                        </Button>
                    )}
                </div>

                {configEffectiveOn && canManage && !card.archived && (
                    <p className="text-muted-foreground text-sm">{t('vehicles.fuel_card_config_effective', { date: dayText(configEffectiveOn) })}</p>
                )}

                <section className="flex flex-col gap-2">
                    <h2 className="font-heading text-primary text-lg">{t('vehicles.fuel_card_history')}</h2>
                    {rows.length === 0 ? (
                        <p className="text-muted-foreground text-sm">{t('vehicles.fuel_card_history_empty')}</p>
                    ) : (
                        <ul className="flex flex-col gap-2">
                            {rows.map((row) => {
                                const kind = row.kind ?? (row.vehicleName ? 'fill' : 'usage');
                                const date = row.usedOn ?? row.filledOn;
                                const volumeQty = row.volumeQuantity != null ? parseLocaleDecimal(String(row.volumeQuantity)) : (row.liters ?? null);
                                const parts = [
                                    volumeQty != null
                                        ? `${formatLocaleNumber(volumeQty)} ${unitLabelCounted(row.volumeUnit ?? 'l', volumeQty, t)}`
                                        : null,
                                    row.costMinor != null
                                        ? moneyMinor(row.costMinor, row.currency ?? card.currency)
                                        : row.cost != null
                                          ? moneyMinor(Math.round(row.cost * 100), row.currency ?? card.currency)
                                          : null,
                                    row.vehicleName || null,
                                    row.mileage != null ? String(row.mileage) : null,
                                ].filter(Boolean);
                                return (
                                    <li key={`${kind}-${row.id}`} className="bg-surface-card rounded-xl border p-3 text-sm">
                                        <div className="flex justify-between gap-2">
                                            <span className="min-w-0 font-medium break-words">
                                                {kind === 'usage'
                                                    ? t('vehicles.fuel_card_usage_kind')
                                                    : kind === 'linked'
                                                      ? t('vehicles.fuel_card_linked_kind')
                                                      : t('vehicles.fuel_card_refuel_kind')}
                                            </span>
                                            <span className="text-muted-foreground shrink-0 tabular-nums">{date ? dayText(date) : ''}</span>
                                        </div>
                                        {parts.length > 0 && <p className="text-muted-foreground tabular-nums">{parts.join(' · ')}</p>}
                                        {!card.archived && (
                                            <div className="mt-2 flex flex-wrap gap-2">
                                                {kind === 'fill' && row.vehicleId ? (
                                                    <Button asChild size="sm" variant="outline">
                                                        <Link href={`/m/vehicles/${row.vehicleId}/fuel`}>{t('vehicles.edit')}</Link>
                                                    </Button>
                                                ) : (
                                                    <Button type="button" size="sm" variant="outline" onClick={() => setEditing(row)}>
                                                        {t('vehicles.edit')}
                                                    </Button>
                                                )}
                                                {kind !== 'fill' && (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        onClick={() => router.delete(`/m/vehicles/fuel-cards/${card.id}/usages/${row.id}`)}
                                                    >
                                                        {t('vehicles.delete')}
                                                    </Button>
                                                )}
                                            </div>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                </section>

                <section className="flex flex-col gap-2">
                    <h2 className="font-heading text-primary text-lg">{t('vehicles.fuel_card_previous_periods')}</h2>
                    {previousPeriods.length === 0 ? (
                        <p className="text-muted-foreground text-sm">{t('vehicles.fuel_card_previous_empty')}</p>
                    ) : (
                        <ul className="flex flex-col gap-2">
                            {previousPeriods.map((p) => (
                                <li key={p.id} className="bg-surface-card rounded-xl border p-3 text-sm">
                                    <p>
                                        {dayText(p.startsOn)} – {dayText(p.endsOn)}
                                    </p>
                                    <p className="text-muted-foreground tabular-nums">
                                        {moneyMinor(p.moneyUsedMinor, p.currency)} · {volumeTextCard(p.volumeUsedNl, p.volumeUnit, t)}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                {adjustments.length > 0 && (
                    <section className="flex flex-col gap-2">
                        <h2 className="font-heading text-primary text-lg">{t('vehicles.fuel_card_adjust_history')}</h2>
                        <ul className="flex flex-col gap-2">
                            {adjustments.map((a) => (
                                <li key={a.id} className="bg-surface-card rounded-xl border p-3 text-sm">
                                    <p className="text-muted-foreground">{a.createdAt ? dayText(a.createdAt.slice(0, 10)) : ''}</p>
                                    <p className="tabular-nums">
                                        {a.moneyLimitMinorBefore != null ? moneyMinor(a.moneyLimitMinorBefore, card.currency) : '—'} →{' '}
                                        {a.moneyLimitMinorAfter != null ? moneyMinor(a.moneyLimitMinorAfter, card.currency) : '—'}
                                    </p>
                                    {a.reason && <p>{a.reason}</p>}
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
            <AdjustModal open={adjusting} onOpenChange={setAdjusting} card={card} period={period} />
            <FuelCardUsageModal
                card={card}
                vehicles={vehicles}
                open={editing !== null}
                onOpenChange={(open) => {
                    if (!open) setEditing(null);
                }}
                currencies={currencies}
                defaultCurrency={defaultCurrency}
                today={today}
                canExpense={canExpense}
                usage={editing}
            />
        </AppLayout>
    );
}

function AdjustModal({
    open,
    onOpenChange,
    card,
    period,
}: {
    open: boolean;
    onOpenChange: (v: boolean) => void;
    card: FuelCard;
    period?: FuelCardPeriod;
}) {
    const t = useT();
    const [money, setMoney] = useState(period?.moneyLimitMinor != null ? String(period.moneyLimitMinor / 100) : '');
    const [volume, setVolume] = useState(period?.volumeLimitNl != null ? volumeLimitInput(period.volumeLimitNl, card.volumeUnit) : '');
    const [reason, setReason] = useState('');
    const [confirm, setConfirm] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const submit = () => {
        router.post(
            `/m/vehicles/fuel-cards/${card.id}/adjust`,
            {
                confirm: confirm ? '1' : '',
                money_limit: money,
                volume_limit: volume,
                reason,
            },
            {
                preserveScroll: true,
                onSuccess: () => onOpenChange(false),
                onError: (e) => setErrors(e as Record<string, string>),
            },
        );
    };

    return (
        <ResponsiveModal
            open={open}
            onOpenChange={onOpenChange}
            title={t('vehicles.fuel_card_adjust')}
            footer={
                <Button type="button" className="w-full" disabled={!confirm} onClick={submit}>
                    {t('vehicles.fuel_card_adjust_confirm')}
                </Button>
            }
        >
            <div className="flex flex-col gap-3 pb-1">
                <p className="text-muted-foreground text-sm">{t('vehicles.fuel_card_adjust_hint')}</p>
                <div className="grid gap-1.5">
                    <Label>{t('vehicles.fuel_card_money_limit')}</Label>
                    <Input value={money} onChange={(e) => setMoney(e.target.value)} inputMode="decimal" className="text-base" />
                    <InputError message={errors.money_limit} />
                </div>
                <div className="grid gap-1.5">
                    <Label>{t('vehicles.fuel_card_volume_limit')}</Label>
                    <Input value={volume} onChange={(e) => setVolume(e.target.value)} inputMode="decimal" className="text-base" />
                </div>
                <div className="grid gap-1.5">
                    <Label>{t('vehicles.fuel_card_adjust_reason')}</Label>
                    <Input value={reason} onChange={(e) => setReason(e.target.value)} className="text-base" />
                </div>
                <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={confirm} onChange={(e) => setConfirm(e.target.checked)} className="size-4" />
                    {t('vehicles.fuel_card_adjust_check')}
                </label>
                <InputError message={errors.confirm} />
            </div>
        </ResponsiveModal>
    );
}
