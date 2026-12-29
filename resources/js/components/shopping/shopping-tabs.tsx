import { router } from '@inertiajs/react';

import { useT } from '@/lib/i18n';

export type ShoppingTab = 'lists' | 'shops' | 'dictionary';

export function ShoppingTabs({
    view,
    onChange,
}: {
    view: ShoppingTab;
    onChange?: (next: ShoppingTab) => void;
}) {
    const t = useT();
    const labels: Record<ShoppingTab, string> = {
        lists: t('shopping.tab_lists'),
        shops: t('shopping.tab_shops'),
        dictionary: t('shopping.tab_dictionary'),
    };

    const go = (next: ShoppingTab) => {
        if (next === view) {
            return;
        }
        if (onChange && next !== 'dictionary' && view !== 'dictionary') {
            onChange(next);
            return;
        }
        router.visit(next === 'lists' ? '/m/shopping' : next === 'shops' ? '/m/shopping/shops' : '/m/shopping/dictionary');
    };

    return (
        <div className="border-border bg-surface flex rounded-full border p-1" data-scroll-x>
            {(['lists', 'shops', 'dictionary'] as const).map((tab) => (
                <button
                    key={tab}
                    type="button"
                    onClick={() => go(tab)}
                    className={`min-w-0 flex-1 rounded-full px-2 py-1.5 text-sm font-medium transition-colors ${
                        view === tab ? 'bg-accent-strong text-accent-strong-foreground' : 'text-primary'
                    }`}
                >
                    <span className="block truncate">{labels[tab]}</span>
                </button>
            ))}
        </div>
    );
}
