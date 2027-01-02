import { Store } from 'lucide-react';
import { useState } from 'react';

// A shop's tile: custom family logo, else brand logo (built-in or weekly sweep), else its first letter.
// Custom logos are private; brand logos are stored by us and cached for a year.
export function ShopLogo({
    name,
    logo,
    fallbackLogo,
    className = 'size-10 rounded-xl',
}: {
    name: string;
    logo?: string | null;
    fallbackLogo?: string | null;
    className?: string;
}) {
    const [failed, setFailed] = useState<string | null>(null);
    const src = logo && failed !== logo ? logo : fallbackLogo && failed !== fallbackLogo ? fallbackLogo : null;
    if (src) {
        return (
            <span className={`flex shrink-0 items-center justify-center overflow-hidden border bg-white ${className}`}>
                <img
                    src={src}
                    alt=""
                    loading="lazy"
                    decoding="async"
                    className="size-full object-contain p-0.5"
                    onError={() => setFailed(src)}
                />
            </span>
        );
    }
    const letter = name.trim().charAt(0).toLocaleUpperCase();
    return (
        <span className={`bg-accent-subtle text-primary flex shrink-0 items-center justify-center font-bold ${className}`} aria-hidden>
            {letter || <Store className="size-5" />}
        </span>
    );
}
