import { Check, Minus, Pencil, Plus, Trash2 } from 'lucide-react';

import type { CustomUnit } from '@/components/shopping/quantity-editor';
import { useT } from '@/lib/i18n';
import { composeQuantity, displayItemQuantity, quantitySteppable, stepAmount, stepQuantity, unitSuffix } from '@/lib/shopping';

export type ShoppingCardItem = {
    id: number;
    name: string;
    quantity: string | null;
    quantityMode: string | null;
    quantityAmount: string | null;
    quantityUnit: string | null;
    department: string;
    bought: boolean;
    boughtAt?: string | null;
    note: string | null;
    assignedTo?: number | null;
    store: string | null;
    altStores: string[];
};

const canStep = (item: ShoppingCardItem, delta: 1 | -1): boolean => {
    if (item.quantityMode === 'structured') {
        const amount = item.quantityAmount ?? '';
        if (amount.trim() !== '' && !quantitySteppable(amount)) return false;

        return stepAmount(amount, delta) !== amount;
    }
    const quantity = item.quantity ?? '';

    return stepQuantity(quantity, delta) !== quantity;
};

export const steppedQuantity = (item: ShoppingCardItem, delta: 1 | -1, units: CustomUnit[]): Partial<ShoppingCardItem> | null => {
    if (!canStep(item, delta)) return null;
    if (item.quantityMode === 'structured') {
        const amount = stepAmount(item.quantityAmount, delta);

        return {
            quantityMode: 'structured',
            quantityAmount: amount,
            quantityUnit: item.quantityUnit,
            quantity: composeQuantity(amount, unitSuffix(item.quantityUnit, units)),
        };
    }

    return { quantityMode: 'text', quantity: stepQuantity(item.quantity, delta), quantityAmount: null, quantityUnit: null };
};

const control = 'focus-visible:ring-ring flex size-11 shrink-0 items-center justify-center focus-visible:ring-2 focus-visible:outline-none';

const mark = (on: boolean) =>
    `flex size-5 items-center justify-center rounded-full border-2 ${on ? 'border-primary bg-primary text-accent-strong' : 'border-primary/70'}`;

export function ItemCard({
    item,
    display,
    meta,
    boughtLabel,
    editLabel,
    decreaseLabel,
    increaseLabel,
    onToggle,
    onEdit,
    onStep,
    onRemove,
    removeLabel,
    selecting = false,
    selected = false,
    selectLabel,
    units = [],
}: {
    item: ShoppingCardItem;
    display: 'list' | 'tile';
    meta: string;
    boughtLabel: string;
    editLabel: string;
    decreaseLabel: string;
    increaseLabel: string;
    onToggle: (event: React.MouseEvent) => void;
    onEdit: () => void;
    onStep: (delta: 1 | -1) => void;
    onRemove?: () => void;
    removeLabel?: string;
    selecting?: boolean;
    selected?: boolean;
    selectLabel?: string;
    units?: CustomUnit[];
}) {
    const t = useT();
    const done = item.bought;
    const shownQuantity = displayItemQuantity(item, units, t);
    const toggle = (event: React.MouseEvent) => {
        event.stopPropagation();
        onToggle(event);
    };
    const leading = selecting ? (
        <button
            type="button"
            onClick={toggle}
            role="checkbox"
            aria-label={selectLabel ?? boughtLabel}
            aria-checked={selected}
            className={`${control} rounded-full`}
        >
            <span className={mark(selected)} aria-hidden>
                {selected && <Check className="size-3" strokeWidth={3} />}
            </span>
        </button>
    ) : (
        <button
            type="button"
            onClick={onToggle}
            aria-label={boughtLabel}
            aria-pressed={done}
            className={`${control} rounded-full border-2 ${done ? 'border-primary bg-primary text-accent-strong' : 'border-primary/70'}`}
        >
            {done && <Check className="size-4" strokeWidth={3} />}
        </button>
    );
    const steppers = !done && !selecting && (
        <div className="flex shrink-0 items-center">
            <button
                type="button"
                onClick={() => onStep(-1)}
                disabled={!canStep(item, -1)}
                aria-label={decreaseLabel}
                className={`${control} text-primary rounded-full disabled:opacity-40`}
            >
                <Minus className="size-4" />
            </button>
            <span className="text-muted-foreground shrink-0 px-0.5 text-center text-xs whitespace-nowrap tabular-nums">{shownQuantity || '—'}</span>
            <button
                type="button"
                onClick={() => onStep(1)}
                disabled={!canStep(item, 1)}
                aria-label={increaseLabel}
                className={`${control} text-primary rounded-full disabled:opacity-40`}
            >
                <Plus className="size-4" />
            </button>
        </div>
    );
    const edit = (
        <button type="button" onClick={onEdit} aria-label={editLabel} className={`${control} text-primary rounded-full`}>
            <Pencil className="size-4" />
        </button>
    );
    const selectedClass = selecting && selected ? 'bg-accent-subtle' : '';

    if (display === 'tile') {
        return (
            <article
                className={`bg-surface-card flex min-w-0 flex-col gap-2 rounded-2xl border p-3 ${selectedClass} ${selecting ? 'cursor-pointer' : ''}`}
                onClick={selecting ? onToggle : undefined}
            >
                <div className="flex items-start gap-2">
                    {leading}
                    <button type="button" onClick={selecting ? toggle : onEdit} className="min-w-0 flex-1 text-left">
                        <span className={`block truncate text-base font-semibold ${done ? 'text-muted-foreground line-through' : 'text-primary'}`}>
                            {item.name}
                        </span>
                    </button>
                    {!selecting && edit}
                </div>
                {steppers}
                {meta && <p className="text-muted-foreground line-clamp-2 text-xs">{meta}</p>}
            </article>
        );
    }

    return (
        <div
            className={`flex min-w-0 items-center gap-1 py-0.5 pr-2 pl-2 ${selectedClass} ${selecting ? 'cursor-pointer' : ''}`}
            onClick={selecting ? onToggle : undefined}
        >
            {leading}
            <button type="button" onClick={selecting ? toggle : onEdit} className="min-w-0 flex-1 text-left">
                <span className={`block truncate text-[15px] font-semibold ${done ? 'text-muted-foreground line-through' : 'text-primary'}`}>
                    {item.name}
                </span>
                {meta && <span className="text-muted-foreground block truncate text-xs">{meta}</span>}
            </button>
            {steppers}
            {!selecting && edit}
            {!selecting && onRemove && (
                <button
                    type="button"
                    onClick={onRemove}
                    aria-label={removeLabel}
                    className={`${control} text-muted-foreground hover:text-destructive hidden rounded-full md:flex`}
                >
                    <Trash2 className="size-4" />
                </button>
            )}
        </div>
    );
}
