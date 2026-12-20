import { CategoryIcon } from '@/components/category-icon';
import type { FuelCard } from '@/lib/fuel-cards';

export function FuelCardGlyph({ card }: { card: Pick<FuelCard, 'icon' | 'color' | 'name'> }) {
    return (
        <span
            className="flex size-11 shrink-0 items-center justify-center rounded-xl text-white"
            style={{ background: card.color || '#B5623C' }}
            aria-hidden
        >
            <CategoryIcon icon={card.icon || 'fuel'} className="size-5" />
        </span>
    );
}
