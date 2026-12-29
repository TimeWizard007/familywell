import { openNewOnArrival } from '@/lib/create-intent';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, Check, ChevronDown, ChevronRight, ChevronUp, MapPin, Pencil, Plus, Trash2, X } from 'lucide-react';
import { FormEventHandler, useEffect, useRef, useState } from 'react';

import { IconPicker } from '@/components/icon-picker';
import InputError from '@/components/input-error';
import { RequiredMark } from '@/components/required-mark';
import { LucideIcon } from '@/components/lucide-icon';
import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useOptimistic } from '@/hooks/use-optimistic';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { byKey, locLabel, locationCrumb, warehouseLabel, type InvLocation } from '@/lib/inventory';
import { useInventoryRealtime } from '@/lib/inventory-realtime';
import { backClick } from '@/lib/nav-origin';
import { save } from '@/lib/save';
import type { BreadcrumbItem } from '@/types';

// A location card carries its item tallies plus the DB id used by the manage endpoints.
type LocRow = InvLocation & { id: number; count: number; low: number; empty: number; parentId?: number | null; depth?: number; archived?: boolean };

type WarehouseOpt = { id: number; name: string; key?: string | null; isDefault: boolean };
type Props = { locations: LocRow[]; warehouses?: WarehouseOpt[]; warehouseId?: number | null; query?: string; canManage: boolean; familyId?: number };

export default function InventoryLocations({ locations, warehouses = [], warehouseId = null, query = '', canManage, familyId }: Props) {
    const t = useT();
    useInventoryRealtime(familyId);
    const locMap = byKey(locations);
    const pageErrors = (usePage().props as { errors?: { location?: string } }).errors ?? {};
    const [q, setQ] = useState(query);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.locations_title'), href: '/m/inventory/locations' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('inventory.locations_title')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4 pb-24">
                <Link onClick={backClick} href="/m/inventory" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.title')}
                </Link>

                <header>
                    <h1 className="font-heading text-primary text-2xl">{t('inventory.locations_title')}</h1>
                    <p className="text-muted-foreground text-sm">{t('inventory.locations_subtitle')}</p>
                </header>
                <InputError message={pageErrors.location} />
                {warehouses.length > 0 ? (
                    <div className="flex flex-wrap gap-2" data-scroll-x>
                        <Link
                            href="/m/inventory/locations"
                            className={`rounded-full border px-3 py-1 text-xs ${warehouseId ? '' : 'bg-primary text-primary-foreground'}`}
                        >
                            {t('inventory.all_warehouses')}
                        </Link>
                        {warehouses
                            .filter((w) => !('archived' in w) || !(w as { archived?: boolean }).archived)
                            .map((w) => (
                                <Link
                                    key={w.id}
                                    href={`/m/inventory/locations?warehouse=${w.id}`}
                                    className={`rounded-full border px-3 py-1 text-xs ${warehouseId === w.id ? 'bg-primary text-primary-foreground' : ''}`}
                                >
                                    {warehouseLabel(t, { key: w.key, name: w.name })}
                                </Link>
                            ))}
                    </div>
                ) : null}

                <form
                    className="flex gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.get('/m/inventory/locations', { warehouse: warehouseId ?? undefined, q }, { preserveState: true });
                    }}
                >
                    <Input
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        placeholder={t('inventory.search_locations')}
                        className="text-base md:text-sm"
                    />
                    <Button type="submit" variant="outline">
                        {t('inventory.search_action')}
                    </Button>
                </form>

                {locations.length === 0 ? (
                    <p className="text-muted-foreground bg-surface-card rounded-xl border px-4 py-10 text-center text-sm">
                        {t('inventory.no_locations')}
                    </p>
                ) : (
                    <div className="grid grid-cols-1 gap-3 lg:grid-cols-2">
                        {locations.map((l) => (
                            <LocationRow key={l.key} l={l} canManage={canManage} locMap={locMap} locations={locations} />
                        ))}
                    </div>
                )}

                {canManage ? (
                    <AddForm locations={locations} warehouseId={warehouseId} />
                ) : (
                    <p className="text-muted-foreground text-xs">{t('inventory.manage_hint_admins')}</p>
                )}
            </div>
        </AppLayout>
    );
}

