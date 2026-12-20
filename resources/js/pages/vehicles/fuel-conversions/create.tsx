import { Head, router } from '@inertiajs/react';
import { useState, type ReactNode } from 'react';

import InputError from '@/components/input-error';
import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { moneyMinor, unitLabel, volumeTextCard, type FuelCard } from '@/lib/fuel-cards';
import { dayText, useT } from '@/lib/i18n';
import { xsrf } from '@/lib/save';
import type { BreadcrumbItem } from '@/types';

type Expense = { id: number; amount: number; currency: string; date: string; note: string | null; store: string | null };
type VehicleOpt = { id: number; name: string; currentMileage: number };

type Preview = {
    spend: { amount: number; currency: string; date: string; note: string | null };
    resultingFill: { volumeQuantity: string | number | null; volumeUnit: string; createsFill: boolean };
    allowance: {
        moneyUsedMinor: number;
        volumeUsedNl: number;
        projectedVolumeUsedNl: number;
        projectedMoneyUsedMinor?: number;
        moneyFxUnresolved?: boolean;
        currency?: string;
    } | null;
    householdSpending: { excludedAfter: boolean; amount: number; currency: string };
    householdExcludedAfter: boolean;
};

export default function FuelConversionCreate({
    expenses,
    cards,
    vehicles,
    prefillSpendId,
}: {
    expenses: Expense[];
    cards: FuelCard[];
    vehicles: VehicleOpt[];
    prefillSpendId: number | null;
}) {
    const t = useT();
    const [spendId, setSpendId] = useState(prefillSpendId ? String(prefillSpendId) : expenses[0] ? String(expenses[0].id) : '');
    const [vehicleId, setVehicleId] = useState(vehicles[0] ? String(vehicles[0].id) : '');
    const [cardId, setCardId] = useState(cards[0] ? String(cards[0].id) : '');
    const [qty, setQty] = useState('');
    const [unit, setUnit] = useState(cards[0]?.volumeUnit ?? 'l');
    const [mileage, setMileage] = useState(vehicles[0] ? String(vehicles[0].currentMileage) : '');
    const [settled, setSettled] = useState('');
    const [preview, setPreview] = useState<Preview | null>(null);
    const [confirm, setConfirm] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const payload = {
        spend_id: Number(spendId),
        vehicle_id: Number(vehicleId),
        fuel_card_id: Number(cardId),
        volume_quantity: qty,
        volume_unit: unit,
        liters: unit === 'l' ? qty : undefined,
        mileage: Number(mileage),
        settled_amount: settled || undefined,
    };

    const runPreview = async () => {
        setErrors({});
        const res = await fetch('/m/vehicles/fuel-conversions/preview', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(payload),
        });
        const json = await res.json();
        if (!res.ok) {
            setErrors(json.errors ?? { spend_id: t('vehicles.fuel_conversion_preview_failed') });
            setPreview(null);
            return;
        }
        setPreview(json);
    };

    const convert = () => {
        router.post('/m/vehicles/fuel-conversions', payload, {
            onError: (e) => setErrors(e as Record<string, string>),
        });
    };

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('vehicles.title'), href: '/m/vehicles' },
        { title: t('vehicles.fuel_conversions'), href: '/m/vehicles/fuel-conversions' },
        { title: t('vehicles.fuel_conversion_start'), href: '/m/vehicles/fuel-conversions/new' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('vehicles.fuel_conversion_start')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4">
                <h1 className="font-heading text-primary text-2xl">{t('vehicles.fuel_conversion_start')}</h1>
                <p className="text-muted-foreground text-sm">{t('vehicles.fuel_conversion_manual')}</p>
                <Field label={t('vehicles.fuel_conversion_expense')} error={errors.spend_id}>
                    <Picker
                        options={expenses.map((e) => ({
                            value: String(e.id),
                            label: `${e.note || e.store || e.date} · ${moneyMinor(e.amount, e.currency)}`,
                            hint: dayText(e.date),
                        }))}
                        selected={spendId ? [spendId] : []}
                        onChange={(v) => setSpendId(v[0] ?? '')}
                    />
                </Field>
                <Field label={t('vehicles.fuel_conversion_vehicle')} error={errors.vehicle_id}>
                    <Picker
                        options={vehicles.map((v) => ({ value: String(v.id), label: v.name }))}
                        selected={vehicleId ? [vehicleId] : []}
                        onChange={(v) => {
                            setVehicleId(v[0] ?? '');
                            const found = vehicles.find((x) => String(x.id) === v[0]);
                            if (found) setMileage(String(found.currentMileage));
                        }}
                    />
                </Field>
                <Field label={t('vehicles.fuel_card')} error={errors.fuel_card_id}>
                    <Picker
                        options={cards.map((c) => ({ value: String(c.id), label: c.name }))}
                        selected={cardId ? [cardId] : []}
                        onChange={(v) => {
                            setCardId(v[0] ?? '');
                            const found = cards.find((c) => String(c.id) === v[0]);
                            if (found) setUnit(found.volumeUnit);
                        }}
                    />
                </Field>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={t('vehicles.fuel_conversion_quantity')} error={errors.liters || errors.volume_quantity}>
                        <Input value={qty} onChange={(e) => setQty(e.target.value)} inputMode="decimal" className="text-base" />
                    </Field>
                    <Field label={t('vehicles.fuel_card_volume_unit')}>
                        <Picker
                            searchable={false}
                            options={[
                                { value: 'l', label: t('vehicles.fuel_card_unit_l') },
                                { value: 'us_gal', label: t('vehicles.fuel_card_unit_us') },
                                { value: 'imp_gal', label: t('vehicles.fuel_card_unit_imp') },
                            ]}
                            selected={[unit]}
                            onChange={(v) => setUnit(v[0] ?? 'l')}
                        />
                    </Field>
                </div>
                <Field label={t('vehicles.completed_mileage')} error={errors.mileage}>
                    <Input value={mileage} onChange={(e) => setMileage(e.target.value)} inputMode="numeric" className="text-base" />
                </Field>
                <Field label={t('vehicles.fuel_settled_amount', { currency: cards.find((c) => String(c.id) === cardId)?.currency ?? '' })} error={errors.settled_amount}>
                    <Input value={settled} onChange={(e) => setSettled(e.target.value)} inputMode="decimal" className="text-base" />
                </Field>
                <Button type="button" variant="outline" onClick={() => void runPreview()}>
                    {t('vehicles.fuel_conversion_preview')}
                </Button>
                {preview && (
                    <section className="bg-surface-card flex flex-col gap-2 rounded-xl border p-4 text-sm">
                        <p>
                            {t('vehicles.fuel_conversion_original')}: {moneyMinor(preview.spend.amount, preview.spend.currency)} · {dayText(preview.spend.date)}
                        </p>
                        <p>
                            {t('vehicles.fuel_conversion_resulting')}: {preview.resultingFill.volumeQuantity} {unitLabel(preview.resultingFill.volumeUnit, t)}
                        </p>
                        {preview.allowance && (
                            <>
                                <p>
                                    {t('vehicles.fuel_conversion_allowance')}: {moneyMinor(preview.allowance.moneyUsedMinor, preview.allowance.currency || cards.find((c) => String(c.id) === cardId)?.currency || '')} → {moneyMinor(preview.allowance.projectedMoneyUsedMinor ?? preview.allowance.moneyUsedMinor, preview.allowance.currency || cards.find((c) => String(c.id) === cardId)?.currency || '')}
                                </p>
                                <p>
                                    {volumeTextCard(preview.allowance.volumeUsedNl, unit, t)} → {volumeTextCard(preview.allowance.projectedVolumeUsedNl, unit, t)}
                                </p>
                                {preview.allowance.moneyFxUnresolved && <p>{t('vehicles.fuel_fx_unresolved')}</p>}
                            </>
                        )}
                        <p>
                            {preview.householdExcludedAfter
                                ? t('vehicles.fuel_conversion_household_removed')
                                : t('vehicles.fuel_conversion_household_kept')}
                        </p>
                        <label className="flex items-center gap-2">
                            <Checkbox checked={confirm} onCheckedChange={(v) => setConfirm(v === true)} />
                            {t('vehicles.fuel_conversion_confirm')}
                        </label>
                        <Button type="button" disabled={!confirm} onClick={convert}>
                            {t('vehicles.fuel_conversion_submit')}
                        </Button>
                    </section>
                )}
            </div>
        </AppLayout>
    );
}

function Field({ label, error, children }: { label: string; error?: string; children: ReactNode }) {
    return (
        <div className="grid gap-1.5">
            <Label className="text-muted-foreground text-xs font-semibold tracking-widest uppercase">{label}</Label>
            {children}
            <InputError message={error} />
        </div>
    );
}
