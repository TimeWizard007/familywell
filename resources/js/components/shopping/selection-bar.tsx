import { Button } from '@/components/ui/button';

export function SelectionBar({
    countLabel,
    emptyHint,
    confirmLabel,
    confirmDisabled,
    clearLabel,
    exitLabel,
    selectAllLabel,
    error,
    pending,
    onConfirm,
    onClear,
    onExit,
    onSelectAll,
    className = 'top-16',
}: {
    countLabel: string;
    emptyHint: string | null;
    confirmLabel: string;
    confirmDisabled: boolean;
    clearLabel: string;
    exitLabel: string;
    selectAllLabel: string;
    error: string | null;
    pending: boolean;
    onConfirm: () => void;
    onClear: () => void;
    onExit: () => void;
    onSelectAll: () => void;
    className?: string;
}) {
    return (
        <>
            <div
                className={`bg-surface-card sticky z-20 flex flex-col gap-2 rounded-2xl border p-3 shadow-sm ${className}`}
                data-testid="selection-bar"
            >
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
            </div>
            <div className="fixed inset-x-0 bottom-0 z-30 md:left-(--sidebar-width)">
                <div className="mx-auto flex w-full max-w-2xl px-4 pb-[calc(1rem+env(safe-area-inset-bottom))]">
                    <Button
                        type="button"
                        className="min-h-11 w-full"
                        onClick={onConfirm}
                        disabled={pending || confirmDisabled}
                        data-testid="selection-confirm"
                    >
                        {confirmLabel}
                    </Button>
                </div>
            </div>
        </>
    );
}
