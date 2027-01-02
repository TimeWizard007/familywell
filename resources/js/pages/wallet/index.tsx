import { Head, Link, router } from '@inertiajs/react';
import { CreditCard, Lock, Plus, Search, Star, Users } from 'lucide-react';
import { useMemo, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { WalletTileArt } from '@/components/wallet/wallet-tile-art';
import AppLayout from '@/layouts/app-layout';
import { useAddAction } from '@/lib/add-action';
import { dayText, useT } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';

type Card = {
    id: number;
    name: string;
    type: string;
    kind: string;
    visibility: string;
    color: string;
    last4: string | null;
    favorite: boolean;
    expiresOn: string | null;
    status: string;
    shelf: string;
    cardholder: string | null;
    owner: string | null;
    providerName: string | null;
    shopName: string | null;
    shopLinked?: boolean;
    shopLogo?: string | null;
    shopAutomaticLogo?: string | null;
    photoFrontThumbUrl?: string | null;
    offerType: string | null;
    discountPercent: string | null;
    discountAmount: string | null;
    remainingValue: string | null;
    currency: string | null;
};

const ALL = '__all__';
const KINDS = [ALL, 'card', 'coupon', 'voucher'] as const;
const SHELVES = ['active', 'history'] as const;
const COLORS: Record<string, string> = {
    slate: 'bg-slate-100 dark:bg-slate-800',
    green: 'bg-emerald-100 dark:bg-emerald-950',
    blue: 'bg-sky-100 dark:bg-sky-950',
    amber: 'bg-amber-100 dark:bg-amber-950',
    rose: 'bg-rose-100 dark:bg-rose-950',
    violet: 'bg-violet-100 dark:bg-violet-950',
};

function VisibilityIcon({ visibility }: { visibility: string }) {
    if (visibility === 'private') return <Lock className="text-muted-foreground size-3.5 shrink-0" />;
    return <Users className="text-muted-foreground size-3.5 shrink-0" />;
}

function compactPercent(value: string): string {
    return value.replace(/\.00$/, '');
}

function tileDetail(card: Card, t: ReturnType<typeof useT>): string | null {
    if (card.kind === 'voucher' && card.remainingValue) {
        return `${card.remainingValue} ${card.currency ?? ''}`.trim();
    }
    if (card.kind === 'coupon' && card.offerType === 'percent' && card.discountPercent) {
        return t('wallet.offer_percent_value', { percent: compactPercent(card.discountPercent) });
    }
    if (card.kind === 'coupon' && card.offerType === 'fixed' && card.discountAmount) {
        return `${card.discountAmount} ${card.currency ?? ''}`.trim();
    }
    return null;
}

type WalletDisplay = 'list' | 'tile';

const layoutChip = (on: boolean) =>
    `focus-visible:ring-ring min-h-11 shrink-0 rounded-full border px-3 text-sm font-semibold whitespace-nowrap focus-visible:ring-2 focus-visible:outline-none ${
        on ? 'bg-primary text-primary-foreground border-primary' : 'bg-surface-card text-primary'
    }`;

export default function WalletIndex({
    cards,
    notice = null,
    walletUi = { display: 'tile' },
}: {
    cards: Card[];
    canCreate?: boolean;
    notice?: string | null;
    walletUi?: { display: WalletDisplay };
}) {
    const t = useT();
    const breadcrumbs: BreadcrumbItem[] = [{ title: t('nav.wallet'), href: '/m/wallet' }];
    const [query, setQuery] = useState('');
    const [shelf, setShelf] = useState<(typeof SHELVES)[number]>('active');
    const [kind, setKind] = useState<(typeof KINDS)[number]>(ALL);
    const [visibility, setVisibility] = useState(ALL);
    const [favoritesOnly, setFavoritesOnly] = useState(false);
    const [display, setDisplay] = useState<WalletDisplay>(walletUi.display === 'list' ? 'list' : 'tile');
    const create = () => router.visit(route('wallet.create'));
    useAddAction(create, { label: 'create.wallet', icon: CreditCard });
    const patchDisplay = (next: WalletDisplay) => {
        setDisplay(next);
        router.patch('/m/wallet/appearance', { display: next }, { preserveScroll: true, preserveState: true });
    };

    const visible = useMemo(() => {
        const q = query.trim().toLowerCase();
        return cards.filter((card) => {
            if ((card.shelf || 'active') !== shelf) return false;
            if (favoritesOnly && !card.favorite) return false;
            if (kind !== ALL && card.kind !== kind) return false;
            if (visibility !== ALL && card.visibility !== visibility) return false;
            if (!q) return true;
            return [card.name, card.cardholder, card.owner, card.last4, card.providerName].some((value) => (value ?? '').toLowerCase().includes(q));
        });
    }, [cards, query, shelf, kind, visibility, favoritesOnly]);

    const favorites = visible.filter((card) => card.favorite);
    const rest = visible.filter((card) => !card.favorite);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('nav.wallet')} />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4">
                <header className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-56 flex-1">
                        <h1 className="font-heading text-primary text-2xl">{t('wallet.title')}</h1>
                        <p className="text-muted-foreground text-sm">{t('wallet.subtitle')}</p>
                    </div>
                    <Button onClick={create}>
                        <Plus className="size-4" />
                        {t('wallet.add')}
                    </Button>
                </header>

                {notice && <p className="bg-accent text-accent-foreground rounded-xl px-3 py-2 text-sm">{notice}</p>}

                <div className="relative">
                    <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                    <Input value={query} onChange={(e) => setQuery(e.target.value)} placeholder={t('wallet.search')} className="pl-9 text-base" />
                </div>

                <div data-scroll-x className="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1" data-wallet-display={display}>
                    {(['tile', 'list'] as const).map((mode) => (
                        <button
                            key={mode}
                            type="button"
                            aria-pressed={display === mode}
                            onClick={() => patchDisplay(mode)}
                            className={layoutChip(display === mode)}
                        >
                            {mode === 'tile' ? t('wallet.view_tiles') : t('wallet.view_list')}
                        </button>
                    ))}
                </div>

                <div data-scroll-x className="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1">
                    {SHELVES.map((value) => (
                        <Button key={value} type="button" size="sm" variant={shelf === value ? 'default' : 'outline'} onClick={() => setShelf(value)}>
                            {t(`wallet.view_${value}`)}
                        </Button>
                    ))}
                </div>

                <div data-scroll-x className="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1">
                    {KINDS.map((value) => (
                        <Button key={value} type="button" size="sm" variant={kind === value ? 'default' : 'outline'} onClick={() => setKind(value)}>
                            {value === ALL ? t('wallet.filter_all') : t(`wallet.kind_${value}`)}
                        </Button>
                    ))}
                </div>

                <div data-scroll-x className="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1">
                    <Button type="button" size="sm" variant={favoritesOnly ? 'default' : 'outline'} onClick={() => setFavoritesOnly((v) => !v)}>
                        <Star className={`size-3.5 ${favoritesOnly ? 'fill-current' : ''}`} />
                        {t('wallet.favorites')}
                    </Button>
                    {[ALL, 'private', 'family', 'adults', 'members'].map((value) => (
                        <Button
                            key={value}
                            type="button"
                            size="sm"
                            variant={visibility === value ? 'default' : 'outline'}
                            onClick={() => setVisibility(value)}
                        >
                            {value === ALL ? t('wallet.filter_all') : t(`wallet.visibility_${value}`)}
                        </Button>
                    ))}
                </div>

                {visible.length === 0 ? (
                    <div className="rounded-2xl border p-6 text-center">
                        <p className="font-medium">{shelf === 'history' ? t('wallet.empty_history') : t('wallet.empty')}</p>
                        <p className="text-muted-foreground mt-1 text-sm">{shelf === 'history' ? t('wallet.empty_history_hint') : t('wallet.empty_hint')}</p>
                    </div>
                ) : (
                    <>
                        {favorites.length > 0 && <CardCollection title={t('wallet.favorites')} cards={favorites} t={t} display={display} />}
                        <CardCollection
                            title={favorites.length > 0 ? t('wallet.all_items') : undefined}
                            cards={rest}
                            t={t}
                            display={display}
                        />
                    </>
                )}
            </div>
        </AppLayout>
    );
}