// One location card. Admins can rename it inline, change its icon (via the IconPicker tile) and delete it
// — this now covers the seeded defaults (Kitchen/Pantry/…) too, not just custom locations. A delete is
// blocked while any item still uses the location; we surface the exact count inline instead of orphaning.
function LocationRow({
    l,
    canManage,
    locMap,
    locations,
}: {
    l: LocRow;
    canManage: boolean;
    locMap: Record<string, InvLocation>;
    locations: LocRow[];
}) {
    const t = useT();
    const [editing, setEditing] = useState(false);
    const [name, setName] = useState('');
    const [blocked, setBlocked] = useState(false); // set when a delete is attempted while the location is in use
    // Optimistic overlays: icon/name show the picked value at once, a deleted row vanishes at once; each
    // clears when the request settles so the reloaded props take over (or snap back on error).
    const icon = useOptimistic<string | null>();
    const label = useOptimistic<string>();
    const removed = useOptimistic<boolean>();
    // lib/save: the request can't be cancelled by the next tap, and the overlay clears once the reload shows the real value.
    const send = (method: 'patch' | 'delete' | 'post', url: string, o: { clear: (id: number) => void }, data?: object) =>
        void save(method, url, data).then(() => o.clear(l.id));

    const changeIcon = (next: string | null) => {
        icon.set(l.id, next);
        send('patch', route('inventory.locations.update', l.id), icon, { icon: next });
    };

    const startEdit = () => {
        setName(locLabel(t, l.key, locMap)); // seed with the current display label (localised for defaults)
        setEditing(true);
    };
    const saveEdit = () => {
        const trimmed = name.trim();
        if (trimmed === '') return;
        label.set(l.id, trimmed);
        setEditing(false); // close now; a failed save clears the overlay and the old name returns
        send('patch', route('inventory.locations.update', l.id), label, { name: trimmed });
    };

    const remove = () => {
        if (l.count > 0) {
            setBlocked(true); // in-use locations can't be deleted (they'd orphan items) — show the count instead
            return;
        }
        removed.set(l.id, true);
        send('delete', route('inventory.locations.destroy', l.id), removed);
    };

    if (removed.get(l.id, false)) return null;

    // Compact summary: "N items · L low · E empty" (only the non-zero problem parts).
    const subtitle = [
        t('inventory.items_count', { count: l.count }),
        l.low > 0 ? t('inventory.low_count', { count: l.low }) : null,
        l.empty > 0 ? t('inventory.empty_count', { count: l.empty }) : null,
    ]
        .filter(Boolean)
        .join(' · ');

    return (
        <div
            className="bg-surface-card flex flex-col gap-1 rounded-xl border px-3 py-3"
            style={{ marginLeft: `${Math.max(0, (l.depth ?? 1) - 1) * 12}px` }}
        >
            <div className="flex items-center gap-3">
                {canManage ? (
                    <IconPicker
                        value={icon.get(l.id, l.icon)}
                        onChange={changeIcon}
                        className="size-10 rounded-lg"
                        iconClassName="size-5"
                        ariaLabel={t('inventory.change_icon')}
                    />
                ) : (
                    <span className="bg-accent-subtle text-primary flex size-10 shrink-0 items-center justify-center rounded-lg">
                        <LucideIcon name={l.icon} className="size-5" />
                    </span>
                )}

                {editing ? (
                    <div className="flex min-w-0 flex-1 items-center gap-2">
                        <Input
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') saveEdit();
                                if (e.key === 'Escape') setEditing(false);
                            }}
                            maxLength={40}
                            autoFocus
                            aria-label={t('inventory.edit_location')}
                            className="text-base md:text-sm"
                        />
                        <button
                            type="button"
                            onClick={saveEdit}
                            disabled={name.trim() === ''}
                            aria-label={t('inventory.save')}
                            className="text-primary hover:bg-surface flex size-8 shrink-0 items-center justify-center rounded-lg transition-colors disabled:opacity-40"
                        >
                            <Check className="size-4" />
                        </button>
                        <button
                            type="button"
                            onClick={() => setEditing(false)}
                            aria-label={t('inventory.cancel')}
                            className="text-muted-foreground hover:bg-surface flex size-8 shrink-0 items-center justify-center rounded-lg transition-colors"
                        >
                            <X className="size-4" />
                        </button>
                    </div>
                ) : (
                    <>
                        <Link
                            href={l.publicId ? `/m/inventory/l/${l.publicId}` : `/m/inventory/items?location=${encodeURIComponent(l.key)}`}
                            className="flex min-w-0 flex-1 items-center gap-2"
                        >
                            <span className="min-w-0 flex-1">
                                <span className="text-primary block truncate text-sm font-medium">{label.get(l.id, locLabel(t, l.key, locMap))}</span>
                                <span className="text-muted-foreground block truncate text-xs">{subtitle}</span>
                            </span>
                            <ChevronRight className="text-muted-foreground size-4 shrink-0" />
                        </Link>
                        {canManage && (
                            <>
                                <button
                                    type="button"
                                    onClick={startEdit}
                                    title={t('inventory.edit_location')}
                                    aria-label={t('inventory.edit_location')}
                                    className="text-muted-foreground hover:text-primary flex size-8 shrink-0 items-center justify-center rounded-lg transition-colors"
                                >
                                    <Pencil className="size-4" />
                                </button>
                                <button
                                    type="button"
                                    onClick={remove}
                                    title={t('inventory.delete_location')}
                                    aria-label={t('inventory.delete_location')}
                                    className="text-muted-foreground hover:text-destructive flex size-8 shrink-0 items-center justify-center rounded-lg transition-colors"
                                >
                                    <Trash2 className="size-4" />
                                </button>
                            </>
                        )}
                    </>
                )}
            </div>

            {blocked && l.count > 0 && (
                <p className="text-destructive pl-[3.25rem] text-xs">{t('inventory.location_in_use_n', { count: l.count })}</p>
            )}
            {canManage && !editing ? (
                <div className="flex flex-wrap items-center gap-2 pl-[3.25rem]">
                    <Picker
                        fallbackIcon={MapPin}
                        ariaLabel={t('inventory.location_parent')}
                        options={[
                            { value: '', label: t('inventory.location_root') },
                            ...locations
                                .filter(
                                    (o) =>
                                        !o.archived &&
                                        !isSelfOrDescendant(l.id, o.id, locations) &&
                                        (o.warehouseId ?? null) === (l.warehouseId ?? null),
                                )
                                .map((o) => ({ value: String(o.id), label: locationCrumb(t, o, locMap) })),
                        ]}
                        selected={[l.parentId ? String(l.parentId) : '']}
                        onChange={(v) => send('patch', route('inventory.locations.update', l.id), label, { parent_id: v[0] ? Number(v[0]) : null })}
                    />
                    <button
                        type="button"
                        aria-label={t('inventory.location_move_up')}
                        onClick={() => send('patch', route('inventory.locations.update', l.id), label, { direction: 'up' })}
                        className="text-muted-foreground hover:text-primary flex size-8 items-center justify-center"
                    >
                        <ChevronUp className="size-4" />
                    </button>
                    <button
                        type="button"
                        aria-label={t('inventory.location_move_down')}
                        onClick={() => send('patch', route('inventory.locations.update', l.id), label, { direction: 'down' })}
                        className="text-muted-foreground hover:text-primary flex size-8 items-center justify-center"
                    >
                        <ChevronDown className="size-4" />
                    </button>
                    {l.archived ? (
                        <button
                            type="button"
                            className="text-primary text-xs"
                            onClick={() => router.post(route('inventory.locations.restore', l.id), {}, { preserveScroll: true })}
                        >
                            {t('inventory.restore_location')}
                        </button>
                    ) : (
                        <button
                            type="button"
                            className="text-muted-foreground text-xs"
                            onClick={() => router.post(route('inventory.locations.archive', l.id), {}, { preserveScroll: true })}
                        >
                            {t('inventory.archive_location')}
                        </button>
                    )}
                </div>
            ) : null}
        </div>
    );
}

