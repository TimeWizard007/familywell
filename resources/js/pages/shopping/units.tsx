import { Head } from '@inertiajs/react';
import { useState } from 'react';

import { SettingsPage } from '@/components/settings-ui';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { xsrf } from '@/lib/save';

type Unit = { id: number; slug: string; name: string; archived: boolean };

// Quantity units, from Shopping settings. Built-in units are not listed: they stay the symbols the
// quantity text already uses. A custom name can be renamed, archived, and restored. It is not deleted.
export default function QuantityUnits({ units: initial }: { units: Unit[] }) {
    const t = useT();
    const [units, setUnits] = useState(initial);
    const [drafts, setDrafts] = useState<Record<number, string>>(() => Object.fromEntries(initial.map((u) => [u.id, u.name])));
    const [creating, setCreating] = useState('');
    const [busy, setBusy] = useState<number | 'new' | null>(null);
    const [error, setError] = useState<{ id: number | 'new'; text: string } | null>(null);

    const send = async (url: string, method: 'POST' | 'PATCH', body: Record<string, unknown>) => {
        const res = await fetch(url, {
            method,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            body: JSON.stringify(body),
        });
        const payload = (await res.json().catch(() => null)) as { id?: number; slug?: string; name?: string; archived?: boolean; message?: string; errors?: { name?: string[] } } | null;
        if (!res.ok) {
            return { ok: false as const, text: payload?.errors?.name?.[0] ?? payload?.message ?? t('shopping.quantity_unit_invalid') };
        }
        return { ok: true as const, unit: payload };
    };

    const create = async () => {
        const name = creating.trim();
        if (!name || busy) return;
        setBusy('new');
        setError(null);
        try {
            const result = await send(route('shopping.units.store'), 'POST', { name });
            if (!result.ok || !result.unit?.id || !result.unit.slug || !result.unit.name) {
                setError({ id: 'new', text: result.ok ? t('shopping.quantity_unit_invalid') : result.text });
                return;
            }
            const unit: Unit = { id: result.unit.id, slug: result.unit.slug, name: result.unit.name, archived: false };
            setUnits((prev) => [...prev, unit]);
            setDrafts((prev) => ({ ...prev, [unit.id]: unit.name }));
            setCreating('');
        } finally {
            setBusy(null);
        }
    };

    const rename = async (unit: Unit) => {
        const name = (drafts[unit.id] ?? '').trim();
        if (!name || busy) return;
        setBusy(unit.id);
        setError(null);
        try {
            const result = await send(route('shopping.units.update', unit.id), 'PATCH', { name });
            if (!result.ok || !result.unit?.name) {
                setError({ id: unit.id, text: result.ok ? t('shopping.quantity_unit_invalid') : result.text });
                return;
            }
            setUnits((prev) => prev.map((u) => (u.id === unit.id ? { ...u, name: result.unit?.name ?? u.name } : u)));
            setDrafts((prev) => ({ ...prev, [unit.id]: result.unit?.name ?? name }));
        } finally {
            setBusy(null);
        }
    };

    const setArchived = async (unit: Unit, archived: boolean) => {
        if (busy) return;
        setBusy(unit.id);
        setError(null);
        try {
            const result = await send(route('shopping.units.update', unit.id), 'PATCH', { archived });
            if (!result.ok) {
                setError({ id: unit.id, text: result.text });
                return;
            }
            setUnits((prev) => prev.map((u) => (u.id === unit.id ? { ...u, archived } : u)));
        } finally {
            setBusy(null);
        }
    };

    const active = units.filter((u) => !u.archived).sort((a, b) => a.name.localeCompare(b.name));
    const archived = units.filter((u) => u.archived).sort((a, b) => a.name.localeCompare(b.name));

    const row = (unit: Unit) => (
        <li key={unit.id} className="grid gap-2 border-b p-3 last:border-b-0" data-testid={`unit-row-${unit.slug}`}>
            <Input
                value={drafts[unit.id] ?? unit.name}
                onChange={(e) => setDrafts((prev) => ({ ...prev, [unit.id]: e.target.value }))}
                aria-label={t('shopping.unit_name')}
                maxLength={40}
                className="h-11"
                data-testid={`unit-name-${unit.slug}`}
            />
            <div className="flex flex-wrap gap-2">
                <Button type="button" className="min-h-11 flex-1" disabled={busy !== null} data-testid={`unit-rename-${unit.slug}`} onClick={() => void rename(unit)}>
                    {t('shopping.unit_rename')}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    className="min-h-11 flex-1"
                    disabled={busy !== null}
                    data-testid={`unit-archive-${unit.slug}`}
                    onClick={() => void setArchived(unit, !unit.archived)}
                >
                    {unit.archived ? t('shopping.unit_restore') : t('shopping.unit_archive')}
                </Button>
            </div>
            {error?.id === unit.id && (
                <p role="alert" className="text-destructive text-sm" data-testid={`unit-error-${unit.slug}`}>
                    {error.text}
                </p>
            )}
        </li>
    );

    return (
        <AppLayout hideMobileHeader breadcrumbs={[{ title: t('shopping.units_title'), href: '/m/shopping/settings/units' }]}>
            <Head title={t('shopping.units_title')} />
            <SettingsPage back={{ href: '/m/shopping/settings', label: t('shopping.settings_short') }} title={t('shopping.units_title')} lede={t('shopping.units_sub')}>
                <div className="grid gap-2">
                    <h2 className="text-muted-foreground px-1 font-mono text-xs font-semibold tracking-[0.12em] uppercase">{t('shopping.quantity_add_unit')}</h2>
                    <div className="bg-surface-card grid gap-2 rounded-[22px] border p-3">
                        <Input
                            value={creating}
                            onChange={(e) => {
                                setCreating(e.target.value);
                                if (error?.id === 'new') setError(null);
                            }}
                            aria-label={t('shopping.unit_name')}
                            placeholder={t('shopping.unit_name')}
                            maxLength={40}
                            className="h-11"
                            data-testid="units-create-name"
                        />
                        <Button type="button" className="min-h-11" disabled={!creating.trim() || busy !== null} data-testid="units-create" onClick={() => void create()}>
                            {t('shopping.quantity_add')}
                        </Button>
                        {error?.id === 'new' && (
                            <p role="alert" className="text-destructive text-sm" data-testid="units-create-error">
                                {error.text}
                            </p>
                        )}
                    </div>
                </div>

                {active.length > 0 && (
                    <section className="grid gap-2">
                        <h2 className="text-muted-foreground px-1 font-mono text-xs font-semibold tracking-[0.12em] uppercase">{t('shopping.units_active')}</h2>
                        <ul className="bg-surface-card rounded-[22px] border">{active.map(row)}</ul>
                    </section>
                )}

                {archived.length > 0 && (
                    <section className="grid gap-2">
                        <h2 className="text-muted-foreground px-1 font-mono text-xs font-semibold tracking-[0.12em] uppercase">{t('shopping.units_archived_heading')}</h2>
                        <ul className="bg-surface-card rounded-[22px] border">{archived.map(row)}</ul>
                    </section>
                )}

                {units.length === 0 && <p className="text-muted-foreground px-1 text-sm">{t('shopping.units_empty')}</p>}
            </SettingsPage>
        </AppLayout>
    );
}
