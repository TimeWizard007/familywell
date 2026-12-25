import { Head, router } from '@inertiajs/react';
import { useMemo, useState, type ReactNode } from 'react';

import { IconPicker } from '@/components/icon-picker';
import InputError from '@/components/input-error';
import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { CATEGORY_COLORS } from '@/lib/categories';
import { billingPeriodContaining, volumeLimitInput, type FuelCard } from '@/lib/fuel-cards';
import { dayText, useT } from '@/lib/i18n';
import { currencyOptions } from '@/lib/money';
import type { BreadcrumbItem } from '@/types';

type Member = { id: number; name: string };
type VehicleOpt = { id: number; name: string };

type Props = {
    card: FuelCard | null;
    canManage: boolean;
    canChangeVisibility?: boolean;
    members: Member[];
    vehicles: VehicleOpt[];
    currencies: string[];
    defaultCurrency: string;
    currentUserId: number;
    today: string;
    configEffectiveOn?: string | null;
};

export default function FuelCardForm({
    card,
    members,
    vehicles,
    currencies,
    defaultCurrency,
    currentUserId,
    today,
    configEffectiveOn,
    canChangeVisibility = true,
}: Props) {
    const t = useT();
    const editing = card !== null;
    const [form, setForm] = useState({
        name: card?.name ?? '',
        description: card?.description ?? '',
        icon: card?.icon ?? 'fuel',
        color: card?.color ?? CATEGORY_COLORS[0],
        assigned_user_id:
            (card?.visibility ?? 'private') === 'private' ? String(currentUserId) : card?.assignedUserId ? String(card.assignedUserId) : '',
        vehicle_id: card?.vehicleId ? String(card.vehicleId) : '',
        funding_source: card?.fundingSource ?? 'personal',
        currency: card?.currency ?? defaultCurrency,
        volume_unit: card?.volumeUnit ?? 'l',
        billing_start_day: String(card?.billingStartDay ?? 1),
        money_limit: card?.moneyLimitMinor != null ? String(card.moneyLimitMinor / 100) : '',
        volume_limit: card?.volumeLimitNl != null ? volumeLimitInput(card.volumeLimitNl, card.volumeUnit) : '',
        rollover_money: card?.rolloverMoney ?? false,
        rollover_volume: card?.rolloverVolume ?? false,
        notify_enabled: card?.notifyEnabled ?? true,
        notify_80: card?.notify80 ?? true,
        notify_90: card?.notify90 ?? true,
        notify_100: card?.notify100 ?? true,
        notify_exceeded: card?.notifyExceeded ?? true,
        notify_renewed: card?.notifyRenewed ?? true,
        notify_pre_renewal: card?.notifyPreRenewal ?? true,
        visibility: card?.visibility ?? 'private',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const period = useMemo(() => billingPeriodContaining(today, Number(form.billing_start_day) || 1), [today, form.billing_start_day]);

    const set = (k: keyof typeof form, v: string | boolean) => setForm((p) => ({ ...p, [k]: v }));

    const submit = () => {
        const payload = {
            ...form,
            assigned_user_id: form.visibility === 'private' ? currentUserId : form.assigned_user_id || null,
            vehicle_id: form.vehicle_id || null,
            money_limit: form.money_limit || null,
            volume_limit: form.volume_limit || null,
            billing_start_day: Number(form.billing_start_day),
            ...(editing ? { _method: 'patch' } : {}),
        };
        const flags = [
            'rollover_money',
            'rollover_volume',
            'notify_enabled',
            'notify_80',
            'notify_90',
            'notify_100',
            'notify_exceeded',
            'notify_renewed',
            'notify_pre_renewal',
        ] as const;
        for (const flag of flags) {
            (payload as Record<string, unknown>)[flag] = form[flag] ? 1 : 0;
        }
        if (!canChangeVisibility) {
            delete (payload as Record<string, unknown>).visibility;
        }
        router.post(editing ? `/m/vehicles/fuel-cards/${card!.id}` : '/m/vehicles/fuel-cards', payload, {
            onError: (e) => setErrors(e as Record<string, string>),
        });
    };

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('vehicles.title'), href: '/m/vehicles' },
        { title: t('vehicles.fuel_cards'), href: '/m/vehicles/fuel-cards' },
        {
            title: editing ? t('vehicles.fuel_card_edit') : t('vehicles.fuel_card_add'),
            href: editing ? `/m/vehicles/fuel-cards/${card!.id}/edit` : '/m/vehicles/fuel-cards/new',
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={editing ? t('vehicles.fuel_card_edit') : t('vehicles.fuel_card_add')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4">
                <h1 className="font-heading text-primary text-2xl">{editing ? t('vehicles.fuel_card_edit') : t('vehicles.fuel_card_add')}</h1>
                <p className="text-muted-foreground text-sm">{t('vehicles.fuel_card_no_pan')}</p>
                {editing && configEffectiveOn && (
                    <p className="text-muted-foreground text-sm">{t('vehicles.fuel_card_config_effective', { date: dayText(configEffectiveOn) })}</p>
                )}
                <p className="text-sm">
                    {t('vehicles.fuel_card_period_preview', {
                        start: dayText(period.startsOn),
                        end: dayText(period.endsOn),
                        renew: dayText(period.renewsOn),
                    })}
                </p>

                <Field label={t('vehicles.fuel_card_name')} error={errors.name}>
                    <Input value={form.name} onChange={(e) => set('name', e.target.value)} className="text-base" maxLength={80} />
                </Field>
                <Field label={t('vehicles.fuel_card_visibility')} error={errors.visibility}>
                    <Picker
                        searchable={false}
                        options={[
                            { value: 'private', label: t('vehicles.fuel_card_visibility_private') },
                            { value: 'family', label: t('vehicles.fuel_card_visibility_family') },
                        ]}
                        selected={[form.visibility]}
                        disabled={!canChangeVisibility}
                        onChange={(v) => {
                            if (!canChangeVisibility) return;
                            const visibility = v[0] === 'family' ? 'family' : 'private';
                            setForm((p) => ({
                                ...p,
                                visibility,
                                assigned_user_id: visibility === 'private' ? String(currentUserId) : p.assigned_user_id,
                            }));
                        }}
                    />
                    <p className="text-muted-foreground text-xs">
                        {form.visibility === 'family'
                            ? t('vehicles.fuel_card_visibility_family_hint')
                            : t('vehicles.fuel_card_visibility_private_hint')}
                    </p>
                </Field>
                <Field label={t('vehicles.fuel_card_description')} error={errors.description}>
                    <Input value={form.description} onChange={(e) => set('description', e.target.value)} className="text-base" />
                </Field>
                <div className="flex flex-wrap items-end gap-3">
                    <div className="grid gap-1.5">
                        <Label>{t('vehicles.fuel_card_icon')}</Label>
                        <IconPicker value={form.icon} onChange={(icon) => set('icon', icon ?? 'fuel')} className="size-11" />
                    </div>
                    <div className="grid min-w-0 flex-1 gap-1.5">
                        <Label>{t('vehicles.fuel_card_color')}</Label>
                        <div className="flex flex-wrap gap-2">
                            {CATEGORY_COLORS.map((hex) => (
                                <button
                                    key={hex}
                                    type="button"
                                    aria-label={t('vehicles.fuel_card_color')}
                                    aria-pressed={form.color === hex}
                                    className="size-11 rounded-full border-2"
                                    style={{ background: hex, borderColor: form.color === hex ? 'currentColor' : 'transparent' }}
                                    onClick={() => set('color', hex)}
                                />
                            ))}
                        </div>
                    </div>
                </div>

                <Field label={t('vehicles.fuel_card_assignee')} error={errors.assigned_user_id}>
                    {form.visibility === 'private' ? (
                        <p className="text-sm">{t('vehicles.fuel_card_private_notify')}</p>
                    ) : (
                        <Picker
                            options={[
                                { value: '', label: t('vehicles.fuel_card_anyone') },
                                ...members.map((m) => ({ value: String(m.id), label: m.name })),
                            ]}
                            selected={form.assigned_user_id ? [form.assigned_user_id] : ['']}
                            onChange={(v) => set('assigned_user_id', v[0] === '' ? '' : (v[0] ?? ''))}
                        />
                    )}
                </Field>
                <Field label={t('vehicles.fuel_card_default_vehicle')} error={errors.vehicle_id}>
                    <Picker
                        options={[{ value: '', label: t('vehicles.choose') }, ...vehicles.map((v) => ({ value: String(v.id), label: v.name }))]}
                        selected={form.vehicle_id ? [form.vehicle_id] : ['']}
                        onChange={(v) => set('vehicle_id', v[0] === '' ? '' : (v[0] ?? ''))}
                    />
                </Field>
                <Field label={t('vehicles.fuel_card_funding')} error={errors.funding_source}>
                    <Picker
                        searchable={false}
                        options={[
                            { value: 'personal', label: t('vehicles.fuel_card_personal') },
                            { value: 'employer', label: t('vehicles.fuel_card_employer') },
                        ]}
                        selected={[form.funding_source]}
                        onChange={(v) => set('funding_source', v[0] ?? 'personal')}
                    />
                </Field>
                <Field label={t('vehicles.fuel_card_currency')} error={errors.currency}>
                    <Picker
                        options={currencyOptions(currencies)}
                        selected={[form.currency]}
                        onChange={(v) => set('currency', v[0] ?? defaultCurrency)}
                    />
                </Field>
                <Field label={t('vehicles.fuel_card_volume_unit')} error={errors.volume_unit}>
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
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={t('vehicles.fuel_card_money_limit')} error={errors.money_limit}>
                        <Input
                            value={form.money_limit}
                            onChange={(e) => set('money_limit', e.target.value)}
                            inputMode="decimal"
                            className="text-base"
                        />
                    </Field>
                    <Field label={t('vehicles.fuel_card_volume_limit')} error={errors.volume_limit}>
                        <Input
                            value={form.volume_limit}
                            onChange={(e) => set('volume_limit', e.target.value)}
                            inputMode="decimal"
                            className="text-base"
                        />
                    </Field>
                </div>
                <Field label={t('vehicles.fuel_card_billing_day')} error={errors.billing_start_day}>
                    <Input
                        type="number"
                        min={1}
                        max={31}
                        value={form.billing_start_day}
                        onChange={(e) => set('billing_start_day', e.target.value)}
                        className="text-base"
                    />
                </Field>
                <Toggle
                    label={t('vehicles.fuel_card_rollover_money')}
                    on={form.rollover_money}
                    onToggle={() => set('rollover_money', !form.rollover_money)}
                />
                <Toggle
                    label={t('vehicles.fuel_card_rollover_volume')}
                    on={form.rollover_volume}
                    onToggle={() => set('rollover_volume', !form.rollover_volume)}
                />

                <h2 className="font-heading text-primary text-lg">{t('vehicles.fuel_card_notifications')}</h2>
                <Toggle
                    label={t('vehicles.fuel_card_notify_master')}
                    on={form.notify_enabled}
                    onToggle={() => set('notify_enabled', !form.notify_enabled)}
                />
                <Toggle label={t('vehicles.fuel_card_notify_80')} on={form.notify_80} onToggle={() => set('notify_80', !form.notify_80)} />
                <Toggle label={t('vehicles.fuel_card_notify_90')} on={form.notify_90} onToggle={() => set('notify_90', !form.notify_90)} />
                <Toggle label={t('vehicles.fuel_card_notify_100')} on={form.notify_100} onToggle={() => set('notify_100', !form.notify_100)} />
                <Toggle
                    label={t('vehicles.fuel_card_notify_exceeded_label')}
                    on={form.notify_exceeded}
                    onToggle={() => set('notify_exceeded', !form.notify_exceeded)}
                />
                <Toggle
                    label={t('vehicles.fuel_card_notify_renewed')}
                    on={form.notify_renewed}
                    onToggle={() => set('notify_renewed', !form.notify_renewed)}
                />
                <Toggle
                    label={t('vehicles.fuel_card_notify_pre')}
                    on={form.notify_pre_renewal}
                    onToggle={() => set('notify_pre_renewal', !form.notify_pre_renewal)}
                />

                <Button type="button" onClick={submit} disabled={form.name.trim() === ''}>
                    {t('vehicles.save')}
                </Button>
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

function Toggle({ label, on, onToggle }: { label: string; on: boolean; onToggle: () => void }) {
    return (
        <label className="flex min-h-11 items-center gap-2 text-sm">
            <input type="checkbox" checked={on} onChange={onToggle} className="size-4 rounded border" />
            <span>{label}</span>
        </label>
    );
}
