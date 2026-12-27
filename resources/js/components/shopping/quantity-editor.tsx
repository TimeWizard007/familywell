import { Minus, Plus } from 'lucide-react';
import { useState } from 'react';

import { Picker } from '@/components/picker';
import { QuantityStepper } from '@/components/shopping/quantity-stepper';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { appLocale, useT } from '@/lib/i18n';
import { xsrf } from '@/lib/save';
import { BUILTIN_UNIT_KEYS, byLocaleLabel, composeQuantity, parseAmount, stepAmount, unitShortSuffix, unitSuffix } from '@/lib/shopping';

export type CustomUnit = { slug: string; name: string; archived?: boolean; id?: number };

export type QuantityDraft = {
    quantityMode: 'text' | 'structured';
    quantity: string;
    amount: string;
    unit: string | null;
};

// Amount and unit, or the free-text field. A legacy item stays on its original text until the
// person chooses amount and unit. Switching back without typing an amount restores that text.
export function QuantityEditor({
    id,
    value,
    units,
    onChange,
    onUnitCreated,
    unitOpen,
    onUnitOpenChange,
}: {
    id: string;
    value: QuantityDraft;
    units: CustomUnit[];
    onChange: (next: QuantityDraft) => void;
    onUnitCreated: (unit: CustomUnit) => void;
    unitOpen?: boolean;
    onUnitOpenChange?: (open: boolean) => void;
}) {
    const t = useT();
    const [error, setError] = useState('');
    const structured = value.quantityMode === 'structured';
    const parsed = parseAmount(value.amount);
    const steppable = value.amount.trim() === '' || parsed !== null;
    const suffix = unitSuffix(value.unit, units);
    const storedPreview = structured ? composeQuantity(value.amount, suffix) : '';
    const preview = structured ? composeQuantity(value.amount, unitShortSuffix(value.unit, units, t, value.amount)) : '';
    const locale = appLocale();
    const builtins = byLocaleLabel(
        BUILTIN_UNIT_KEYS.map((key) => ({ key, label: t(`shopping.unit_${key}`) })),
        locale,
    );
    const customs = byLocaleLabel(
        units
            .filter((unit) => !unit.archived || unit.slug === value.unit)
            .map((unit) => ({
                key: unit.slug,
                label: unit.archived ? `${unit.name} (${t('shopping.unit_archived')})` : unit.name,
            })),
        locale,
    );
    const pickerOptions = [
        { value: '', label: t('shopping.unit_none') },
        ...builtins.map((unit) => ({ value: unit.key, label: unit.label, group: t('shopping.unit_builtin') })),
        ...customs.map((unit) => ({ value: unit.key, label: unit.label, group: t('shopping.unit_custom') })),
    ];

    const setAmount = (amount: string) => onChange({ ...value, amount });
    const addUnit = async (name: string): Promise<string | null> => {
        setError('');
        const res = await fetch(route('shopping.units.store'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            body: JSON.stringify({ name, reuse: true }),
        });
        const body = (await res.json().catch(() => null)) as (CustomUnit & { message?: string; errors?: { name?: string[] } }) | null;
        if (!res.ok || !body?.slug) {
            setError(body?.errors?.name?.[0] ?? body?.message ?? t('shopping.quantity_unit_invalid'));
            return null;
        }
        onUnitCreated(body);
        return body.slug;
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

    return (
        <div className="grid gap-2">
            <div className="flex flex-wrap items-start gap-2">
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
                <div className="min-w-11 flex-1 basis-36">
                    <Picker
                        options={pickerOptions}
                        selected={[value.unit ?? '']}
                        onChange={([key]) => onChange({ ...value, unit: key || null })}
                        onCreate={addUnit}
                        open={unitOpen}
                        onOpenChange={onUnitOpenChange}
                        ariaLabel={t('shopping.quantity_unit')}
                        controlTestId="quantity-unit"
                        listTestId="quantity-unit-chips"
                        searchTestId="unit-custom-name"
                        createTestId="unit-custom-add"
                        optionTestId={(key) => `unit-${key || 'none'}`}
                    />
                </div>
            </div>
            {error && (
                <p role="alert" className="text-destructive text-sm" data-testid="unit-custom-error">
                    {error}
                </p>
            )}
            <p className="text-muted-foreground text-sm" data-testid="quantity-preview">
                {preview ? `${t('shopping.quantity_preview')} ${preview}` : t('shopping.quantity_preview')}
            </p>
            <Button
                type="button"
                variant="ghost"
                className="min-h-11 justify-start px-2"
                data-testid="quantity-mode-text"
                onClick={() => onChange({ ...value, quantityMode: 'text', quantity: storedPreview || value.quantity })}
            >
                {t('shopping.quantity_words')}
            </Button>
        </div>
    );
}
