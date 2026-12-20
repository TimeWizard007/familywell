import { Link } from '@inertiajs/react';
import { ScanLine } from 'lucide-react';

import { safeAppPath } from '@/lib/scan-draft';

export function ScanLink({ intent, returnTo, label, prominent = false }: { intent?: string; returnTo: string; label: string; prominent?: boolean }) {
    const params = new URLSearchParams();
    if (intent) params.set('intent', intent);
    params.set('return', safeAppPath(returnTo, '/m/inventory'));
    const href = `/m/inventory/scan?${params.toString()}`;
    return (
        <Link
            href={href}
            className={
                prominent
                    ? 'bg-accent-strong text-accent-strong-foreground hover:bg-accent-strong/90 inline-flex min-h-11 items-center gap-2 rounded-lg px-3 py-2 text-sm font-medium'
                    : 'border-border text-primary hover:bg-surface inline-flex size-11 shrink-0 items-center justify-center rounded-lg border'
            }
            aria-label={label}
            title={label}
        >
            <ScanLine className="size-4" />
            {prominent ? label : null}
        </Link>
    );
}
