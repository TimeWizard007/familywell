import { Button } from '@/components/ui/button';

export function SelectionBar({
    countLabel,
    emptyHint,
    primaryLabel,
    secondaryLabel,
    primaryDisabled,
    secondaryDisabled,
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
    emptyHint: string | null;
    primaryLabel: string;
    secondaryLabel: string;
    primaryDisabled: boolean;
    secondaryDisabled: boolean;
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
        <div className={`bg-surface-card sticky z-20 flex flex-col gap-2 rounded-2xl border p-3 shadow-sm ${className}`} data-testid="selection-bar">
            {error && <p className="text-destructive text-sm">{error}</p>}
            <div className="flex flex-wrap items-center gap-2">
                <p className="text-primary w-full min-w-0 text-sm font-semibold tabular-nums sm:w-auto sm:flex-1" data-testid="selection-count">
                    {countLabel}
                </p>
                <Button
                    type="button"
                    variant="outline"
                    className="min-h-11"
                    onClick={onSelectAll}
                    disabled={pending}
                    data-testid="selection-select-all"
                >
                    {selectAllLabel}
                </Button>
                <Button type="button" variant="outline" className="min-h-11" onClick={onClear} disabled={pending} data-testid="selection-clear">
                    {clearLabel}
                </Button>
                <Button type="button" variant="outline" className="min-h-11" onClick={onExit} disabled={pending} data-testid="selection-cancel">
                    {exitLabel}
                </Button>
            </div>
            {emptyHint && (
                <p className="text-muted-foreground text-sm" data-testid="selection-empty">
                    {emptyHint}
                </p>
            )}
            <div className="flex flex-wrap gap-2">
                <Button
                    type="button"
                    className="min-h-11 flex-1"
                    onClick={onPrimary}
                    disabled={pending || primaryDisabled}
                    data-testid="selection-buy"
                >
                    {primaryLabel}
                </Button>
                <Button
                    type="button"
                    variant="secondary"
                    className="min-h-11 flex-1"
                    onClick={onSecondary}
                    disabled={pending || secondaryDisabled}
                    data-testid="selection-restore"
                >
                    {secondaryLabel}
                </Button>
            </div>
        </div>
    );
}
