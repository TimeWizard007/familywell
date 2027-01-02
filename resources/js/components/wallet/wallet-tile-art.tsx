import { CreditCard, Gift, Ticket } from 'lucide-react';
import { useState } from 'react';

import { ShopLogo } from '@/components/shopping/shop-logo';

export function WalletTileArt({
    kind,
    type,
    photoFrontThumbUrl,
    shopLinked,
    shopName,
    shopLogo,
    shopAutomaticLogo,
}: {
    kind: string;
    type: string;
    photoFrontThumbUrl?: string | null;
    shopLinked?: boolean;
    shopName?: string | null;
    shopLogo?: string | null;
    shopAutomaticLogo?: string | null;
}) {
    const [photoFailed, setPhotoFailed] = useState(false);
    if (photoFrontThumbUrl && !photoFailed) {
        return (
            <span className="border-border flex size-9 shrink-0 overflow-hidden rounded-lg border bg-white">
                <img
                    src={photoFrontThumbUrl}
                    alt=""
                    loading="lazy"
                    decoding="async"
                    className="size-full object-cover"
                    onError={() => setPhotoFailed(true)}
                />
            </span>
        );
    }
    if (shopLinked && shopName) {
        return <ShopLogo name={shopName} logo={shopLogo} fallbackLogo={shopAutomaticLogo} className="size-9 rounded-lg" />;
    }
    const Icon = kind === 'coupon' ? Ticket : kind === 'voucher' ? Gift : CreditCard;
    return (
        <span className="bg-background/70 text-primary flex size-9 shrink-0 items-center justify-center rounded-lg border" aria-hidden>
            <Icon className="size-4" />
            <span className="sr-only">{type}</span>
        </span>
    );
}
