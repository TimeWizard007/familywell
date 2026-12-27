import type { ShoppingDisplay, ShoppingGrouping } from '@/lib/shopping-view';

const chip = (on: boolean) =>
    `focus-visible:ring-ring min-h-11 shrink-0 rounded-full border px-3 text-sm font-semibold whitespace-nowrap focus-visible:ring-2 focus-visible:outline-none ${
        on ? 'bg-primary text-primary-foreground border-primary' : 'bg-surface-card text-primary'
    }`;

export function ViewBar({
    display,
    grouping,
    labels,
    onDisplay,
    onGrouping,
}: {
    display: ShoppingDisplay;
    grouping: ShoppingGrouping;
    labels: Record<ShoppingDisplay | ShoppingGrouping, string>;
    onDisplay: (display: ShoppingDisplay) => void;
    onGrouping: (grouping: ShoppingGrouping) => void;
}) {
    const displays: ShoppingDisplay[] = ['list', 'tile'];
    const groupings: ShoppingGrouping[] = ['shop_order', 'name', 'shop', 'department'];

    return (
        <div data-scroll-x className="-mx-4 flex gap-2 overflow-x-auto px-4">
            {displays.map((mode) => (
                <button key={mode} type="button" aria-pressed={display === mode} onClick={() => onDisplay(mode)} className={chip(display === mode)}>
                    {labels[mode]}
                </button>
            ))}
            <span className="bg-border my-2 w-px shrink-0" />
            {groupings.map((mode) => (
                <button
                    key={mode}
                    type="button"
                    aria-pressed={grouping === mode}
                    onClick={() => onGrouping(mode)}
                    className={chip(grouping === mode)}
                >
                    {labels[mode]}
                </button>
            ))}
        </div>
    );
}
