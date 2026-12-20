import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, MapPin } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

import { ScanLink } from '@/components/scan-link';
import { clearScanDraft, readScanDraft } from '@/lib/scan-draft';

import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { trimQty } from '@/lib/exact-qty';
import { useT } from '@/lib/i18n';
import { useInventoryRealtime } from '@/lib/inventory-realtime';
import type { BreadcrumbItem } from '@/types';

type Location = { id: number; key: string; name: string };
type QueueRow = {
    id: number;
    product: string | null;
    purchasedQuantity: string | null;
    purchasedUnit: string | null;
    purchasedStock: string | null;
    confirmedStock: string | null;
    received: string;
    remaining: string | null;
    unresolved: boolean;
    boughtAt: string | null;
    status: string;
    locationId: number | null;
    occurrenceNo: number;
};
type LineDraft = { location_id: string; quantity: string; expires_on: string; lot_code: string };

export default function InventoryReceive({ queue, locations, familyId }: { queue: QueueRow[]; locations: Location[]; familyId?: number }) {
    const t = useT();
    useInventoryRealtime(familyId);
    const [selected, setSelected] = useState<number[]>([]);
    const [openId, setOpenId] = useState<number | null>(queue[0]?.id ?? null);
    const [error, setError] = useState<string | null>(null);
    const [scannedLocationId, setScannedLocationId] = useState<string | null>(null);

    useEffect(() => {
        const draft = readScanDraft();
        const locationId = draft?.toLocationId ?? draft?.locationId;
        if (!locationId) return;
        setScannedLocationId(String(locationId));
        clearScanDraft();
    }, []);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('inventory.title'), href: '/m/inventory' },
        { title: t('inventory.receive_title'), href: '/m/inventory/receive' },
    ];

    const toggle = (id: number) => setSelected((current) => (current.includes(id) ? current.filter((x) => x !== id) : [...current, id]));

    const receiveBulk = () => {
        const items = queue
            .filter((row) => selected.includes(row.id) && !row.unresolved && row.remaining)
            .map((row) => ({
                occurrence_id: row.id,
                quantity: row.remaining,
                location_id: scannedLocationId ? Number(scannedLocationId) : (row.locationId ?? locations[0]?.id),
                idempotency_key: `bulk:${row.id}:${row.received}`,
            }));
        if (items.length === 0) return;
        router.post(route('inventory.receive.bulk'), { items }, { preserveScroll: true, onError: () => setError(t('inventory.receive_failed')) });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('inventory.receive_title')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4">
                <Link href="/m/inventory" className="text-muted-foreground flex items-center gap-1.5 text-sm">
                    <ArrowLeft className="size-4" /> {t('inventory.back_to_inventory')}
                </Link>
                <header className="flex items-start justify-between gap-3">
                    <div>
                        <h1 className="font-heading text-primary text-2xl">{t('inventory.receive_title')}</h1>
                        <p className="text-muted-foreground text-sm">{t('inventory.receive_subtitle')}</p>
                    </div>
                    <ScanLink intent="putaway" returnTo="/m/inventory/receive" label={t('inventory.scan_action')} />
                </header>
                {error ? <p className="text-destructive text-sm">{error}</p> : null}
                {queue.length === 0 ? (
                    <p className="text-muted-foreground text-sm">{t('inventory.receive_empty')}</p>
                ) : (
                    <>
                        {selected.length > 0 ? (
                            <Button type="button" onClick={receiveBulk} className="w-full sm:w-auto">
                                {t('inventory.receive_selected', { count: selected.length })}
                            </Button>
                        ) : null}
                        <ul className="flex flex-col gap-2">
                            {queue.map((row) => (
                                <li key={row.id} className="bg-surface-card rounded-2xl border p-3">
                                    <div className="flex items-start gap-3">
                                        <Checkbox
                                            className="mt-1"
                                            checked={selected.includes(row.id)}
                                            disabled={row.unresolved}
                                            onCheckedChange={() => toggle(row.id)}
                                            aria-label={row.product ?? t('inventory.receive_title')}
                                        />
                                        <button
                                            type="button"
                                            className="min-w-0 flex-1 text-left"
                                            onClick={() => setOpenId(openId === row.id ? null : row.id)}
                                        >
                                            <span className="text-primary block truncate text-[15px]">{row.product}</span>
                                            <span className="text-muted-foreground mt-0.5 block text-xs tabular-nums">
                                                {t(`inventory.receipt_status_${row.status}`)} ·{' '}
                                                {t('inventory.received_of', {
                                                    received: trimQty(row.received) || '0',
                                                    total: trimQty(row.confirmedStock ?? row.purchasedStock) || '—',
                                                })}
                                            </span>
                                            <span className="text-muted-foreground block text-xs">
                                                {row.purchasedQuantity
                                                    ? `${trimQty(row.purchasedQuantity)} ${row.purchasedUnit ?? ''}`.trim()
                                                    : t('inventory.quantity_unresolved')}
                                                {row.boughtAt ? ` · ${row.boughtAt.slice(0, 10)}` : ''}
                                            </span>
                                        </button>
                                    </div>
                                    {openId === row.id ? (
                                        <ReceiveForm row={row} locations={locations} scannedLocationId={scannedLocationId} onError={setError} />
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </div>
        </AppLayout>
    );
}

function ReceiveForm({
    row,
    locations,
    scannedLocationId,
    onError,
}: {
    row: QueueRow;
    locations: Location[];
    scannedLocationId: string | null;
    onError: (message: string | null) => void;
}) {
    const t = useT();
    const defaultLocation = scannedLocationId ?? String(row.locationId ?? locations[0]?.id ?? '');
    const [confirm, setConfirm] = useState('');
    const [lines, setLines] = useState<LineDraft[]>([{ location_id: defaultLocation, quantity: row.remaining ?? '', expires_on: '', lot_code: '' }]);
    const remainingLabel = useMemo(() => trimQty(row.remaining) || '—', [row.remaining]);

    useEffect(() => {
        if (!scannedLocationId) return;
        setLines((cur) => cur.map((line, i) => (i === 0 ? { ...line, location_id: scannedLocationId } : line)));
    }, [row.id, scannedLocationId]);

    const submit = () => {
        onError(null);
        router.post(
            route('inventory.receive.store', row.id),
            {
                confirm_stock: row.unresolved ? confirm : undefined,
                lines: lines.map((line) => ({
                    location_id: Number(line.location_id),
                    quantity: line.quantity,
                    expires_on: line.expires_on || null,
                    lot_code: line.lot_code || null,
                })),
                idempotency_key: `ui:${row.id}:${row.received}:${lines.map((l) => l.quantity).join('+')}`,
            },
            { preserveScroll: true, onError: () => onError(t('inventory.receive_failed')) },
        );
    };

    return (
        <div className="mt-3 flex flex-col gap-3 border-t pt-3">
            {row.unresolved ? (
                <div className="flex flex-col gap-1">
                    <Label htmlFor={`confirm-${row.id}`}>{t('inventory.confirm_purchase_quantity')}</Label>
                    <Input id={`confirm-${row.id}`} value={confirm} onChange={(e) => setConfirm(e.target.value)} inputMode="decimal" />
                </div>
            ) : (
                <p className="text-muted-foreground text-xs">{t('inventory.remaining_to_receive', { quantity: remainingLabel })}</p>
            )}
            {lines.map((line, index) => (
                <div key={index} className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                    <div className="flex flex-col gap-1">
                        <Label>{t('inventory.quantity_label')}</Label>
                        <Input
                            value={line.quantity}
                            onChange={(e) => setLines((cur) => cur.map((l, i) => (i === index ? { ...l, quantity: e.target.value } : l)))}
                            inputMode="decimal"
                        />
                    </div>
                    <div className="flex flex-col gap-1">
                        <Label>{t('inventory.location_label')}</Label>
                        <Picker
                            searchable={false}
                            fallbackIcon={MapPin}
                            options={locations.map((location) => ({ value: String(location.id), label: location.name }))}
                            selected={[line.location_id]}
                            onChange={(next) =>
                                setLines((cur) => cur.map((l, i) => (i === index ? { ...l, location_id: next[0] ?? l.location_id } : l)))
                            }
                        />
                    </div>
                    <div className="flex flex-col gap-1">
                        <Label>{t('inventory.expires_label')}</Label>
                        <Input
                            type="date"
                            value={line.expires_on}
                            onChange={(e) => setLines((cur) => cur.map((l, i) => (i === index ? { ...l, expires_on: e.target.value } : l)))}
                        />
                    </div>
                    <div className="flex flex-col gap-1">
                        <Label>{t('inventory.lot_code')}</Label>
                        <Input
                            value={line.lot_code}
                            onChange={(e) => setLines((cur) => cur.map((l, i) => (i === index ? { ...l, lot_code: e.target.value } : l)))}
                        />
                    </div>
                </div>
            ))}
            <div className="flex flex-wrap gap-2">
                <Button
                    type="button"
                    variant="outline"
                    onClick={() => setLines((cur) => [...cur, { location_id: defaultLocation, quantity: '', expires_on: '', lot_code: '' }])}
                >
                    {t('inventory.add_receipt_line')}
                </Button>
                <Button type="button" onClick={submit}>
                    {t('inventory.confirm_receipt')}
                </Button>
            </div>
        </div>
    );
}
