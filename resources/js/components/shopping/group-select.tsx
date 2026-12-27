import * as CheckboxPrimitive from '@radix-ui/react-checkbox';
import { Check, Minus } from 'lucide-react';

import { type GroupCheck } from '@/lib/shopping-selection';

export function GroupSelect({ state, label, onToggle }: { state: GroupCheck; label: string; onToggle: () => void }) {
    const on = state === 'checked' || state === 'partial';

    return (
        <CheckboxPrimitive.Root
            checked={state === 'partial' ? 'indeterminate' : state === 'checked'}
            onCheckedChange={() => onToggle()}
            aria-label={label}
            className="peer focus-visible:ring-ring flex size-11 shrink-0 items-center justify-center rounded-full focus-visible:ring-2 focus-visible:outline-none"
        >
            <span
                className={`flex size-5 items-center justify-center rounded-full border-2 ${
                    on ? 'border-primary bg-primary text-accent-strong' : 'border-primary/70'
                }`}
            >
                <CheckboxPrimitive.Indicator className="flex items-center justify-center text-current">
                    {state === 'partial' ? <Minus className="size-3 stroke-[3]" /> : <Check className="size-3 stroke-[3]" />}
                </CheckboxPrimitive.Indicator>
            </span>
        </CheckboxPrimitive.Root>
    );
}