function isSelfOrDescendant(rootId: number, candidateId: number, locations: LocRow[]): boolean {
    if (candidateId === rootId) return true;
    let walk = locations.find((o) => o.id === candidateId);
    let guard = 0;
    while (walk?.parentId && guard++ < 4) {
        if (walk.parentId === rootId) return true;
        walk = locations.find((o) => o.id === walk?.parentId);
    }
    return false;
}

// Add a custom location: an optional icon (defaults to the map-pin) + a name.
function AddForm({ locations, warehouseId }: { locations: LocRow[]; warehouseId?: number | null }) {
    const t = useT();
    const locMap = byKey(locations);
    const form = useForm<{ name: string; icon: string | null; parent_id: string; warehouse_id: number | '' }>({
        name: '',
        icon: null,
        parent_id: '',
        warehouse_id: warehouseId ?? '',
    });
    const nameRef = useRef<HTMLInputElement>(null);
    useEffect(() => {
        if (openNewOnArrival()) nameRef.current?.focus();
    }, []);
    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            parent_id: data.parent_id ? Number(data.parent_id) : null,
            warehouse_id: data.warehouse_id === '' ? null : data.warehouse_id,
        }));
        form.post(route('inventory.locations.store'), { preserveScroll: true, onSuccess: () => form.reset('name', 'parent_id') });
    };
    return (
        <form onSubmit={submit} className="bg-surface-card flex flex-col gap-2 rounded-xl border p-4">
            <Label htmlFor="inv-loc-name">
                {t('inventory.add_location')}
                <RequiredMark />
            </Label>
            <div className="flex items-start gap-2">
                <IconPicker value={form.data.icon} onChange={(icon) => form.setData('icon', icon)} ariaLabel={t('inventory.change_icon')} />
                <div className="flex-1">
                    <Input
                        id="inv-loc-name"
                        ref={nameRef}
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        placeholder={t('inventory.location_name_placeholder')}
                        maxLength={40}
                        className="text-base md:text-sm"
                    />
                    <InputError message={form.errors.name} className="mt-1" />
                    <InputError message={form.errors.parent_id} className="mt-1" />
                </div>
                <Button type="submit" disabled={form.processing || form.data.name.trim() === ''}>
                    <Plus className="size-4" /> {t('common.add')}
                </Button>
            </div>
            <Picker
                fallbackIcon={MapPin}
                ariaLabel={t('inventory.location_parent')}
                options={[
                    { value: '', label: t('inventory.location_root') },
                    ...locations
                        .filter((o) => !o.archived && (o.depth ?? 1) < 3 && (!warehouseId || o.warehouseId === warehouseId))
                        .map((o) => ({ value: String(o.id), label: locationCrumb(t, o, locMap) })),
                ]}
                selected={[form.data.parent_id]}
                onChange={(v) => form.setData('parent_id', v[0] ?? '')}
            />
        </form>
    );
}
