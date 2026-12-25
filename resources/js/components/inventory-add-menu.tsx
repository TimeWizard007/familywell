import { Link } from '@inertiajs/react';
import { Briefcase, MapPin, Package, Plus, Warehouse } from 'lucide-react';

import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { useT } from '@/lib/i18n';

export function InventoryAddMenu({ canManage, open, onOpenChange }: { canManage: boolean; open: boolean; onOpenChange: (open: boolean) => void }) {
    const t = useT();

    return (
        <DropdownMenu open={open} onOpenChange={onOpenChange}>
            <DropdownMenuTrigger asChild>
                <Button type="button" className="min-h-11 shrink-0" aria-label={t('inventory.quick_add')} data-inventory-add>
                    <Plus className="size-4" /> {t('inventory.quick_add')}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="min-w-56">
                <DropdownMenuItem asChild>
                    <Link href="/m/inventory/products?new=1">
                        <Package className="size-4" /> {t('inventory.add_product')}
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuItem asChild>
                    <Link href="/m/inventory/assets/register">
                        <Briefcase className="size-4" /> {t('inventory.register_asset')}
                    </Link>
                </DropdownMenuItem>
                {canManage ? (
                    <DropdownMenuItem asChild>
                        <Link href="/m/inventory/warehouses?new=1">
                            <Warehouse className="size-4" /> {t('inventory.add_warehouse')}
                        </Link>
                    </DropdownMenuItem>
                ) : null}
                {canManage ? (
                    <DropdownMenuItem asChild>
                        <Link href="/m/inventory/locations?new=1">
                            <MapPin className="size-4" /> {t('inventory.add_location')}
                        </Link>
                    </DropdownMenuItem>
                ) : null}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
