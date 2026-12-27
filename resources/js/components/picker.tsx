import { useT } from '@/lib/i18n';
import { Check, ChevronDown, Plus, Search, Store, X } from 'lucide-react';
import { type ComponentType, useCallback, useEffect, useId, useRef, useState } from 'react';

// `icon` is any component taking className (a lucide icon, or a wrapper like <CategoryIcon> that adds its
// own colour), so callers can pass per-option renderers, not just static lucide components.
export type PickerIcon = ComponentType<{ className?: string }>;
// `hint`: a second, smaller line in the list only (the control keeps showing the short label) that search
// also matches, e.g. a currency's name under its code: "EUR" / "Euro", found by typing "euro".
export type PickerOption = { value: string; label: string; icon?: PickerIcon; hint?: string; group?: string };

// THE app dropdown: every select in the app uses this (one look, search on top), except tiny fixed sets
// (2-3 options), which use a segmented control. It expands INLINE (no portal), so it works inside the
// vaul drawers the editors live in. Single or multi select, quick-search (on by default), optional
// create-on-the-fly. `selected` is always an array (single = at most one); the caller maps it back.
// A11y: the control is a button with aria-expanded; the options are a listbox of options with
// aria-selected; Escape closes and returns focus to the control. Pass `id` to tie a <Label htmlFor>.
export function Picker({
    options,
    selected,
    onChange,
    multi = false,
    searchable = true,
    onCreate,
    createActionLabel,
    placeholder,
    fallbackIcon = Store,
    id,
    ariaLabel,
    disabled = false,
    floating = false,
    open: controlledOpen,
    onOpenChange,
    controlTestId,
    listTestId,
    searchTestId,
    createTestId,
    optionTestId,
}: {
    options: PickerOption[];
    selected: string[];
    onChange: (next: string[]) => void;
    multi?: boolean;
    searchable?: boolean;
    // Return a string to select that value (an async create). Return null to keep the list unchanged.
    // Return nothing and the typed name is selected, which is what a shop name does.
    onCreate?: (name: string) => void | string | null | Promise<void | string | null>;
    createActionLabel?: string;
    placeholder?: string;
    fallbackIcon?: PickerIcon;
    id?: string; // set on the control, so a <Label htmlFor={id}> names it
    ariaLabel?: string; // accessible name when there is no visible <Label htmlFor>
    disabled?: boolean;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
    controlTestId?: string;
    listTestId?: string;
    searchTestId?: string;
    createTestId?: string;
    optionTestId?: (value: string) => string;
    // Open the list OVER the content below instead of pushing it down (a toolbar control, like the calendar's
    // View picker). Off by default: inline is what works inside the vaul drawers most pickers live in.
    floating?: boolean;
}) {
    const t = useT();
    const controlled = controlledOpen !== undefined;
    const [uncontrolledOpen, setUncontrolledOpen] = useState(false);
    const open = controlled ? controlledOpen : uncontrolledOpen;
    const setOpen = useCallback(
        (value: boolean | ((current: boolean) => boolean)) => {
            const next = typeof value === 'function' ? value(open) : value;
            if (!controlled) setUncontrolledOpen(next);
            onOpenChange?.(next);
        },
        [controlled, onOpenChange, open],
    );
    const [query, setQuery] = useState('');
    const [creating, setCreating] = useState(false);
    const [namingCreate, setNamingCreate] = useState(false);
    const [createName, setCreateName] = useState('');
    const listId = useId();
    const rootRef = useRef<HTMLDivElement>(null);
    const controlRef = useRef<HTMLButtonElement>(null);
    // Floating only: a list that covers the page closes on a tap anywhere outside it (inline lists don't cover anything).
    useEffect(() => {
        if (!floating || !open) return;
        const onDown = (e: PointerEvent) => {
            if (rootRef.current && !rootRef.current.contains(e.target as Node)) {
                setOpen(false);
                setQuery('');
            }
        };
        document.addEventListener('pointerdown', onDown);
        return () => document.removeEventListener('pointerdown', onDown);
    }, [floating, open, setOpen]);
    const close = () => {
        setOpen(false);
        setQuery('');
        setNamingCreate(false);
        setCreateName('');
        controlRef.current?.focus();
    };
    // Escape closes the open list, and ONLY the list. The drawers/dialogs around a Picker (Radix/vaul)
    // listen for Escape on `document` in the capture phase, which runs before any React handler here, so
    // a React onKeyDown + stopPropagation is too late and the whole drawer closed. A window-level capture
    // listener runs first; it only acts while this list is open and focus is inside this Picker.
    useEffect(() => {
        if (!open) return;
        const onEscape = (e: globalThis.KeyboardEvent) => {
            if (e.key !== 'Escape' || !rootRef.current?.contains(document.activeElement)) return;
            e.stopPropagation();
            e.preventDefault();
            setOpen(false);
            setQuery('');
            controlRef.current?.focus();
        };
        window.addEventListener('keydown', onEscape, true);
        return () => window.removeEventListener('keydown', onEscape, true);
    }, [open, setOpen]);
    useEffect(() => {
        if (!open) return;
        rootRef.current?.scrollIntoView({ block: 'nearest' });
    }, [open]);

    const byValue = new Map(options.map((o) => [o.value, o]));
    const labelFor = (v: string) => byValue.get(v)?.label ?? v;
    const iconFor = (v: string) => byValue.get(v)?.icon ?? fallbackIcon;

    const q = query.trim().toLowerCase();
    const shown = q ? options.filter((o) => o.label.toLowerCase().includes(q) || !!o.hint?.toLowerCase().includes(q)) : options;
    const canCreate = !!onCreate && q.length > 0 && !options.some((o) => o.label.toLowerCase() === q);

    const toggle = (value: string) => {
        if (multi) {
            onChange(selected.includes(value) ? selected.filter((v) => v !== value) : [...selected, value]);
        } else {
            onChange([value]);
            close();
        }
    };
    const create = async (raw?: string) => {
        const name = (raw ?? query).trim();
        if (!name || creating) return;
        setCreating(true);
        try {
            const created = await onCreate?.(name);
            if (created === null) return;
            const value = typeof created === 'string' && created !== '' ? created : name;
            onChange(multi ? [...selected, value] : [value]);
            setQuery('');
            setCreateName('');
            setNamingCreate(false);
            if (!multi) close();
        } finally {
            setCreating(false);
        }
    };

    return (
        <div ref={rootRef} className={`border-border rounded-xl border ${floating ? 'relative' : 'overflow-hidden'} ${disabled ? 'opacity-60' : ''}`}>
            {/* Control: shows the current selection as chips (multi) or a single label. */}
            <button
                ref={controlRef}
                id={id}
                type="button"
                disabled={disabled}
                aria-haspopup="listbox"
                aria-expanded={open}
                aria-controls={open ? listId : undefined}
                aria-label={ariaLabel}
                data-testid={controlTestId}
                onClick={() => setOpen((v) => !v)}
                className={`bg-background flex w-full items-center gap-2 px-3 py-2.5 text-left disabled:cursor-not-allowed ${floating ? 'rounded-xl' : ''}`}
            >
                <div className="flex min-w-0 flex-1 flex-wrap items-center gap-1.5">
                    {selected.length === 0 ? (
                        <span className="text-muted-foreground text-sm">{placeholder ?? t('common.select')}</span>
                    ) : multi ? (
                        selected.map((v) => {
                            const Icon = iconFor(v);
                            return (
                                <span
                                    key={v}
                                    className="bg-accent-subtle text-primary inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs"
                                >
                                    <Icon className="size-3" /> {labelFor(v)}
                                    <span
                                        role="button"
                                        tabIndex={0}
                                        aria-label={t('common.remove_named', { name: labelFor(v) })}
                                        onClick={(e) => {
                                            e.stopPropagation();
                                            onChange(selected.filter((x) => x !== v));
                                        }}
                                        className="hover:text-destructive"
                                    >
                                        <X className="size-3" />
                                    </span>
                                </span>
                            );
                        })
                    ) : (
                        (() => {
                            const Icon = iconFor(selected[0]);
                            return (
                                <span className="text-primary inline-flex items-center gap-1.5 text-sm font-medium">
                                    <Icon className="size-4" /> {labelFor(selected[0])}
                                </span>
                            );
                        })()
                    )}
                </div>
                <ChevronDown className={`text-muted-foreground size-4 shrink-0 transition-transform ${open ? 'rotate-180' : ''}`} />
            </button>

            {open && (
                <div
                    className={
                        floating
                            ? 'border-border bg-surface absolute inset-x-0 top-full z-50 mt-1 overflow-hidden rounded-xl border shadow-lg'
                            : 'border-border bg-surface border-t'
                    }
                >
                    {searchable && (
                        <div className="border-border flex items-center gap-2 border-b px-3 py-2">
                            <Search className="text-muted-foreground size-4 shrink-0" />
                            <input
                                autoFocus
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                onKeyDown={(e) => e.key === 'Enter' && canCreate && create()}
                                placeholder={t('common.search') + '…'}
                                aria-label={t('common.search')}
                                aria-controls={listId}
                                data-testid={searchTestId}
                                className="text-primary w-full min-w-0 bg-transparent text-base outline-none md:text-sm"
                            />
                        </div>
                    )}
                    {createActionLabel && onCreate && !namingCreate ? (
                        <button
                            type="button"
                            onClick={() => setNamingCreate(true)}
                            className="hover:bg-surface-card focus-visible:ring-ring border-border flex min-h-11 w-full items-center gap-2.5 border-b px-3 py-2 text-left focus-visible:ring-2 focus-visible:outline-hidden"
                        >
                            <Plus className="text-primary size-4 shrink-0" />
                            <span className="text-primary text-sm">{createActionLabel}</span>
                        </button>
                    ) : null}
                    {createActionLabel && onCreate && namingCreate ? (
                        <div className="border-border flex items-center gap-2 border-b px-3 py-2">
                            <input
                                value={createName}
                                onChange={(e) => setCreateName(e.target.value)}
                                maxLength={60}
                                autoFocus
                                className="border-input bg-background min-h-11 min-w-0 flex-1 rounded-lg border px-3 text-base md:text-sm"
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        void create(createName);
                                    }
                                }}
                            />
                            <button
                                type="button"
                                disabled={creating || createName.trim() === ''}
                                onClick={() => void create(createName)}
                                className="text-primary min-h-11 shrink-0 px-2 text-sm font-medium disabled:opacity-50"
                            >
                                {createActionLabel}
                            </button>
                        </div>
                    ) : null}
                    <div
                        id={listId}
                        role="listbox"
                        aria-multiselectable={multi || undefined}
                        data-testid={listTestId}
                        className="max-h-56 overflow-y-auto py-1"
                    >
                        {shown.map((o, index) => {
                            const Icon = o.icon ?? fallbackIcon;
                            const on = selected.includes(o.value);
                            const heading = o.group && o.group !== shown[index - 1]?.group ? o.group : null;
                            return (
                                <div key={o.value}>
                                    {heading && (
                                        <p className="text-muted-foreground px-3 pt-2 pb-1 text-xs font-semibold tracking-wide uppercase">
                                            {heading}
                                        </p>
                                    )}
                                    <button
                                        type="button"
                                        role="option"
                                        aria-selected={on}
                                        aria-pressed={on}
                                        data-testid={optionTestId?.(o.value)}
                                        onClick={() => toggle(o.value)}
                                        className="hover:bg-surface-card focus-visible:ring-ring flex min-h-11 w-full items-center gap-2.5 px-3 py-2 text-left focus-visible:ring-2 focus-visible:outline-hidden"
                                    >
                                        <Icon className="text-primary size-4 shrink-0" />
                                        <span className="min-w-0 flex-1">
                                            <span className="text-primary block text-sm break-words">{o.label}</span>
                                            {o.hint && <span className="text-muted-foreground block text-xs break-words">{o.hint}</span>}
                                        </span>
                                        {on && <Check className="text-primary size-4 shrink-0" />}
                                    </button>
                                </div>
                            );
                        })}
                        {canCreate && (
                            <button
                                type="button"
                                onClick={() => void create()}
                                disabled={creating}
                                data-testid={createTestId}
                                className="hover:bg-surface-card focus-visible:ring-ring flex min-h-11 w-full items-center gap-2.5 px-3 py-2 text-left focus-visible:ring-2 focus-visible:outline-hidden"
                            >
                                <Plus className="text-primary size-4 shrink-0" />
                                <span className="text-primary text-sm">{t('common.add_named', { name: query.trim() })}</span>
                            </button>
                        )}
                        {shown.length === 0 && !canCreate && !createActionLabel && (
                            <div className="text-muted-foreground px-3 py-3 text-sm">{t('common.no_matches')}</div>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}
