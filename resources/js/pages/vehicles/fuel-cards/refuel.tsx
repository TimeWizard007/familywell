import { router } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';

import InputError from '@/components/input-error';
import { LocaleDateHint } from '@/components/locale-date-hint';
import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ResponsiveModal } from '@/components/ui/responsive-modal';
import {
    cardRequiresMoney,
    cardRequiresVolume,
    localeDecimalInput,
    moneyMinor,
    NL_PER_UNIT,
    parseLocaleDecimal,
    unitLabel,
    volumeTextCard,
    type FuelCard,
} from '@/lib/fuel-cards';
import { useT } from '@/lib/i18n';
import { currencyOptions } from '@/lib/money';

export type FuelVehicleOpt = { id: number; name: string };

export type FuelUsageEdit = {
    id: number;
    usedOn?: string | null;
    filledOn?: string | null;
    cost?: number | null;
    costMinor?: number | null;
    currency?: string | null;
    volumeQuantity?: string | number | null;
    volumeUnit?: string | null;
    volumeNl?: number | null;
    vehicleId?: number | null;
    mileage?: number | null;
    isFullTank?: boolean | null;
    station?: string | null;
    note?: string | null;
    settledMoneyMinor?: number | null;
};

export function FuelCardRefuelButton({
    card,
    vehicles,
    size,
    defaultOpen = false,
    currencies = [],
    defaultCurrency,
    today,
    canExpense = true,
}: {
    card: FuelCard;
    vehicles: FuelVehicleOpt[];
    size?: 'sm' | 'default';
    defaultOpen?: boolean;
    currencies?: string[];
    defaultCurrency?: string;
    today?: string;
    canExpense?: boolean;
}) {
    const t = useT();
    const [open, setOpen] = useState(defaultOpen);
    if (card.archived) return null;

    return (
        <>
            <Button type="button" size={size} onClick={() => setOpen(true)}>
                {t('vehicles.fuel_card_add_usage')}
            </Button>
            <FuelCardUsageModal
                card={card}
                vehicles={vehicles}
                open={open}
                onOpenChange={setOpen}
                currencies={currencies}
                defaultCurrency={defaultCurrency ?? card.currency}
                today={today}
                canExpense={canExpense}
            />
        </>
    );
}

