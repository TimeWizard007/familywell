import { ChevronDown, Minus, Plus } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import { QuantityStepper } from '@/components/shopping/quantity-stepper';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useT } from '@/lib/i18n';
import { xsrf } from '@/lib/save';
import { BUILTIN_UNIT_KEYS, composeQuantity, parseAmount, stepAmount, unitSuffix } from '@/lib/shopping';

export type CustomUnit = { slug: string; name: string; archived?: boolean; id?: number };

export type QuantityDraft = {
    quantityMode: 'text' | 'structured';
    quantity: string;
    amount: string;
    unit: string | null;
};

type UnitOption = { key: string; label: string; group: 'none' | 'builtin' | 'custom' };

// Amount and unit, or the free-text field. A legacy item stays on its original text until the
// person chooses amount and unit. Switching back without typing an amount restores that text.
export function QuantityEditor({
    id,
    value,
    units,
    onChange,
    onUnitCreated,
}: {
    id: string;
    value: QuantityDraft;
    units: CustomUnit[];
    onChange: (next: QuantityDraft) => void;
    onUnitCreated: (unit: CustomUnit) => void;
}) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [custom, setCustom] = useState('');
    const [adding, setAdding] = useState(false);
    const [error, setError] = useState('');
    const searchRef = useRef<HTMLInputElement>(null);
    const structured = value.quantityMode === 'structured';
    const parsed = parseAmount(value.amount);
    const steppable = value.amount.trim() === '' || parsed !== null;
    const suffix = unitSuffix(value.unit, units);
    const preview = structured ? composeQuantity(value.amount, suffix) : '';

    const options: UnitOption[] = [
        { key: '', label: t('shopping.unit_none'), group: 'none' },
        ...BUILTIN_UNIT_KEYS.map((key) => ({ key, label: t(`shopping.unit_${key}`), group: 'builtin' as const })),
        ...units.filter((u) => !u.archived || u.slug === value.unit).map((u) => ({
            key: u.slug,
            label: u.archived ? `${u.name} (${t('shopping.unit_archived')})` : u.name,
            group: 'custom' as const,
        })),
    ];
    const needle = query.trim().toLocaleLowerCase();
    const shown = needle ? options.filter((o) => o.label.toLocaleLowerCase().includes(needle)) : options;
    const selected = options.find((o) => o.key === (value.unit ?? '')) ?? options[0];

    useEffect(() => {
        if (open) searchRef.current?.focus();
    }, [open]);

    const setAmount = (amount: string) => onChange({ ...value, amount });
    const pick = (key: string) => onChange({ ...value, unit: key || null });
    const addUnit = async () => {
        const name = custom.trim();
        if (!name || adding) return;
        setAdding(true);
        setError('');
        try {
            const res = await fetch(route('shopping.units.store'), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
                body: JSON.stringify({ name, reuse: true }),
            });
            if (!res.ok) {
                const body = (await res.json().catch(() => null)) as { message?: string; errors?: { name?: string[] } } | null;
                setError(body?.errors?.name?.[0] ?? body?.message ?? t('shopping.quantity_unit_invalid'));
                return;
            }
            const unit = (await res.json()) as CustomUnit;
            onUnitCreated(unit);
            onChange({ ...value, unit: unit.slug });
            setCustom('');
            setQuery('');
        } finally {
            setAdding(false);
        }
    };

    if (!structured) {
        return (
            <div className="grid gap-2">
                <QuantityStepper id={id} value={value.quantity} onChange={(quantity) => onChange({ ...value, quantity })} />
                <Button
                    type="button"
                    variant="ghost"
                    className="min-h-11 justify-start px-2"
                    data-testid="quantity-mode-structured"
                    onClick={() => onChange({ ...value, quantityMode: 'structured' })}
                >
                    {t('shopping.quantity_amount_unit')}
                </Button>
            </div>
        );
    }

    const groups: { title: string | null; group: UnitOption['group'] }[] = [
        { title: null, group: 'none' },
        { title: t('shopping.unit_builtin'), group: 'builtin' },
        { title: t('shopping.unit_custom'), group: 'custom' },
    ];

    return (
        <div className="grid gap-2">
            <div className="flex flex-wrap items-center gap-2">
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    className="size-11 shrink-0 rounded-lg"
                    disabled={!steppable}
                    aria-label={t('shopping.decrease')}
                    data-testid="quantity-decrease"
                    onClick={() => setAmount(stepAmount(value.amount, -1))}
                >
                    <Minus />
                </Button>
                <Input
                    id={id}
                    inputMode="decimal"
                    value={value.amount}
                    placeholder="1"
                    className="h-11 min-w-0 flex-1 basis-24 text-center"
                    data-testid="quantity-amount"
                    onChange={(e) => {
                        const next = e.target.value;
                        if (next === '' || /^[\d.,]*$/.test(next)) setAmount(next);
                    }}
                    onBlur={() => {
                        if (parsed) setAmount(parsed);
                    }}
                />
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    className="size-11 shrink-0 rounded-lg"
                    disabled={!steppable}
                    aria-label={t('shopping.increase')}
                    data-testid="quantity-increase"
                    onClick={() => setAmount(stepAmount(value.amount, 1))}
                >
                    <Plus />
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    className="h-11 max-w-full min-w-11 flex-1 basis-36 justify-between gap-2 px-3"
                    aria-expanded={open}
                    aria-haspopup="listbox"
                    data-testid="quantity-unit"
                    onClick={() => setOpen((v) => !v)}
                >
                    <span className="truncate">{selected.label}</span>
                    <ChevronDown className="size-4 shrink-0" aria-hidden />
                </Button>
            </div>
            {open && (
                <div className="grid gap-2">
                    <Input
                        ref={searchRef}
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={t('common.search')}
                        aria-label={t('shopping.quantity_unit')}
                        className="h-11"
                        data-testid="quantity-unit-search"
                    />
                    <div role="listbox" aria-label={t('shopping.quantity_unit')} data-testid="quantity-unit-chips" className="grid gap-2">
                        {groups.map(({ title, group }) => {
                            const rows = shown.filter((o) => o.group === group);
                            if (!rows.length) return null;
                            return (
                                <div key={group} className="grid gap-1">
                                    {title && <p className="text-muted-foreground px-1 text-xs font-semibold tracking-wide uppercase">{title}</p>}
                                    {rows.map((o) => {
                                        const on = o.key === (value.unit ?? '');
                                        return (
                                            <button
                                                key={o.key || 'none'}
                                                type="button"
                                                role="option"
                                                data-testid={`unit-${o.key || 'none'}`}
                                                aria-selected={on}
                                                aria-pressed={on}
                                                onClick={() => pick(o.key)}
                                                className={
                                                    'flex min-h-11 w-full items-center rounded-lg px-3 text-left text-sm font-semibold focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background focus-visible:outline-hidden ' +
                                                    (on ? 'bg-accent-strong text-accent-strong-foreground' : 'bg-surface text-primary')
                                                }
                                            >
                                                <span className="min-w-0 break-words whitespace-normal">{o.label}</span>
                                            </button>
                                        );
                                    })}
                                </div>
                            );
                        })}
                    </div>
                    <div className="grid gap-2">
                        <div className="flex flex-wrap items-center gap-2">
                            <Input
                                value={custom}
                                onChange={(e) => {
                                    setCustom(e.target.value);
                                    setError('');
                                }}
                                placeholder={t('shopping.quantity_add_unit')}
                                aria-label={t('shopping.quantity_add_unit')}
                                maxLength={40}
                                className="h-11 min-w-0 flex-1 basis-40"
                                data-testid="unit-custom-name"
                            />
                            <Button type="button" variant="outline" className="min-h-11 shrink-0" disabled={!custom.trim() || adding} data-testid="unit-custom-add" onClick={() => void addUnit()}>
                                {t('shopping.quantity_add')}
                            </Button>
                        </div>
                        {error && (
                            <p role="alert" className="text-destructive text-sm" data-testid="unit-custom-error">
                                {error}
                            </p>
                        )}
                    </div>
                </div>
            )}
            <p className="text-muted-foreground text-sm" data-testid="quantity-preview">
                {preview ? `${t('shopping.quantity_preview')} ${preview}` : t('shopping.quantity_preview')}
            </p>
            <Button
                type="button"
                variant="ghost"
                className="min-h-11 justify-start px-2"
                data-testid="quantity-mode-text"
                onClick={() => onChange({ ...value, quantityMode: 'text', quantity: preview || value.quantity })}
            >
                {t('shopping.quantity_words')}
            </Button>
        </div>
    );
}
