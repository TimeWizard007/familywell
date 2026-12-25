import * as CheckboxPrimitive from '@radix-ui/react-checkbox';
import { Check, Minus } from 'lucide-react';

import { type GroupCheck } from '@/lib/shopping-selection';

export function GroupSelect({ state, label, onToggle }: { state: GroupCheck; label: string; onToggle: () => void }) {
    return (
        <CheckboxPrimitive.Root
            checked={state === 'partial' ? 'indeterminate' : state === 'checked'}
            onCheckedChange={() => onToggle()}
            aria-label={label}
            className="peer border-primary/70 data-[state=checked]:border-primary data-[state=checked]:bg-primary data-[state=checked]:text-accent-strong data-[state=indeterminate]:border-primary data-[state=indeterminate]:bg-primary data-[state=indeterminate]:text-accent-strong focus-visible:ring-ring flex size-11 shrink-0 items-center justify-center rounded-md border-2 focus-visible:ring-2 focus-visible:outline-none"
        >
            <CheckboxPrimitive.Indicator className="flex items-center justify-center text-current">
                {state === 'partial' ? <Minus className="size-4 stroke-[3]" /> : <Check className="size-4 stroke-[3]" />}
            </CheckboxPrimitive.Indicator>
        </CheckboxPrimitive.Root>
    );
}
