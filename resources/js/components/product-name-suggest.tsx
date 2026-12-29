import { useEffect, useId, useRef, useState, type KeyboardEvent } from 'react';

import { Input } from '@/components/ui/input';
import { useT } from '@/lib/i18n';

export type ProductSuggestion = {
    name: string;
    category: string | null;
    categoryLabel: string | null;
    inventoryProductId: number | null;
    remembered: boolean;
};

type Props = {
    id?: string;
    value: string;
    endpoint: string;
    placeholder?: string;
    autoFocus?: boolean;
    maxLength?: number;
    inputRef?: React.Ref<HTMLInputElement>;
    onChange: (name: string) => void;
    onPick: (suggestion: ProductSuggestion) => void;
    onExactMatch?: (suggestion: ProductSuggestion) => void;
};

export function ProductNameSuggest({
    id,
    value,
    endpoint,
    placeholder,
    autoFocus,
    maxLength,
    inputRef,
    onChange,
    onPick,
    onExactMatch,
}: Props) {
    const t = useT();
    const listId = useId();
    const [items, setItems] = useState<ProductSuggestion[]>([]);
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const skipLookup = useRef(false);
    const suppressOpen = useRef(false);
    const typedValue = useRef(value);
    const requestId = useRef(0);

    const close = () => {
        setOpen(false);
        setActive(0);
    };

    const pick = (item: ProductSuggestion) => {
        skipLookup.current = true;
        suppressOpen.current = true;
        requestId.current += 1;
        onPick(item);
        close();
    };

    useEffect(() => {
        const q = value.trim();
        if (q === '') {
            setItems([]);
            close();
            return;
        }
        const handle = window.setTimeout(() => {
            const id = ++requestId.current;
            const url = `${endpoint}?q=${encodeURIComponent(q)}`;
            fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then((res) => (res.ok ? res.json() : { items: [], match: null }))
                .then((body: { items?: ProductSuggestion[]; match?: ProductSuggestion | null }) => {
                    if (id !== requestId.current) {
                        return;
                    }
                    const next = body.items ?? [];
                    setItems(next);
                    setActive(0);
                    const intentional = typedValue.current === value && !suppressOpen.current;
                    if (intentional) {
                        setOpen(next.length > 0);
                    } else {
                        setOpen(false);
                    }
                    if (!skipLookup.current && body.match && onExactMatch) {
                        onExactMatch(body.match);
                    }
                    skipLookup.current = false;
                })
                .catch(() => {
                    if (id !== requestId.current) {
                        return;
                    }
                    setItems([]);
                    close();
                });
        }, 180);
        return () => window.clearTimeout(handle);
    }, [endpoint, onExactMatch, value]);

    useEffect(() => {
        if (!open) {
            return;
        }
        const onEscape = (event: globalThis.KeyboardEvent) => {
            if (event.key !== 'Escape') {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            close();
        };
        window.addEventListener('keydown', onEscape, true);
        return () => window.removeEventListener('keydown', onEscape, true);
    }, [open]);

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'Escape' && open) {
            event.preventDefault();
            event.stopPropagation();
            close();
            return;
        }
        if (!open || items.length === 0) {
            return;
        }
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            event.stopPropagation();
            setActive((current) => (current + 1) % items.length);
            return;
        }
        if (event.key === 'ArrowUp') {
            event.preventDefault();
            event.stopPropagation();
            setActive((current) => (current - 1 + items.length) % items.length);
            return;
        }
        if (event.key === 'Enter') {
            event.preventDefault();
            event.stopPropagation();
            pick(items[active] ?? items[0]);
        }
    };

    return (
        <div className="relative">
            <Input
                id={id}
                ref={inputRef}
                value={value}
                autoFocus={autoFocus}
                maxLength={maxLength}
                autoComplete="off"
                placeholder={placeholder}
                aria-autocomplete="list"
                aria-controls={listId}
                aria-expanded={open}
                aria-activedescendant={open && items[active] ? `${listId}-${active}` : undefined}
                role="combobox"
                className="text-base md:text-sm"
                onChange={(e) => {
                    suppressOpen.current = false;
                    typedValue.current = e.target.value;
                    onChange(e.target.value);
                }}
                onKeyDown={onKeyDown}
                onBlur={() => window.setTimeout(() => close(), 120)}
            />
            {open ? (
                <ul
                    id={listId}
                    role="listbox"
                    aria-label={t('shopping.product_suggestions')}
                    className="bg-surface-card absolute z-20 mt-1 max-h-56 w-full overflow-auto rounded-md border py-1 shadow-sm"
                >
                    {items.map((item, index) => (
                        <li key={`${item.name}-${item.inventoryProductId ?? 'n'}`}>
                            <button
                                type="button"
                                id={`${listId}-${index}`}
                                role="option"
                                aria-selected={index === active}
                                className={`flex w-full flex-col items-start px-3 py-2 text-left ${index === active ? 'bg-accent-subtle' : 'hover:bg-accent-subtle'}`}
                                onPointerDown={(e) => e.preventDefault()}
                                onClick={() => pick(item)}
                            >
                                <span className="text-primary text-sm">{item.name}</span>
                                {item.categoryLabel ? (
                                    <span className="text-muted-foreground text-xs">{item.categoryLabel}</span>
                                ) : null}
                            </button>
                        </li>
                    ))}
                </ul>
            ) : null}
        </div>
    );
}