function CardCollection({
    title,
    cards,
    t,
    display,
}: {
    title?: string;
    cards: Card[];
    t: ReturnType<typeof useT>;
    display: WalletDisplay;
}) {
    if (cards.length === 0) return null;
    return (
        <section className="flex flex-col gap-2">
            {title && <h2 className="text-muted-foreground text-xs font-medium tracking-wide uppercase">{title}</h2>}
            {display === 'list' ? <CardList cards={cards} t={t} /> : <CardGrid cards={cards} t={t} />}
        </section>
    );
}

function CardGrid({ cards, t }: { cards: Card[]; t: ReturnType<typeof useT> }) {
    return (
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
            {cards.map((card) => {
                const detail = tileDetail(card, t);
                return (
                    <Link
                        key={card.id}
                        href={route('wallet.show', card.id)}
                        className={`hover:border-accent flex min-h-28 flex-col rounded-2xl border p-3 ${COLORS[card.color] ?? COLORS.slate}`}
                    >
                        <div className="flex items-start gap-1.5">
                            <WalletTileArt
                                kind={card.kind}
                                type={card.type}
                                photoFrontThumbUrl={card.photoFrontThumbUrl}
                                shopLinked={card.shopLinked}
                                shopName={card.shopName}
                                shopLogo={card.shopLogo}
                                shopAutomaticLogo={card.shopAutomaticLogo}
                            />
                            <span className="min-w-0 flex-1 truncate font-medium">{card.name}</span>
                            {card.favorite && <Star className="size-3.5 shrink-0 fill-current" />}
                            <VisibilityIcon visibility={card.visibility} />
                        </div>
                        <p className="text-muted-foreground mt-1 truncate text-xs">
                            {card.kind === 'card' ? t(`wallet.type_${card.type}`) : t(`wallet.kind_${card.kind}`)}
                        </p>
                        {card.cardholder && <p className="text-muted-foreground truncate text-xs">{card.cardholder}</p>}
                        {card.providerName && <p className="text-muted-foreground truncate text-xs">{card.providerName}</p>}
                        {detail && <p className="mt-1 truncate text-xs font-medium">{detail}</p>}
                        {card.expiresOn && <p className="text-muted-foreground truncate text-xs">{dayText(card.expiresOn)}</p>}
                        <div className="mt-auto flex items-center justify-between gap-2 pt-3">
                            <span className="text-muted-foreground truncate text-xs">{card.last4 ? `•••• ${card.last4}` : ''}</span>
                            <Badge variant="outline">{card.status === 'active' ? t(`wallet.visibility_${card.visibility}`) : t(`wallet.status_${card.status}`)}</Badge>
                        </div>
                    </Link>
                );
            })}
        </div>
    );
}

