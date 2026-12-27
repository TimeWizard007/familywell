import { Head, router } from '@inertiajs/react';
import { Droplet, Fuel, Pencil, Plus, Trash2 } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';

import InputError from '@/components/input-error';
import { LocaleDateHint } from '@/components/locale-date-hint';
import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ResponsiveModal } from '@/components/ui/responsive-modal';
import { useOptimistic } from '@/hooks/use-optimistic';
import AppLayout from '@/layouts/app-layout';
import { moneyMinor, unitLabel, volumeTextCard, type FuelCard as FuelCardModel } from '@/lib/fuel-cards';
import { dayText, useT, type TFn } from '@/lib/i18n';
import { currencyOptions } from '@/lib/money';
import { save, xsrf } from '@/lib/save';
import {
    consumptionText,
    costPerDistanceText,
    distanceUnitLabel,
    fmtDistance,
    fmtMileage,
    mileageText,
    useCarMoney,
    vehicleTitle,
    volumeText,
    volumeUnitLabel,
    type FuelEntry,
    type FuelStats,
    type UnitSystem,
    type VehicleHeader,
} from '@/lib/vehicles';
import type { BreadcrumbItem } from '@/types';

import VehicleNav from '../vehicle-nav';

type Props = {
    vehicle: VehicleHeader;
    unitSystem: UnitSystem;
    entries: FuelEntry[];
    stats: FuelStats;
    canExpense: boolean;
    fuelCards?: FuelCardModel[];
    currencies?: string[];
    defaultCurrency?: string;
    prefillCardId?: number | null;
};

