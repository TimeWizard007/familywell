import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

export function BuyConfirm({
    open,
    title,
    description,
    confirmLabel,
    cancelLabel,
    pending,
    onCancel,
    onConfirm,
    onClosed,
}: {
    open: boolean;
    title: string;
    description: string;
    confirmLabel: string;
    cancelLabel: string;
    pending: boolean;
    onCancel: () => void;
    onConfirm: () => void;
    onClosed?: () => void;
}) {
    return (
        <Dialog open={open} onOpenChange={(next) => !next && !pending && onCancel()}>
            <DialogContent
                className="bg-surface-card w-[calc(100%-2rem)] max-w-lg"
                onCloseAutoFocus={(event) => {
                    if (!onClosed) return;
                    event.preventDefault();
                    onClosed();
                }}
            >
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onCancel} disabled={pending} className="min-h-11">
                        {cancelLabel}
                    </Button>
                    <Button type="button" onClick={onConfirm} disabled={pending} className="min-h-11">
                        {confirmLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export function BulkChoice({
    open,
    title,
    description,
    buyLabel,
    restoreLabel,
    cancelLabel,
    onBuy,
    onRestore,
    onCancel,
}: {
    open: boolean;
    title: string;
    description: string;
    buyLabel: string;
    restoreLabel: string;
    cancelLabel: string;
    onBuy: () => void;
    onRestore: () => void;
    onCancel: () => void;
}) {
    return (
        <Dialog open={open} onOpenChange={(next) => !next && onCancel()}>
            <DialogContent className="bg-surface-card w-[calc(100%-2rem)] max-w-lg">
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                <DialogFooter className="flex-col gap-2 sm:flex-col">
                    <Button type="button" onClick={onBuy} className="min-h-11 w-full">
                        {buyLabel}
                    </Button>
                    <Button type="button" variant="secondary" onClick={onRestore} className="min-h-11 w-full">
                        {restoreLabel}
                    </Button>
                    <Button type="button" variant="outline" onClick={onCancel} className="min-h-11 w-full">
                        {cancelLabel}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
