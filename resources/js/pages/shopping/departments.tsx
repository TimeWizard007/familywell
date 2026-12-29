import { Head } from '@inertiajs/react';
import { ChevronDown, ChevronUp } from 'lucide-react';
import { useState } from 'react';

import { ConfirmDialog } from '@/components/confirm-dialog';
import { RequiredMark } from '@/components/required-mark';
import { SettingsPage } from '@/components/settings-ui';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { xsrf } from '@/lib/save';
import { AISLE_ICON_KEYS, aisleIcon } from '@/lib/shopping';

type Blocker = { key: string; count: number; message: string };
type Department = {
    id: number;
    slug: string;
    name: string;
    label: string;
    icon: string;
    archived: boolean;
    position: number;
    builtin?: boolean;
    canDelete?: boolean;
    blockers?: Blocker[];
};

// Family departments, from Shopping settings. A name the family types is stored as they wrote it.
// Other stays available. Archiving hides a department from new items and leaves the ones that already use it.
export default function Departments({ departments: initial, canManage = false }: { departments: Department[]; canManage?: boolean }) {
    const t = useT();
    const [departments, setDepartments] = useState(initial);
    const [drafts, setDrafts] = useState<Record<number, string>>(() => Object.fromEntries(initial.map((d) => [d.id, d.label])));
    const [creating, setCreating] = useState('');
    const [icon, setIcon] = useState('basket');
    const [pickingNew, setPickingNew] = useState(false);
    const [iconsFor, setIconsFor] = useState<number | null>(null);
    const [query, setQuery] = useState('');
    const [busy, setBusy] = useState<number | 'new' | null>(null);
    const [error, setError] = useState<{ id: number | 'new'; text: string } | null>(null);
    const [askDelete, setAskDelete] = useState<Department | null>(null);

    const send = async (url: string, method: 'POST' | 'PATCH' | 'DELETE', body?: Record<string, unknown>) => {
        const res = await fetch(url, {
            method,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        const payload = (await res.json().catch(() => null)) as
            | (Department & { message?: string; errors?: { name?: string[]; icon?: string[]; department?: string[] } })
            | null;
        if (!res.ok) {
            return {
                ok: false as const,
                text:
                    payload?.errors?.department?.[0] ??
                    payload?.errors?.name?.[0] ??
                    payload?.errors?.icon?.[0] ??
                    payload?.message ??
                    t('shopping.department_name_invalid'),
            };
        }
        return { ok: true as const, department: payload };
    };

    const replace = (department: Department) => {
        setDepartments((prev) => prev.map((d) => (d.id === department.id ? department : d)));
        setDrafts((prev) => ({ ...prev, [department.id]: department.label }));
    };

    const create = async () => {
        const name = creating.trim();
        if (!name || busy) return;
        setBusy('new');
        setError(null);
        try {
            const result = await send(route('shopping.departments.store'), 'POST', { name, icon });
            if (!result.ok || !result.department?.id) {
                setError({ id: 'new', text: result.ok ? t('shopping.department_name_invalid') : result.text });
                return;
            }
            const department = result.department;
            setDepartments((prev) => [...prev, department]);
            setDrafts((prev) => ({ ...prev, [department.id]: department.label }));
            setCreating('');
            setIcon('basket');
        } finally {
            setBusy(null);
        }
    };

    const rename = async (department: Department) => {
        const name = (drafts[department.id] ?? '').trim();
        if (!name || busy || department.slug === 'other') return;
        setBusy(department.id);
        setError(null);
        try {
            const result = await send(route('shopping.departments.update', department.id), 'PATCH', { name });
            if (!result.ok || !result.department?.name) {
                setError({ id: department.id, text: result.ok ? t('shopping.department_name_invalid') : result.text });
                return;
            }
            replace({ ...department, ...result.department });
        } finally {
            setBusy(null);
        }
    };

    const chooseIcon = async (department: Department, next: string) => {
        if (busy || department.slug === 'other') return;
        setBusy(department.id);
        setError(null);
        try {
            const result = await send(route('shopping.departments.update', department.id), 'PATCH', { icon: next });
            if (!result.ok || !result.department) {
                setError({ id: department.id, text: result.ok ? t('shopping.department_icon_invalid') : result.text });
                return;
            }
            replace({ ...department, ...result.department });
            setIconsFor(null);
        } finally {
            setBusy(null);
        }
    };

    const setArchived = async (department: Department, archived: boolean) => {
        if (busy || department.slug === 'other') return;
        setBusy(department.id);
        setError(null);
        try {
            const result = await send(route('shopping.departments.update', department.id), 'PATCH', { archived });
            if (!result.ok || !result.department) {
                setError({ id: department.id, text: result.ok ? t('shopping.department_protected') : result.text });
                return;
            }
            replace({ ...department, ...result.department });
        } finally {
            setBusy(null);
        }
    };

    const remove = async (department: Department) => {
        if (busy) return;
        setBusy(department.id);
        setError(null);
        try {
            const result = await send(route('shopping.departments.destroy', department.id), 'DELETE');
            if (!result.ok) {
                setError({ id: department.id, text: result.text });
                return;
            }
            setDepartments((prev) => prev.filter((d) => d.id !== department.id));
        } finally {
            setBusy(null);
            setAskDelete(null);
        }
    };

    const move = async (slug: string, by: -1 | 1) => {
        const active = departments.filter((d) => !d.archived);
        const index = active.findIndex((d) => d.slug === slug);
        const next = index + by;
        if (index < 0 || next < 0 || next >= active.length || busy) return;
        const ordered = [...active];
        const [row] = ordered.splice(index, 1);
        ordered.splice(next, 0, row);
        const archived = departments.filter((d) => d.archived);
        const slugs = [...ordered, ...archived].map((d) => d.slug);
        setDepartments([...ordered, ...archived]);
        setError(null);
        const res = await fetch(route('shopping.departments.reorder'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            body: JSON.stringify({ slugs }),
        });
        if (!res.ok) setDepartments(departments);
    };

    const needle = query.trim().toLocaleLowerCase();
    const matches = (d: Department) => !needle || d.label.toLocaleLowerCase().includes(needle) || (drafts[d.id] ?? '').toLocaleLowerCase().includes(needle);
    const active = departments.filter((d) => !d.archived && matches(d));
    const archived = departments.filter((d) => d.archived && matches(d));
    const IconButtons = ({ selected, onPick }: { selected: string; onPick: (key: string) => void }) => (
        <div className="flex flex-wrap gap-2">
            {AISLE_ICON_KEYS.map((key) => {
                const Icon = aisleIcon(key);
                const on = key === selected;
                return (
                    <button
                        key={key}
                        type="button"
                        aria-label={key}
                        aria-pressed={on}
                        data-testid={`department-icon-${key}`}
                        onClick={() => onPick(key)}
                        className={
                            'flex size-11 items-center justify-center rounded-lg focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden ' +
                            (on ? 'bg-accent-strong text-accent-strong-foreground' : 'bg-surface text-primary')
                        }
                    >
                        <Icon className="size-5" aria-hidden />
                    </button>
                );
            })}
        </div>
    );

    const blockedText = (department: Department) => {
        if (department.builtin) return t('shopping.department_delete_builtin');
        const parts = (department.blockers ?? []).map((row) => row.message);
        return [t('shopping.department_delete_blocked'), ...parts, t('shopping.department_delete_hint')].join(' ');
    };

    const row = (department: Department) => {
        const Icon = aisleIcon(department.icon);
        const locked = department.slug === 'other';
        const custom = !department.builtin && !locked;
        return (
            <div key={department.id} data-testid={`department-row-${department.slug}`} className="grid gap-2 rounded-xl border p-3">
                <div className="flex flex-wrap items-center gap-2">
                    <button
                        type="button"
                        className="bg-surface text-primary flex size-11 shrink-0 items-center justify-center rounded-lg"
                        aria-label={t('shopping.change_icon')}
                        disabled={locked}
                        onClick={() => setIconsFor((id) => (id === department.id ? null : department.id))}
                    >
                        <Icon className="size-5" aria-hidden />
                    </button>
                    <Input
                        value={drafts[department.id] ?? department.name}
                        onChange={(e) => setDrafts((prev) => ({ ...prev, [department.id]: e.target.value }))}
                        aria-label={t('shopping.department_name')}
                        maxLength={60}
                        disabled={locked}
                        className="h-11 min-w-0 flex-1 basis-40"
                    />
                    {!locked && !department.archived && (
                        <Button type="button" variant="outline" className="min-h-11" disabled={busy === department.id} onClick={() => void rename(department)}>
                            {t('shopping.department_rename')}
                        </Button>
                    )}
                    {!department.archived && (
                        <>
                            <Button type="button" variant="outline" size="icon" className="size-11" aria-label={t('shopping.move_up')} data-testid={`department-up-${department.slug}`} onClick={() => void move(department.slug, -1)}>
                                <ChevronUp />
                            </Button>
                            <Button type="button" variant="outline" size="icon" className="size-11" aria-label={t('shopping.move_down')} data-testid={`department-down-${department.slug}`} onClick={() => void move(department.slug, 1)}>
                                <ChevronDown />
                            </Button>
                        </>
                    )}
                    {!locked && (
                        <Button type="button" variant="outline" className="min-h-11" data-testid={`department-${department.archived ? 'restore' : 'archive'}-${department.slug}`} disabled={busy === department.id} onClick={() => void setArchived(department, !department.archived)}>
                            {department.archived ? t('shopping.department_restore') : t('shopping.department_archive')}
                        </Button>
                    )}
                    {canManage && custom && (
                        <Button
                            type="button"
                            variant="outline"
                            className="min-h-11"
                            data-testid={`department-delete-${department.slug}`}
                            disabled={busy === department.id}
                            onClick={() => {
                                if (department.canDelete) setAskDelete(department);
                                else setError({ id: department.id, text: blockedText(department) });
                            }}
                        >
                            {t('shopping.department_delete')}
                        </Button>
                    )}
                </div>
                {locked && <p className="text-muted-foreground text-sm">{t('shopping.department_protected')}</p>}
                {custom && !department.canDelete && (
                    <p className="text-muted-foreground text-sm">{blockedText(department)}</p>
                )}
                {iconsFor === department.id && !locked && <IconButtons selected={department.icon} onPick={(key) => void chooseIcon(department, key)} />}
                {error?.id === department.id && (
                    <p role="alert" className="text-destructive text-sm">
                        {error.text}
                    </p>
                )}
            </div>
        );
    };

    return (
        <AppLayout hideMobileHeader breadcrumbs={[{ title: t('shopping.departments_title'), href: '/m/shopping/settings/departments' }]}>
            <Head title={t('shopping.departments_title')} />
            <SettingsPage back={{ href: '/m/shopping/settings', label: t('shopping.shopping_settings') }} title={t('shopping.departments_title')}>
                <p className="text-muted-foreground px-1 text-sm">{t('shopping.departments_sub')}</p>
                <div className="grid gap-3 rounded-xl border p-3">
                    <Label htmlFor="department-create-name">
                        {t('shopping.department_name')}
                        <RequiredMark />
                    </Label>
                    <Input
                        id="department-create-name"
                        value={creating}
                        onChange={(e) => {
                            setCreating(e.target.value);
                            setError(null);
                        }}
                        placeholder={t('shopping.department_add')}
                        aria-label={t('shopping.department_name')}
                        maxLength={60}
                        className="h-11"
                        data-testid="department-create-name"
                    />
                    <button type="button" className="bg-surface text-primary flex size-11 items-center justify-center rounded-lg" aria-label={t('shopping.change_icon')} aria-expanded={pickingNew} onClick={() => setPickingNew((v) => !v)}>
                        {(() => {
                            const Icon = aisleIcon(icon);
                            return <Icon className="size-5" aria-hidden />;
                        })()}
                    </button>
                    {pickingNew && <IconButtons selected={icon} onPick={setIcon} />}
                    <Button type="button" className="min-h-11 w-fit" disabled={!creating.trim() || busy === 'new'} data-testid="department-create-add" onClick={() => void create()}>
                        {t('shopping.department_add')}
                    </Button>
                    {error?.id === 'new' && (
                        <p role="alert" className="text-destructive text-sm" data-testid="department-create-error">
                            {error.text}
                        </p>
                    )}
                </div>
                <Input
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder={t('shopping.department_search')}
                    aria-label={t('shopping.department_search')}
                    className="h-11"
                    data-testid="department-manage-search"
                />
                {departments.length === 0 && <p className="text-muted-foreground px-1 text-sm">{t('shopping.departments_empty')}</p>}
                {active.length > 0 && (
                    <div className="grid gap-2">
                        <h2 className="text-muted-foreground px-1 text-xs font-semibold tracking-wide uppercase">{t('shopping.departments_active')}</h2>
                        {active.map(row)}
                    </div>
                )}
                {archived.length > 0 && (
                    <div className="grid gap-2">
                        <h2 className="text-muted-foreground px-1 text-xs font-semibold tracking-wide uppercase">{t('shopping.departments_archived_heading')}</h2>
                        {archived.map(row)}
                    </div>
                )}
            </SettingsPage>
            <ConfirmDialog
                open={askDelete !== null}
                title={t('shopping.department_delete')}
                description={t('shopping.department_delete_confirm')}
                confirmLabel={t('shopping.department_delete')}
                cancelLabel={t('shopping.cancel')}
                pending={busy !== null}
                destructive
                onCancel={() => busy === null && setAskDelete(null)}
                onConfirm={() => askDelete && void remove(askDelete)}
            />
        </AppLayout>
    );
}
