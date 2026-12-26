import { router } from '@inertiajs/react';
import { useMemo, useState } from 'react';

import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { ResponsiveModal } from '@/components/ui/responsive-modal';
import { type FuelCard } from '@/lib/fuel-cards';
import { useT } from '@/lib/i18n';

export type FuelVehicleOpt = { id: number; name: string };

export function FuelCardRefuelButton({
    card,
    vehicles,
    size,
    defaultOpen = false,
}: {
    card: FuelCard;
    vehicles: FuelVehicleOpt[];
    size?: 'sm' | 'default';
    defaultOpen?: boolean;
}) {
    const t = useT();
    const [open, setOpen] = useState(defaultOpen);
    if (card.archived) return null;

    return (
        <>
            <Button type="button" size={size} onClick={() => setOpen(true)}>
                {t('vehicles.fuel_card_quick_add')}
            </Button>
            <FuelCardRefuelModal card={card} vehicles={vehicles} open={open} onOpenChange={setOpen} />
        </>
    );
}

export function FuelCardRefuelModal({
    card,
    vehicles,
    open,
    onOpenChange,
}: {
    card: FuelCard;
    vehicles: FuelVehicleOpt[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const t = useT();
    const defaultId = card.vehicleId && vehicles.some((v) => v.id === card.vehicleId) ? String(card.vehicleId) : '';
    const [vehicleId, setVehicleId] = useState(defaultId);
    const options = useMemo(
        () => [{ value: '', label: t('vehicles.choose') }, ...vehicles.map((v) => ({ value: String(v.id), label: v.name }))],
        [t, vehicles],
    );

    const continueRefuel = () => {
        if (!vehicleId) return;
        router.visit(`/m/vehicles/${vehicleId}/fuel?card=${card.id}`);
    };

    return (
        <ResponsiveModal
            open={open}
            onOpenChange={(next) => {
                if (next) setVehicleId(defaultId);
                onOpenChange(next);
            }}
            title={t('vehicles.fuel_card_quick_add')}
            footer={
                <Button type="button" className="w-full" disabled={!vehicleId} onClick={continueRefuel}>
                    {t('vehicles.fuel_card_continue_refuel')}
                </Button>
            }
        >
            <div className="flex flex-col gap-3 pb-1">
                <p className="text-muted-foreground text-sm">{t('vehicles.fuel_card_choose_vehicle_hint')}</p>
                {vehicles.length === 0 ? (
                    <p className="text-sm">{t('vehicles.fuel_card_no_vehicles')}</p>
                ) : (
                    <div className="grid gap-1.5">
                        <Label>{t('vehicles.fuel_card_refuel_vehicle')}</Label>
                        <Picker
                            options={options}
                            selected={vehicleId ? [vehicleId] : ['']}
                            onChange={(v) => setVehicleId(v[0] === '' ? '' : (v[0] ?? ''))}
                        />
                    </div>
                )}
            </div>
        </ResponsiveModal>
    );
}