function CardList({ cards, t }: { cards: Card[]; t: ReturnType<typeof useT> }) {
    return (
        <div className="flex flex-col gap-2">
            {cards.map((card) => {
                const detail = tileDetail(card, t);
                const kindLabel = card.kind === 'card' ? t(`wallet.type_${card.type}`) : t(`wallet.kind_${card.kind}`);
                const meta = [kindLabel, card.cardholder, card.providerName, detail, card.expiresOn ? dayText(card.expiresOn) : null]
                    .filter(Boolean)
                    .join(' · ');
                return (
                    <Link
                        key={card.id}
                        href={route('wallet.show', card.id)}
                        className={`hover:border-accent flex min-h-14 items-center gap-3 rounded-2xl border p-3 ${COLORS[card.color] ?? COLORS.slate}`}
                    >
                        <WalletTileArt
                            kind={card.kind}
                            type={card.type}
                            photoFrontThumbUrl={card.photoFrontThumbUrl}
                            shopLinked={card.shopLinked}
                            shopName={card.shopName}
                            shopLogo={card.shopLogo}
                            shopAutomaticLogo={card.shopAutomaticLogo}
                        />
                        <div className="min-w-0 flex-1">
                            <div className="flex items-center gap-1.5">
                                <span className="min-w-0 flex-1 truncate font-medium">{card.name}</span>
                                {card.favorite && <Star className="size-3.5 shrink-0 fill-current" />}
                                <VisibilityIcon visibility={card.visibility} />
                            </div>
                            <p className="text-muted-foreground truncate text-xs">{meta}</p>
                        </div>
                        <div className="flex max-w-28 shrink-0 flex-col items-end gap-1">
                            <span className="text-muted-foreground truncate text-xs">{card.last4 ? `•••• ${card.last4}` : ''}</span>
                            <Badge variant="outline" className="max-w-full truncate">
                                {card.status === 'active' ? t(`wallet.visibility_${card.visibility}`) : t(`wallet.status_${card.status}`)}
                            </Badge>
                        </div>
                    </Link>
                );
            })}
        </div>
    );
}
