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
                className="bg-surface-card max-w-[calc(100%-2rem)]"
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
