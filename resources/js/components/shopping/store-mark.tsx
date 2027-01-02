import { ShopLogo } from '@/components/shopping/shop-logo';

// Show a Shopping shop logo only when the free-text store name matches one family shop exactly.
export function StoreMark({ store, logos, className = 'size-5 rounded-md' }: { store?: string | null; logos?: Record<string, string | null>; className?: string }) {
    if (!store || !logos || !(store in logos)) {
        return null;
    }

    return <ShopLogo name={store} logo={logos[store]} className={className} />;
}
