import { useState } from 'react';

import { Picker } from '@/components/picker';
import { useT, appLocale } from '@/lib/i18n';
import { aisleIcon, byLocaleLabel } from '@/lib/shopping';
import { xsrf } from '@/lib/save';

export type DepartmentOption = { slug: string; name: string; label?: string; icon: string; archived?: boolean };

// The family's departments, alphabetical in the viewer's language, with Other last. Archived rows
// stay available only when the item already uses them. Creating one from search keeps the draft.
export function DepartmentChips({
    departments,
    selected,
    onSelect,
    open,
    onOpenChange,
}: {
    departments: DepartmentOption[];
    selected: string;
    onSelect: (slug: string) => void;
    open?: boolean;
    onOpenChange?: (open: boolean) => void;
}) {
    const t = useT();
    const [created, setCreated] = useState<DepartmentOption[]>([]);
    const [error, setError] = useState('');
    const all = [...departments, ...created.filter((c) => !departments.some((d) => d.slug === c.slug))];
    const known = all.filter((d) => !d.archived || d.slug === selected);
    const options = known.some((d) => d.slug === selected) || selected === '' ? known : [{ slug: selected, name: selected, icon: 'basket' }, ...known];
    const locale = appLocale();
    const ranked = byLocaleLabel(
        options
            .filter((d) => d.slug !== 'other')
            .map((d) => ({ ...d, label: d.label || d.name })),
        locale,
    );
    const other = options.find((d) => d.slug === 'other');
    const pickerOptions = [...ranked, ...(other ? [{ ...other, label: other.label || other.name }] : [])].map((d) => ({
        value: d.slug,
        label: d.label,
        icon: aisleIcon(d.icon),
    }));

    const create = async (name: string): Promise<string | null> => {
        setError('');
        const res = await fetch(route('shopping.departments.store'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            body: JSON.stringify({ name, icon: 'basket', reuse: true }),
        });
        const body = (await res.json().catch(() => null)) as (DepartmentOption & { message?: string; errors?: { name?: string[] } }) | null;
        if (!res.ok || !body?.slug) {
            setError(body?.errors?.name?.[0] ?? body?.message ?? t('shopping.department_name_invalid'));
            return null;
        }
        setCreated((prev) => [...prev, { slug: body.slug, name: body.name, label: body.label || body.name, icon: body.icon || 'basket', archived: body.archived }]);
        return body.slug;
    };

    return (
        <div className="grid gap-2">
            <Picker
                options={pickerOptions}
                selected={selected ? [selected] : []}
                onChange={([slug]) => slug && onSelect(slug)}
                onCreate={create}
                open={open}
                onOpenChange={onOpenChange}
                placeholder={t('shopping.department_label')}
                ariaLabel={t('shopping.department_label')}
                controlTestId="department-selected"
                listTestId="department-chips"
                searchTestId="department-search"
                createTestId="department-create"
                optionTestId={(slug) => `department-${slug}`}
            />
            {error && (
                <p role="alert" className="text-destructive text-sm" data-testid="department-create-error">
                    {error}
                </p>
            )}
        </div>
    );
}
