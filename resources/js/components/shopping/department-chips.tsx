import { ChevronDown } from 'lucide-react';
import { useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useT } from '@/lib/i18n';
import { aisleIcon } from '@/lib/shopping';

export type DepartmentOption = { slug: string; name: string; icon: string; archived?: boolean };

// Closed, this is the selected department. Open, the shop's departments are a list in the dialog's
// own scroll: search, icons, and long names. Archived departments stay visible only when already selected.
export function DepartmentChips({
    aisles,
    selected,
    onSelect,
    resetKey,
}: {
    aisles: DepartmentOption[];
    selected: string;
    onSelect: (slug: string) => void;
    resetKey?: number | null;
}) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    useEffect(() => {
        setOpen(false);
        setQuery('');
    }, [resetKey]);

    const known = aisles.filter((a) => !a.archived || a.slug === selected);
    const options = known.some((a) => a.slug === selected) || selected === '' ? known : [{ slug: selected, name: selected, icon: 'basket' }, ...known];
    const current = options.find((a) => a.slug === selected) ?? options[0];
    const needle = query.trim().toLocaleLowerCase();
    const shown = needle ? options.filter((a) => a.name.toLocaleLowerCase().includes(needle) || a.slug.toLocaleLowerCase().includes(needle)) : options;
    const CurrentIcon = aisleIcon(current?.icon ?? 'basket');

    return (
        <div className="grid gap-2">
            <Button
                type="button"
                variant="outline"
                className="h-11 w-full justify-between gap-2 px-3"
                aria-expanded={open}
                aria-haspopup="listbox"
                data-testid="department-selected"
                onClick={() => setOpen((v) => !v)}
            >
                <span className="flex min-w-0 items-center gap-2">
                    <CurrentIcon className="size-4 shrink-0" aria-hidden />
                    <span className="truncate">{current?.name ?? t('shopping.other')}</span>
                </span>
                <ChevronDown className="size-4 shrink-0" aria-hidden />
            </Button>
            {open && (
                <div className="grid gap-2">
                    <Input
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={t('shopping.department_search')}
                        aria-label={t('shopping.department_search')}
                        autoComplete="off"
                        className="h-11"
                        data-testid="department-search"
                    />
                    <div role="listbox" aria-label={t('shopping.department_label')} data-testid="department-chips" className="grid gap-1">
                        {shown.map((a) => {
                            const Icon = aisleIcon(a.icon);
                            const on = a.slug === selected;
                            return (
                                <button
                                    key={a.slug}
                                    type="button"
                                    role="option"
                                    aria-selected={on}
                                    aria-pressed={on}
                                    data-testid={`department-${a.slug}`}
                                    onClick={() => onSelect(a.slug)}
                                    className={
                                        'flex min-h-11 w-full items-center gap-2 rounded-lg px-3 text-left text-sm font-semibold focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background focus-visible:outline-hidden ' +
                                        (on ? 'bg-accent-strong text-accent-strong-foreground' : 'bg-surface text-primary')
                                    }
                                >
                                    <Icon className="size-4 shrink-0" aria-hidden />
                                    <span className="min-w-0 break-words whitespace-normal">{a.name}</span>
                                </button>
                            );
                        })}
                    </div>
                </div>
            )}
        </div>
    );
}