export function FuelCardUsageModal({
    card,
    vehicles,
    open,
    onOpenChange,
    currencies = [],
    defaultCurrency,
    today,
    canExpense = true,
    usage = null,
}: {
    card: FuelCard;
    vehicles: FuelVehicleOpt[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
    currencies?: string[];
    defaultCurrency?: string;
    today?: string;
    canExpense?: boolean;
    usage?: FuelUsageEdit | null;
}) {
    const t = useT();
    const editing = usage !== null;
    const moneyRequired = cardRequiresMoney(card);
    const volumeRequired = cardRequiresVolume(card);
    const seed = () => ({
        used_on: usage?.usedOn ?? usage?.filledOn ?? today ?? new Date().toISOString().slice(0, 10),
        cost:
            usage?.costMinor != null
                ? localeDecimalInput(usage.costMinor / 100, 2, 2)
                : usage?.cost != null
                  ? localeDecimalInput(usage.cost, 2, 2)
                  : '',
        volume: usage?.volumeQuantity != null ? localeDecimalInput(Number(usage.volumeQuantity), 3) : '',
        volume_unit: usage?.volumeUnit ?? card.volumeUnit,
        currency: usage?.currency ?? defaultCurrency ?? card.currency,
        settled_amount: usage?.settledMoneyMinor != null ? localeDecimalInput(usage.settledMoneyMinor / 100, 2, 2) : '',
        vehicle_id: usage?.vehicleId ? String(usage.vehicleId) : '',
        mileage: usage?.mileage != null ? String(usage.mileage) : '',
        is_full_tank: usage?.isFullTank ?? true,
        station: usage?.station ?? '',
        note: usage?.note ?? '',
        create_expense: card.fundingSource === 'personal',
        confirm_historical: false,
    });
    const [form, setForm] = useState(seed);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    const [idempotencyKey, setIdempotencyKey] = useState(() => crypto.randomUUID());
    const period = card.currentPeriod;

    useEffect(() => {
        if (open) {
            setForm(seed());
            setErrors({});
            if (!usage) setIdempotencyKey(crypto.randomUUID());
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, usage?.id, card.id]);

    const set = (k: keyof typeof form, v: string | boolean) => setForm((p) => ({ ...p, [k]: v }));
    const vehicleOptions = useMemo(
        () => [{ value: '', label: t('vehicles.fuel_card_no_vehicle') }, ...vehicles.map((v) => ({ value: String(v.id), label: v.name }))],
        [t, vehicles],
    );

    const costValue = parseLocaleDecimal(form.cost);
    const volumeValue = parseLocaleDecimal(form.volume);
    const mileageValue = form.mileage.trim() === '' ? null : Number.parseInt(form.mileage, 10);
    const linked = Boolean(form.vehicle_id && volumeValue && volumeValue > 0 && mileageValue != null && Number.isFinite(mileageValue));

    const addMoneyMinor = (() => {
        if (costValue == null) return 0;
        if (form.currency === card.currency) return Math.round(costValue * 100);
        const settled = parseLocaleDecimal(form.settled_amount);
        return settled != null ? Math.round(settled * 100) : 0;
    })();
    const addVolumeNl = volumeValue != null && volumeValue > 0 ? Math.round(volumeValue * (NL_PER_UNIT[form.volume_unit] ?? NL_PER_UNIT.l)) : 0;
    const originalMoney = editing ? (usage?.settledMoneyMinor ?? usage?.costMinor ?? 0) : 0;
    const originalVolume = editing ? (usage?.volumeNl ?? 0) : 0;
    const moneyRemaining = period?.moneyRemainingMinor == null ? null : period.moneyRemainingMinor + originalMoney - addMoneyMinor;
    const volumeRemaining = period?.volumeRemainingNl == null ? null : period.volumeRemainingNl + originalVolume - addVolumeNl;
    const overMoney = period?.moneyAvailableMinor != null && moneyRemaining != null && moneyRemaining < 0;
    const overVolume = period?.volumeAvailableNl != null && volumeRemaining != null && volumeRemaining < 0;

    const payload = () => {
        const cost = parseLocaleDecimal(form.cost);
        const volume = parseLocaleDecimal(form.volume);
        return {
            used_on: form.used_on,
            cost: cost != null ? String(cost) : '',
            volume_quantity: volume != null ? String(volume) : '',
            volume_unit: volume != null ? form.volume_unit : undefined,
            currency: cost != null ? form.currency : undefined,
            settled_amount: form.settled_amount ? String(parseLocaleDecimal(form.settled_amount) ?? '') : undefined,
            vehicle_id: form.vehicle_id || undefined,
            mileage: form.vehicle_id && form.mileage.trim() !== '' ? form.mileage : undefined,
            is_full_tank: linked ? form.is_full_tank : undefined,
            station: form.station,
            note: form.note,
            create_expense: card.fundingSource === 'personal' ? form.create_expense : false,
            confirm_historical: form.confirm_historical ? 1 : 0,
            ...(editing ? { _method: 'patch' } : { idempotency_key: idempotencyKey }),
        };
    };

    const submit = () => {
        if (moneyRequired && (costValue == null || form.cost.trim() === '')) {
            setErrors({ cost: t('vehicles.fuel_card_amount_required') });
            return;
        }
        if (volumeRequired && (volumeValue == null || volumeValue <= 0)) {
            setErrors({ volume_quantity: t('vehicles.fuel_card_volume_required') });
            return;
        }
        if (!moneyRequired && !volumeRequired && costValue == null && (volumeValue == null || volumeValue <= 0)) {
            setErrors({ cost: t('vehicles.fuel_card_amount_or_volume') });
            return;
        }
        setProcessing(true);
        const url = editing ? `/m/vehicles/fuel-cards/${card.id}/usages/${usage!.id}` : `/m/vehicles/fuel-cards/${card.id}/usages`;
        router.post(url, payload(), {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
            onError: (e) => setErrors(e as Record<string, string>),
            onFinish: () => setProcessing(false),
        });
    };

    return (
        <ResponsiveModal
            open={open}
            onOpenChange={onOpenChange}
            title={editing ? t('vehicles.fuel_card_edit_usage') : t('vehicles.fuel_card_add_usage')}
            footer={
                <Button type="button" className="w-full" disabled={processing || form.used_on === ''} onClick={submit}>
                    {t('vehicles.save')}
                </Button>
            }
        >
            <div className="flex flex-col gap-3 pb-1">
                <div className="flex flex-col gap-1">
                    <p className="text-primary font-medium">{card.name}</p>
                    <p className="text-muted-foreground text-xs">
                        {card.fundingSource === 'employer' ? t('vehicles.fuel_card_employer') : t('vehicles.fuel_card_personal')}
                    </p>
                    {period && (
                        <p className="text-muted-foreground text-sm tabular-nums">
                            {[
                                period.moneyRemainingMinor != null
                                    ? t('vehicles.fuel_card_remaining_amount', { amount: moneyMinor(period.moneyRemainingMinor, card.currency) })
                                    : null,
                                period.volumeRemainingNl != null
                                    ? t('vehicles.fuel_card_remaining_amount', {
                                          amount: volumeTextCard(period.volumeRemainingNl, card.volumeUnit, t),
                                      })
                                    : null,
                            ]
                                .filter(Boolean)
                                .join(' · ') || t('vehicles.fuel_card_unlimited')}
                        </p>
                    )}
                    {(costValue != null || (volumeValue != null && volumeValue > 0)) && (moneyRemaining != null || volumeRemaining != null) && (
                        <p className="text-sm tabular-nums">
                            {[
                                moneyRemaining != null
                                    ? t('vehicles.fuel_card_remaining_after', { amount: moneyMinor(moneyRemaining, card.currency) })
                                    : null,
                                volumeRemaining != null
                                    ? t('vehicles.fuel_card_remaining_after', { amount: volumeTextCard(volumeRemaining, card.volumeUnit, t) })
                                    : null,
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    )}
                    {(overMoney || overVolume) && <p className="text-destructive text-sm">{t('vehicles.fuel_card_status_over')}</p>}
                    {card.fundingSource === 'employer' && <p className="text-sm">{t('vehicles.fuel_card_usage_no_spend')}</p>}
                </div>

                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label>{t('vehicles.completed_date')}</Label>
                        <Input type="date" value={form.used_on} onChange={(e) => set('used_on', e.target.value)} className="text-base" />
                        <LocaleDateHint value={form.used_on} />
                        <InputError message={errors.used_on} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label>
                            {t('vehicles.fuel_card_amount')}
                            {!moneyRequired ? ` (${t('vehicles.fuel_card_optional_field')})` : ''}
                        </Label>
                        <Input value={form.cost} onChange={(e) => set('cost', e.target.value)} inputMode="decimal" className="text-base" />
                        <InputError message={errors.cost} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label>
                            {t('vehicles.fuel_liters', { unit: unitLabel(form.volume_unit, t) })}
                            {!volumeRequired ? ` (${t('vehicles.fuel_card_optional_field')})` : ''}
                        </Label>
                        <Input value={form.volume} onChange={(e) => set('volume', e.target.value)} inputMode="decimal" className="text-base" />
                        <InputError message={errors.volume_quantity || errors.volume} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label>{t('vehicles.fuel_card_volume_unit')}</Label>
                        <Picker
                            searchable={false}
                            options={[
                                { value: 'l', label: t('vehicles.fuel_card_unit_l') },
                                { value: 'us_gal', label: t('vehicles.fuel_card_unit_us') },
                                { value: 'imp_gal', label: t('vehicles.fuel_card_unit_imp') },
                            ]}
                            selected={[form.volume_unit]}
                            onChange={(v) => set('volume_unit', v[0] ?? card.volumeUnit)}
                        />
                    </div>
                    {costValue != null && (
                        <div className="grid gap-1.5">
                            <Label>{t('vehicles.fuel_original_currency')}</Label>
                            <Picker
                                options={currencyOptions(currencies.length ? currencies : [card.currency])}
                                selected={[form.currency]}
                                onChange={(v) => set('currency', v[0] ?? card.currency)}
                            />
                        </div>
                    )}
                    {costValue != null && form.currency !== card.currency && (
                        <div className="grid gap-1.5">
                            <Label>{t('vehicles.fuel_settled_amount', { currency: card.currency })}</Label>
                            <Input
                                value={form.settled_amount}
                                onChange={(e) => set('settled_amount', e.target.value)}
                                inputMode="decimal"
                                className="text-base"
                            />
                            <InputError message={errors.settled_amount} />
                        </div>
                    )}
                    <div className="grid gap-1.5">
                        <Label>
                            {t('vehicles.fuel_card_refuel_vehicle')} ({t('vehicles.fuel_card_optional_field')})
                        </Label>
                        <Picker
                            options={vehicleOptions}
                            selected={[form.vehicle_id || '']}
                            onChange={(v) => {
                                const next = v[0] === '' ? '' : (v[0] ?? '');
                                setForm((p) => ({
                                    ...p,
                                    vehicle_id: next,
                                    mileage: next ? p.mileage : '',
                                    is_full_tank: next ? p.is_full_tank : true,
                                }));
                            }}
                        />
                        <InputError message={errors.vehicle_id} />
                    </div>
                    {form.vehicle_id && (
                        <div className="grid gap-1.5">
                            <Label>
                                {t('vehicles.completed_mileage')} ({t('vehicles.fuel_card_optional_field')})
                            </Label>
                            <Input value={form.mileage} onChange={(e) => set('mileage', e.target.value)} inputMode="numeric" className="text-base" />
                            <InputError message={errors.mileage} />
                        </div>
                    )}
                    <div className="grid gap-1.5">
                        <Label>
                            {t('vehicles.fuel_station')} ({t('vehicles.fuel_card_optional_field')})
                        </Label>
                        <Input value={form.station} onChange={(e) => set('station', e.target.value)} className="text-base" />
                    </div>
                </div>

                {linked && (
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={form.is_full_tank}
                            onChange={(e) => set('is_full_tank', e.target.checked)}
                            className="size-4 rounded border"
                        />
                        <span className="text-text-secondary">{t('vehicles.fuel_full_tank')}</span>
                    </label>
                )}

                <div className="grid gap-1.5">
                    <Label>
                        {t('vehicles.notes_label')} ({t('vehicles.fuel_card_optional_field')})
                    </Label>
                    <textarea
                        value={form.note}
                        onChange={(e) => set('note', e.target.value)}
                        rows={2}
                        className="border-input bg-surface-card focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-base focus-visible:ring-2 focus-visible:outline-none"
                    />
                </div>

                {!editing && canExpense && card.fundingSource === 'personal' && costValue != null && (
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={form.create_expense}
                            onChange={(e) => set('create_expense', e.target.checked)}
                            className="size-4"
                        />
                        {t('vehicles.fuel_card_personal_spend')}
                    </label>
                )}
                <InputError message={errors.idempotency_key} />
            </div>
        </ResponsiveModal>
    );
}
