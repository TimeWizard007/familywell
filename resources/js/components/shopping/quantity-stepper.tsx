import { Minus, Plus } from 'lucide-react';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useT } from '@/lib/i18n';
import { quantitySteppable, stepQuantity } from '@/lib/shopping';

// Plus and minus for the add and edit sheets. The field stays free text. The buttons only move a
// leading number, and they do nothing when the text has no number ("a few", "kilka").
export function QuantityStepper({
    id,
    value,
    onChange,
}: {
    id: string;
    value: string;
    onChange: (next: string) => void;
}) {
    const t = useT();
    const steppable = quantitySteppable(value);
    const step = (delta: number) => {
        if (!steppable) return;
        onChange(stepQuantity(value, delta));
    };

    return (
        <div className="flex items-center gap-2">
            <Button
                type="button"
                variant="outline"
                size="icon"
                className="size-11 shrink-0 rounded-lg"
                disabled={!steppable}
                onClick={() => step(-1)}
                aria-label={t('shopping.decrease')}
                data-testid="quantity-decrease"
            >
                <Minus />
            </Button>
            <Input
                id={id}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                placeholder={t('shopping.quantity_placeholder')}
                className="text-center"
                data-testid="quantity-input"
            />
            <Button
                type="button"
                variant="outline"
                size="icon"
                className="size-11 shrink-0 rounded-lg"
                disabled={!steppable}
                onClick={() => step(1)}
                aria-label={t('shopping.increase')}
                data-testid="quantity-increase"
            >
                <Plus />
            </Button>
        </div>
    );
}
