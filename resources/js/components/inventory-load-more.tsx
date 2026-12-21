import { router } from '@inertiajs/react';

import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';

export type InventoryPageMeta = {
    page: number;
    perPage: number;
    total: number;
    hasMore: boolean;
    nextPage: number | null;
};

export function InventoryLoadMore({
    page,
    href,
    query = {},
    pageParam = 'page',
}: {
    page?: InventoryPageMeta | null;
    href: string;
    query?: Record<string, string | number | boolean | null | undefined>;
    pageParam?: string;
}) {
    const t = useT();
    if (!page) return null;
    return (
        <div className="flex flex-col items-center gap-2 py-2">
            <p className="text-muted-foreground text-xs">
                {t('inventory.page_status', { shown: Math.min(page.page * page.perPage, page.total), total: page.total })}
            </p>
            {page.hasMore && page.nextPage ? (
                <Button
                    type="button"
                    variant="outline"
                    className="min-h-11"
                    onClick={() =>
                        router.get(
                            href,
                            { ...query, [pageParam]: page.nextPage },
                            { preserveScroll: true, preserveState: true },
                        )
                    }
                >
                    {t('inventory.load_more')}
                </Button>
            ) : null}
        </div>
    );
}
