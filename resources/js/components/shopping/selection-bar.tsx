import { Button } from '@/components/ui/button';

export function SelectionBar({
    countLabel,
    primaryLabel,
    secondaryLabel,
    clearLabel,
    exitLabel,
    selectAllLabel,
    error,
    pending,
    onPrimary,
    onSecondary,
    onClear,
    onExit,
    onSelectAll,
    className = 'top-16',
}: {
    countLabel: string;
    primaryLabel: string | null;
    secondaryLabel: string | null;
    clearLabel: string;
    exitLabel: string;
    selectAllLabel: string;
    error: string | null;
    pending: boolean;
    onPrimary: () => void;
    onSecondary: () => void;
    onClear: () => void;
    onExit: () => void;
    onSelectAll: () => void;
    className?: string;
}) {
    return (
        <div className={`bg-surface-card sticky z-20 flex flex-col gap-2 rounded-2xl border p-3 shadow-sm ${className}`}>
            {error && <p className="text-destructive text-sm">{error}</p>}
            <div className="flex flex-wrap items-center gap-2">
                <p className="text-primary w-full min-w-0 text-sm font-semibold tabular-nums sm:w-auto sm:flex-1">{countLabel}</p>
                <Button type="button" variant="outline" className="min-h-11" onClick={onSelectAll} disabled={pending}>
                    {selectAllLabel}
                </Button>
                <Button type="button" variant="outline" className="min-h-11" onClick={onClear} disabled={pending}>
                    {clearLabel}
                </Button>
                <Button type="button" variant="outline" className="min-h-11" onClick={onExit} disabled={pending}>
                    {exitLabel}
                </Button>
            </div>
            <div className="flex flex-wrap gap-2">
                {primaryLabel && (
                    <Button type="button" className="min-h-11 flex-1" onClick={onPrimary} disabled={pending}>
                        {primaryLabel}
                    </Button>
                )}
                {secondaryLabel && (
                    <Button type="button" variant="secondary" className="min-h-11 flex-1" onClick={onSecondary} disabled={pending}>
                        {secondaryLabel}
                    </Button>
                )}
            </div>
        </div>
    );
}