export default function VehicleFuel({
    vehicle,
    unitSystem,
    entries,
    stats,
    canExpense,
    fuelCards = [],
    currencies = [],
    defaultCurrency = 'EUR',
    prefillCardId = null,
}: Props) {
    const t = useT();
    const [adding, setAdding] = useState(Boolean(prefillCardId));
    const [editingId, setEditingId] = useState<number | null>(null);

    // Optimistic removal: a deleted fill disappears immediately, reappearing only if the delete fails.
    // The stats strip stays as-is until the reload; recomputing it locally isn't worth the code.
    const removed = useOptimistic<boolean>();
    const visibleEntries = entries.filter((e) => !removed.get(e.id, false));
    const removeEntry = (entry: FuelEntry) => {
        if (!confirm(t('vehicles.fuel_delete_confirm'))) return;
        removed.set(entry.id, true);
        void save('delete', `/m/vehicles/${vehicle.id}/fuel/${entry.id}`).then(() => removed.clear(entry.id));
    };

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('vehicles.title'), href: '/m/vehicles' },
        { title: vehicleTitle(vehicle), href: `/m/vehicles/${vehicle.id}` },
        { title: t('vehicles.fuel'), href: `/m/vehicles/${vehicle.id}/fuel` },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${vehicleTitle(vehicle)} · ${t('vehicles.fuel')}`} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4">
                <header className="flex flex-col gap-1">
                    <h1 className="font-heading text-primary text-2xl">{vehicleTitle(vehicle)}</h1>
                    <p className="text-muted-foreground text-sm tabular-nums">{mileageText(t, vehicle.currentMileage, unitSystem)}</p>
                </header>

                <VehicleNav vehicleId={vehicle.id} active="fuel" />

                <div className="flex items-center justify-between gap-3">
                    <h2 className="font-heading text-primary text-xl">{t('vehicles.fuel')}</h2>
                    {!adding && (
                        <Button type="button" onClick={() => setAdding(true)}>
                            <Plus className="size-4" /> {t('vehicles.add_fuel')}
                        </Button>
                    )}
                </div>

                {/* Computed metrics — only once there's something to compute. */}
                {stats.entryCount > 0 && <FuelMetrics stats={stats} unitSystem={unitSystem} t={t} />}

                {visibleEntries.length === 0 ? (
                    <EmptyState t={t} />
                ) : (
                    <ul className="flex flex-col gap-3">
                        {visibleEntries.map((e) => (
                            <FuelCard
                                key={e.id}
                                entry={e}
                                unitSystem={unitSystem}
                                t={t}
                                onEdit={() => setEditingId(e.id)}
                                onRemove={() => removeEntry(e)}
                            />
                        ))}
                    </ul>
                )}

                {/* Always mounted (per the shared modal API) so open/close animates instead of remounting. */}
                <FuelFormModal
                    open={adding || editingId !== null}
                    onOpenChange={(v) => {
                        if (!v) {
                            setAdding(false);
                            setEditingId(null);
                        }
                    }}
                    vehicle={vehicle}
                    entry={editingId !== null ? (entries.find((e) => e.id === editingId) ?? null) : null}
                    unitSystem={unitSystem}
                    canExpense={canExpense}
                    fuelCards={fuelCards}
                    currencies={currencies}
                    defaultCurrency={defaultCurrency}
                    prefillCardId={prefillCardId}
                    t={t}
                />
            </div>
        </AppLayout>
    );
}

function EmptyState({ t }: { t: TFn }) {
    return (
        <div className="text-muted-foreground bg-surface-card flex flex-col items-center gap-2 rounded-2xl border px-4 py-10 text-center">
            <Fuel className="size-8 opacity-40" />
            <p className="text-primary font-medium">{t('vehicles.fuel_empty_title')}</p>
            <p className="max-w-sm text-sm">{t('vehicles.fuel_empty_body')}</p>
        </div>
    );
}

// The computed metrics grid: consumption (latest / average), cost per km, monthly + annual fuel cost, plus
// the totals. Each cell falls back to an em dash until there's enough history to compute it.
function FuelMetrics({ stats, unitSystem, t }: { stats: FuelStats; unitSystem: UnitSystem; t: TFn }) {
    const carMoney = useCarMoney();
    const cells: { label: string; value: string }[] = [
        { label: t('vehicles.fuel_consumption_latest'), value: consumptionText(stats.latestConsumption, unitSystem) },
        { label: t('vehicles.fuel_consumption_avg'), value: consumptionText(stats.avgConsumption, unitSystem) },
        {
            label: t('vehicles.fuel_cost_per_km', { unit: distanceUnitLabel(unitSystem) }),
            value: costPerDistanceText(stats.costPerKm, unitSystem, carMoney),
        },
        {
            label: t('vehicles.fuel_monthly'),
            value: stats.monthlyCost != null ? carMoney(stats.monthlyCost) : '—',
        },
        {
            label: t('vehicles.fuel_annual'),
            value: stats.annualCost != null ? carMoney(stats.annualCost) : '—',
        },
        {
            label: t('vehicles.fuel_total_cost'),
            value: stats.incomplete ? t('vehicles.operating_incomplete_short') : stats.totalCost > 0 ? carMoney(stats.totalCost) : '—',
        },
    ];

    return (
        <div className="flex flex-col gap-2">
            {stats.incomplete && (
                <p className="rounded-xl border border-amber-500/40 bg-amber-500/10 p-3 text-sm">
                    {t('vehicles.operating_incomplete', { count: stats.incompleteCount ?? 0 })}
                </p>
            )}
            <section className="bg-surface-card grid grid-cols-2 gap-px overflow-hidden rounded-2xl border sm:grid-cols-3">
                {cells.map((c) => (
                    <div key={c.label} className="bg-surface-card flex flex-col gap-0.5 p-4">
                        <span className="text-muted-foreground text-xs font-semibold tracking-widest uppercase">{c.label}</span>
                        <span className="text-primary text-lg font-semibold tabular-nums">{c.value}</span>
                    </div>
                ))}
            </section>
        </div>
    );
}

// One fill record: date, volume, cost, odometer, a partial-tank badge, and the station/note.
function FuelCard({
    entry,
    unitSystem,
    t,
    onEdit,
    onRemove,
}: {
    entry: FuelEntry;
    unitSystem: UnitSystem;
    t: TFn;
    onEdit: () => void;
    onRemove: () => void;
}) {
    const carMoney = useCarMoney();
    return (
        <li className="bg-surface-card flex flex-col gap-2 rounded-2xl border p-4">
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <h3 className="text-primary flex items-center gap-2 font-medium tabular-nums">
                        <Droplet className="text-muted-foreground size-4 shrink-0" />
                        {volumeText(entry.liters, unitSystem, t)}
                        {!entry.isFullTank && (
                            <span className="text-muted-foreground rounded-full border px-1.5 py-0.5 text-[11px] font-medium">
                                {t('vehicles.fuel_partial')}
                            </span>
                        )}
                    </h3>
                    <p className="text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-0.5 text-sm">
                        {entry.filledOn && <span>{dayText(entry.filledOn)}</span>}
                        <span className="tabular-nums">
                            {fmtDistance(entry.mileage, unitSystem)} {distanceUnitLabel(unitSystem)}
                        </span>
                        {entry.cost != null && <span className="tabular-nums">{carMoney(entry.cost)}</span>}
                        {entry.station && <span>{entry.station}</span>}
                        {entry.fundingSource === 'employer_fuel_card' && <span>{t('vehicles.fuel_card_employer_no_spend')}</span>}
                    </p>
                </div>
                <div className="flex shrink-0 items-center gap-1">
                    <IconButton label={t('vehicles.edit')} onClick={onEdit}>
                        <Pencil className="size-4" />
                    </IconButton>
                    <IconButton label={t('vehicles.delete')} onClick={onRemove}>
                        <Trash2 className="size-4" />
                    </IconButton>
                </div>
            </div>
            {entry.note && <p className="text-text-secondary text-sm whitespace-pre-wrap">{entry.note}</p>}
        </li>
    );
}

// The add/edit form, in the shared modal. Volume is entered in the family's unit but we keep it simple:
// the value is sent as-is (litres/gallons) — the server stores litres, so imperial families enter gallons
// and we convert on submit.
function FuelFormModal({
    open,
    onOpenChange,
    vehicle,
    entry,
    unitSystem,
    canExpense,
    fuelCards,
    currencies,
    defaultCurrency,
    prefillCardId,
    t,
}: {
    open: boolean;
    onOpenChange: (v: boolean) => void;
    vehicle: VehicleHeader;
    entry: FuelEntry | null;
    unitSystem: UnitSystem;
    canExpense: boolean;
    fuelCards: FuelCardModel[];
    currencies: string[];
    defaultCurrency: string;
    prefillCardId: number | null;
    t: TFn;
}) {
    const editing = entry !== null;
    const litersToDisplay = (l: number) => (unitSystem === 'imperial' ? l / 3.785411784 : l);
    const displayToLiters = (v: number) => (unitSystem === 'imperial' ? v * 3.785411784 : v);

    const seedForm = () => {
        const cardId = entry?.fuelCardId ?? prefillCardId;
        const card = fuelCards.find((c) => c.id === cardId) ?? null;
        return {
            filled_on: entry?.filledOn ?? todayIso(),
            liters:
                entry?.volumeQuantity != null
                    ? String(entry.volumeQuantity)
                    : entry?.liters != null
                      ? String(round1(litersToDisplay(entry.liters)))
                      : '',
            cost: entry?.cost != null ? String(entry.cost) : '',
            mileage: entry?.mileage != null ? String(entry.mileage) : String(vehicle.currentMileage),
            is_full_tank: entry?.isFullTank ?? true,
            station: entry?.station ?? '',
            note: entry?.note ?? '',
            create_expense: card?.fundingSource === 'personal',
            fuel_card_id: cardId ? String(cardId) : '',
            currency: entry?.currency ?? card?.currency ?? defaultCurrency,
            volume_unit: entry?.volumeUnit ?? card?.volumeUnit ?? (unitSystem === 'imperial' ? 'us_gal' : 'l'),
            settled_amount: entry?.settledMoneyMinor != null ? String(entry.settledMoneyMinor / 100) : '',
            confirm_historical: false,
        };
    };

    const [form, setForm] = useState(seedForm);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    const [preview, setPreview] = useState<string | null>(null);
    const [idempotencyKey, setIdempotencyKey] = useState(() => crypto.randomUUID());
    const selectedCard = fuelCards.find((c) => String(c.id) === form.fuel_card_id) ?? null;

    useEffect(() => {
        if (open) {
            setForm(seedForm());
            setErrors({});
            setPreview(null);
            if (!entry) setIdempotencyKey(crypto.randomUUID());
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, entry?.id, prefillCardId]);

    const set = (k: keyof typeof form, v: string | boolean) => setForm((p) => ({ ...p, [k]: v }));

    const payload = () => {
        const litersValue = parseFloat(form.liters);
        const mileageValue = parseInt(form.mileage, 10);
        const card = selectedCard;
        return {
            filled_on: form.filled_on,
            liters: card
                ? form.volume_unit === 'l'
                    ? litersValue
                    : undefined
                : Number.isFinite(litersValue)
                  ? round2(displayToLiters(litersValue))
                  : form.liters,
            volume_quantity: card ? form.liters : undefined,
            volume_unit: card ? form.volume_unit : undefined,
            cost: form.cost,
            currency: card ? form.currency : undefined,
            settled_amount: card && form.settled_amount ? form.settled_amount : undefined,
            fuel_card_id: card ? card.id : undefined,
            confirm_historical: form.confirm_historical ? 1 : 0,
            mileage: Number.isFinite(mileageValue) ? (unitSystem === 'imperial' ? Math.round(mileageValue * 1.60934) : mileageValue) : form.mileage,
            is_full_tank: form.is_full_tank,
            station: form.station,
            note: form.note,
            ...((!editing && canExpense && card?.fundingSource !== 'employer') || (!editing && canExpense && !card)
                ? { create_expense: card ? form.create_expense : form.create_expense }
                : {}),
            ...(editing ? { _method: 'patch' } : { idempotency_key: idempotencyKey }),
        };
    };

    const refreshPreview = async () => {
        if (!selectedCard) {
            setPreview(null);
            return;
        }
        const res = await fetch(`/m/vehicles/${vehicle.id}/fuel-preview`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf(), 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(payload()),
        });
        const json = await res.json();
        if (!res.ok) {
            setErrors(json.errors ?? {});
            setPreview(json.errors?.settled_amount?.[0] ?? t('vehicles.fuel_fx_unresolved'));
            return;
        }
        setErrors({});
        const a = json.allowance;
        setPreview(
            [
                json.fxStatus ? t('vehicles.fuel_fx_status', { status: json.fxStatus }) : '',
                a?.moneyRemainingMinor != null
                    ? t('vehicles.fuel_card_remaining_amount', { amount: moneyMinor(a.moneyRemainingMinor, selectedCard.currency) })
                    : '',
                a?.volumeRemainingNl != null
                    ? t('vehicles.fuel_projected_volume', { amount: volumeTextCard(a.volumeRemainingNl, selectedCard.volumeUnit, t) })
                    : '',
            ]
                .filter(Boolean)
                .join(' · '),
        );
    };

    const submit = () => {
        if (selectedCard && selectedCard.currency !== form.currency && !form.settled_amount && selectedCard.moneyLimitMinor != null) {
            setErrors({ settled_amount: t('vehicles.fuel_fx_unresolved') });
            return;
        }
        setProcessing(true);
        const url = editing ? `/m/vehicles/${vehicle.id}/fuel/${entry!.id}` : `/m/vehicles/${vehicle.id}/fuel`;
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
            title={editing ? t('vehicles.edit_fuel') : t('vehicles.add_fuel')}
            footer={
                <Button
                    type="button"
                    onClick={submit}
                    disabled={processing || form.liters.trim() === '' || form.mileage.trim() === '' || form.filled_on === ''}
                    className="w-full"
                >
                    {t('vehicles.save')}
                </Button>
            }
        >
            <div className="flex flex-col gap-4 pb-1">
                {fuelCards.length > 0 && (
                    <Field label={t('vehicles.fuel_card_optional')} error={errors.fuel_card_id}>
                        <Picker
                            options={[
                                { value: '', label: t('vehicles.fuel_card_none') },
                                ...fuelCards.map((c) => ({ value: String(c.id), label: c.name })),
                            ]}
                            selected={[form.fuel_card_id || '']}
                            onChange={(v) => {
                                const id = v[0] === '' ? '' : (v[0] ?? '');
                                const card = fuelCards.find((c) => String(c.id) === id);
                                setForm((p) => ({
                                    ...p,
                                    fuel_card_id: id,
                                    currency: card?.currency ?? defaultCurrency,
                                    volume_unit: card?.volumeUnit ?? p.volume_unit,
                                    create_expense: card?.fundingSource === 'personal',
                                }));
                            }}
                        />
                    </Field>
                )}
                {selectedCard?.fundingSource === 'employer' && <p className="text-sm">{t('vehicles.fuel_card_employer_no_spend')}</p>}
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={t('vehicles.completed_date')} error={errors.filled_on}>
                        <Input type="date" value={form.filled_on} onChange={(e) => set('filled_on', e.target.value)} className="text-base" />
                        <LocaleDateHint value={form.filled_on} />
                    </Field>
                    <Field
                        label={
                            selectedCard
                                ? t('vehicles.fuel_liters', { unit: unitLabel(form.volume_unit, t) })
                                : t('vehicles.fuel_liters', { unit: volumeUnitLabel(unitSystem, t) })
                        }
                        error={errors.liters || errors.volume_quantity}
                    >
                        <Input
                            value={form.liters}
                            onChange={(e) => set('liters', e.target.value)}
                            inputMode="decimal"
                            placeholder=""
                            className="text-base"
                        />
                    </Field>
                    {selectedCard && (
                        <Field label={t('vehicles.fuel_card_volume_unit')}>
                            <Picker
                                searchable={false}
                                options={[
                                    { value: 'l', label: t('vehicles.fuel_card_unit_l') },
                                    { value: 'us_gal', label: t('vehicles.fuel_card_unit_us') },
                                    { value: 'imp_gal', label: t('vehicles.fuel_card_unit_imp') },
                                ]}
                                selected={[form.volume_unit]}
                                onChange={(v) => set('volume_unit', v[0] ?? 'l')}
                            />
                        </Field>
                    )}
                    <Field label={t('vehicles.completed_mileage')} error={errors.mileage}>
                        <Input
                            value={form.mileage}
                            onChange={(e) => set('mileage', e.target.value)}
                            inputMode="numeric"
                            placeholder={fmtMileage(vehicle.currentMileage)}
                            className="text-base"
                        />
                    </Field>
                    <Field label={t('vehicles.completed_cost')} error={errors.cost}>
                        <Input
                            value={form.cost}
                            onChange={(e) => set('cost', e.target.value)}
                            inputMode="decimal"
                            placeholder=""
                            className="text-base"
                        />
                    </Field>
                    {selectedCard && (
                        <Field label={t('vehicles.fuel_original_currency')} error={errors.currency}>
                            <Picker
                                options={currencyOptions(currencies.length ? currencies : [defaultCurrency])}
                                selected={[form.currency]}
                                onChange={(v) => set('currency', v[0] ?? defaultCurrency)}
                            />
                        </Field>
                    )}
                    {selectedCard && selectedCard.currency !== form.currency && (
                        <Field label={t('vehicles.fuel_settled_amount', { currency: selectedCard.currency })} error={errors.settled_amount}>
                            <Input
                                value={form.settled_amount}
                                onChange={(e) => set('settled_amount', e.target.value)}
                                inputMode="decimal"
                                className="text-base"
                            />
                        </Field>
                    )}
                    <Field label={t('vehicles.fuel_station')} error={errors.station}>
                        <Input
                            value={form.station}
                            onChange={(e) => set('station', e.target.value)}
                            placeholder={t('vehicles.fuel_station_placeholder')}
                            className="text-base"
                        />
                    </Field>
                </div>

                <label className="flex items-center gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={form.is_full_tank}
                        onChange={(e) => set('is_full_tank', e.target.checked)}
                        className="size-4 rounded border"
                    />
                    <span className="text-text-secondary">{t('vehicles.fuel_full_tank')}</span>
                </label>
                <p className="text-muted-foreground -mt-2 text-xs">{t('vehicles.fuel_full_tank_hint')}</p>

                <Field label={t('vehicles.notes_label')} error={errors.note}>
                    <textarea
                        value={form.note}
                        onChange={(e) => set('note', e.target.value)}
                        rows={2}
                        className="border-input bg-surface-card focus-visible:ring-ring w-full rounded-lg border px-3 py-2 text-base focus-visible:ring-2 focus-visible:outline-none"
                    />
                </Field>

                {!editing && canExpense && selectedCard?.fundingSource !== 'employer' && (
                    <label className="flex items-center gap-2 text-sm">
                        <input
                            type="checkbox"
                            checked={form.create_expense}
                            onChange={(e) => set('create_expense', e.target.checked)}
                            className="size-4 rounded border"
                        />
                        <span className="text-text-secondary">
                            {selectedCard ? t('vehicles.fuel_card_personal_spend') : t('vehicles.fuel_add_to_spending')}
                        </span>
                    </label>
                )}
                {selectedCard && (
                    <>
                        <Button type="button" variant="outline" onClick={() => void refreshPreview()}>
                            {t('vehicles.fuel_preview_allowance')}
                        </Button>
                        {preview && <p className="text-muted-foreground text-sm">{preview}</p>}
                        {(errors.filled_on || form.confirm_historical) && (
                            <label className="flex items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={form.confirm_historical}
                                    onChange={(e) => set('confirm_historical', e.target.checked)}
                                    className="size-4"
                                />
                                {t('vehicles.fuel_confirm_historical')}
                            </label>
                        )}
                    </>
                )}
            </div>
        </ResponsiveModal>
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

function IconButton({ label, onClick, children }: { label: string; onClick: () => void; children: ReactNode }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-label={label}
            className="text-muted-foreground hover:text-primary hover:bg-surface flex size-8 items-center justify-center rounded-lg transition-colors"
        >
            {children}
        </button>
    );
}

const round1 = (n: number): number => Math.round(n * 10) / 10;
const round2 = (n: number): number => Math.round(n * 100) / 100;

function todayIso(): string {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
}
