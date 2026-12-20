import * as CheckboxPrimitive from '@radix-ui/react-checkbox';
import { Check, Minus } from 'lucide-react';

import { type GroupCheck } from '@/lib/shopping-selection';

export function GroupSelect({
    state,
    label,
    onToggle,
}: {
    state: GroupCheck;
    label: string;
    onToggle: () => void;
}) {
    return (
        <CheckboxPrimitive.Root
            checked={state === 'partial' ? 'indeterminate' : state === 'checked'}
            onCheckedChange={() => onToggle()}
            aria-label={label}
            className="peer border-input data-[state=checked]:bg-accent-strong data-[state=checked]:text-accent-strong-foreground data-[state=indeterminate]:bg-accent-strong data-[state=indeterminate]:text-accent-strong-foreground focus-visible:ring-ring size-8 shrink-0 rounded-sm border focus-visible:ring-2 focus-visible:outline-none"
        >
            <CheckboxPrimitive.Indicator className="flex items-center justify-center text-current">
                {state === 'partial' ? <Minus className="size-4 stroke-[3]" /> : <Check className="size-4 stroke-[3]" />}
            </CheckboxPrimitive.Indicator>
        </CheckboxPrimitive.Root>
    );
}
