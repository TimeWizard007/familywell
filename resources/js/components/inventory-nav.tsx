import { Link } from '@inertiajs/react';
import { Briefcase, History, MapPin, Package, QrCode, Settings, ShieldCheck, Warehouse, Wrench } from 'lucide-react';

import { useT } from '@/lib/i18n';

const DESTINATIONS = [
    { href: '/m/inventory/products', labelKey: 'inventory.view_products', icon: Package },
    { href: '/m/inventory/assets', labelKey: 'inventory.assets_title', icon: Briefcase },
    { href: '/m/inventory/warehouses', labelKey: 'inventory.view_warehouses', icon: Warehouse },
    { href: '/m/inventory/locations', labelKey: 'inventory.view_locations', icon: MapPin },
    { href: '/m/inventory/movements', labelKey: 'inventory.view_movements', icon: History },
    { href: '/m/inventory/assets/warranties', labelKey: 'inventory.warranties_title', icon: ShieldCheck },
    { href: '/m/inventory/assets/maintenance', labelKey: 'inventory.maintenance_title', icon: Wrench },
    { href: '/m/inventory/labels', labelKey: 'inventory.labels_title', icon: QrCode },
    { href: '/m/inventory/settings', labelKey: 'inventory.settings', icon: Settings },
] as const;

export function InventoryNav() {
    const t = useT();

    return (
        <nav aria-label={t('inventory.nav_label')} data-inventory-nav>
            <ul className="grid grid-cols-3 gap-2 md:flex md:flex-wrap">
                {DESTINATIONS.map(({ href, labelKey, icon: Icon }) => {
                    const label = t(labelKey);
                    return (
                        <li key={href} className="min-w-0 md:contents">
                            <Link
                                href={href}
                                className="border-border text-primary hover:bg-surface focus-visible:ring-ring flex min-h-11 w-full flex-col items-center justify-center gap-1 rounded-xl border px-1.5 py-2 text-center focus-visible:ring-2 focus-visible:outline-hidden md:min-h-11 md:w-auto md:flex-row md:gap-2 md:rounded-lg md:px-3 md:py-2 md:text-left"
                            >
                                <Icon className="size-4 shrink-0" aria-hidden="true" />
                                <span className="w-full text-xs leading-tight break-words whitespace-normal md:w-auto md:text-sm">{label}</span>
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
