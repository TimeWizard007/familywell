import { CategoryIcon } from '@/components/category-icon';
import { Picker } from '@/components/picker';
import { CategoryCreateDialog } from '@/components/spending/category-create-dialog';
import { Button } from '@/components/ui/button';
import { useOptimistic } from '@/hooks/use-optimistic';
import AppLayout from '@/layouts/app-layout';
import { catLabel as catLabelOf, categoryMap, type CategoryDef } from '@/lib/categories';
import { useT } from '@/lib/i18n';
import { currencyOptions } from '@/lib/money';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import { Archive, Banknote, Pencil, Plus, RotateCcw, Sparkles } from 'lucide-react';
import { useState } from 'react';

// A category row carries its usage count so the UI can block deleting one that's still on spends.
type Category = CategoryDef & { id: number; inUse: number };

type Props = {
    currencies: string[];
    defaultCurrency: string | null;
    categories: Category[];
    canManage: boolean; // family admin? gates every write on this screen
    aiCategorize: boolean; // TypeSafe key present => the bulk "sort Other" tool is available
};

// Bulk AI re-categorisation of expenses left in "Other". The server works in batches (cursor = last
// spend id) so we can show real progress; we just loop until it reports nothing left. A failed batch
// stops the loop with the progress kept: running again resumes, since only "Other" rows are touched.
function AiSort({ total }: { total: number }) {
    const t = useT();
    const [state, setState] = useState<'idle' | 'running' | 'done' | 'failed'>('idle');
    const [processed, setProcessed] = useState(0);
    const [moved, setMoved] = useState(0);

    const run = async () => {
        setState('running');
        setProcessed(0);
        setMoved(0);
        const xsrf = decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
        let after: number | null = 0;
        let done = 0;
        let ok = 0;
        try {
            while (after !== null) {
                // Relative URL so the same-origin session cookie is sent (see shopping/list.tsx).
                const res = await fetch(route('spending.settings.recategorize', undefined, false), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, Accept: 'application/json' },
                    credentials: 'same-origin',
                    body: JSON.stringify({ after }),
                });
                if (!res.ok) throw new Error(String(res.status));
                const batch: { processed: number; updated: number; next: number | null } = await res.json();
                done += batch.processed;
                ok += batch.updated;
                setProcessed(done);
                setMoved(ok);
                after = batch.next;
            }
            setState('done');
            router.reload({ only: ['categories'] }); // refresh the per-category usage counts
        } catch {
            setState('failed');
        }
    };

    const pct = total === 0 ? 100 : Math.min(100, Math.round((processed / total) * 100));

    return (
        <div className="bg-surface-card flex flex-col gap-3 rounded-xl border p-5">
            <div>
                <h2 className="font-heading text-primary flex items-center gap-2 text-lg">
                    <Sparkles className="size-4" /> {t('spending.ai_sort_title')}
                </h2>
                <p className="text-muted-foreground text-sm">{t('spending.ai_sort_desc')}</p>
            </div>
            {state === 'running' || state === 'done' || state === 'failed' ? (
                <div className="flex flex-col gap-2">
                    <div
                        className="bg-muted h-2 w-full overflow-hidden rounded-full"
                        role="progressbar"
                        aria-valuenow={pct}
                        aria-valuemin={0}
                        aria-valuemax={100}
                    >
                        <div className="bg-primary h-full rounded-full transition-[width] duration-300" style={{ width: `${pct}%` }} />
                    </div>
                    <p className="text-muted-foreground text-sm" aria-live="polite">
                        {state === 'running' && `${t('spending.ai_sort_running')} ${processed}/${total}`}
                        {state === 'done' && t('spending.ai_sort_done', { moved, total: processed })}
                        {state === 'failed' && t('spending.ai_sort_failed')}
                    </p>
                </div>
            ) : (
                <p className="text-muted-foreground text-sm">
                    {total === 0 ? t('spending.ai_sort_nothing') : t('spending.ai_sort_pending', { count: total })}
                </p>
            )}
            <div>
                <Button type="button" onClick={run} disabled={state === 'running' || (total === 0 && state === 'idle')}>
                    <Sparkles className="size-4" /> {t('spending.ai_sort_run')}
                </Button>
            </div>
        </div>
    );
}

export default function SpendingSettings({ currencies, defaultCurrency, categories, canManage, aiCategorize }: Props) {
    const t = useT();
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('nav.spending'), href: '/m/spending' },
        { title: t('spending.settings'), href: route('spending.settings') },
    ];
    const catMap = categoryMap(categories);

    // Optimistic overlays so every control here reacts on tap: the currency select shows the new value,
    // a category's icon swaps, a deleted category row vanishes. Server props reconcile on reload.
    const currencyOpt = useOptimistic<string>();
    const archivedOpt = useOptimistic<boolean>();
    const [creating, setCreating] = useState(false);
    const [editing, setEditing] = useState<Category | null>(null);
    const isArchived = (c: Category) => archivedOpt.get(c.id, !!c.archived);
    const activeCategories = categories.filter((c) => !isArchived(c));
    const archivedCategories = categories.filter((c) => isArchived(c));
    const settle = <K extends string | number>(o: { clear: (id: K) => void }, id: K) => ({
        onSuccess: () => o.clear(id),
        onError: () => o.clear(id),
    });

    // Default currency: '' is the "auto" option (server stores null and falls back).
    const setCurrency = (value: string) => {
        currencyOpt.set('default', value);
        router.patch(
            route('spending.settings.update'),
            { default_currency: value || null },
            { preserveScroll: true, preserveState: true, ...settle(currencyOpt, 'default') },
        );
    };

    const archiveCategory = (c: Category) => {
        archivedOpt.set(c.id, true);
        router.delete(route('spending.categories.destroy', c.id), { preserveScroll: true, preserveState: true, ...settle(archivedOpt, c.id) });
    };

    const restoreCategory = (c: Category) => {
        archivedOpt.set(c.id, false);
        router.post(route('spending.categories.restore', c.id), {}, { preserveScroll: true, preserveState: true, ...settle(archivedOpt, c.id) });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('spending.settings')} />
            <div className="mx-auto flex w-full min-w-0 max-w-2xl flex-col gap-4 p-4">
                <div>
                    <h1 className="font-heading text-primary text-2xl">{t('spending.settings')}</h1>
                    <p className="text-muted-foreground text-sm">{t('spending.settings_sub')}</p>
                </div>

                {/* Default currency */}
                <div className="bg-surface-card flex flex-col gap-3 rounded-xl border p-5">
                    <div>
                        <h2 className="font-heading text-primary text-lg">{t('spending.default_currency')}</h2>
                        <p className="text-muted-foreground text-sm">{t('spending.default_currency_desc')}</p>
                    </div>
                    <div className="md:max-w-xs">
                        <Picker
                            options={[{ value: '', label: t('spending.currency_auto') }, ...currencyOptions(currencies)]}
                            selected={[currencyOpt.get('default', defaultCurrency ?? '')]}
                            onChange={([c]) => c !== undefined && setCurrency(c)}
                            disabled={!canManage}
                            fallbackIcon={Banknote}
                            ariaLabel={t('spending.default_currency')}
                        />
                    </div>
                </div>

                {/* Categories */}
                <div className="bg-surface-card flex min-w-0 flex-col gap-4 rounded-xl border p-5">
                    <div>
                        <h2 className="font-heading text-primary text-lg">{t('spending.categories')}</h2>
                        <p className="text-muted-foreground text-sm">{t('spending.categories_desc')}</p>
                    </div>

                    <ul className="flex flex-col divide-y">
                        {activeCategories.map((c) => {
                            const editable = canManage && !c.isDefault;
                            return (
                                <li key={c.id} className="flex items-center gap-3 py-2">
                                    <span className="flex size-11 shrink-0 items-center justify-center rounded-lg text-white" style={{ background: c.color }}>
                                        <CategoryIcon icon={c.icon} className="size-4" />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <div className="text-primary truncate text-sm font-medium">{catLabelOf(t, catMap, c.key)}</div>
                                        {c.inUse > 0 && (
                                            <div className="text-muted-foreground text-xs">
                                                {c.inUse} {t(c.inUse === 1 ? 'spending.spend_one' : 'spending.spend_other')}
                                            </div>
                                        )}
                                    </div>
                                    {editable && (
                                        <div className="flex shrink-0">
                                            <button
                                                type="button"
                                                onClick={() => setEditing(c)}
                                                aria-label={t('spending.edit_category')}
                                                className="text-muted-foreground hover:text-primary flex size-11 items-center justify-center rounded-lg"
                                            >
                                                <Pencil className="size-4" />
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => archiveCategory(c)}
                                                aria-label={t('spending.archive_category')}
                                                className="text-muted-foreground hover:text-primary flex size-11 items-center justify-center rounded-lg"
                                            >
                                                <Archive className="size-4" />
                                            </button>
                                        </div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>

                    {archivedCategories.length > 0 && (
                        <div className="grid gap-2 border-t pt-4">
                            <h3 className="text-primary text-sm font-medium">{t('spending.archived_categories')}</h3>
                            <ul className="flex min-w-0 flex-col gap-2">
                                {archivedCategories.map((c) => (
                                    <li key={c.id} className="flex min-w-0 items-center justify-between gap-3">
                                        <div className="flex min-w-0 items-center gap-3">
                                            <span className="flex size-11 shrink-0 items-center justify-center rounded-lg text-white" style={{ background: c.color }}>
                                                <CategoryIcon icon={c.icon} className="size-4" />
                                            </span>
                                            <div className="min-w-0">
                                                <div className="text-primary truncate text-sm font-medium">{c.name}</div>
                                                <div className="text-muted-foreground text-xs">{t('spending.archived')}</div>
                                            </div>
                                        </div>
                                        {canManage && (
                                            <Button type="button" variant="outline" className="min-h-11 shrink-0" onClick={() => restoreCategory(c)}>
                                                <RotateCcw className="size-4" /> {t('spending.restore_category')}
                                            </Button>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    {canManage && (
                        <Button type="button" variant="outline" className="min-h-11 w-full" onClick={() => setCreating(true)}>
                            <Plus className="size-4" /> {t('spending.add_category')}
                        </Button>
                    )}
                    {canManage && (
                        <CategoryCreateDialog
                            open={creating || editing !== null}
                            editing={editing}
                            onOpenChange={(open) => {
                                if (open) return;
                                setCreating(false);
                                setEditing(null);
                            }}
                            onCreated={() => {
                                setCreating(false);
                                setEditing(null);
                            }}
                            reloadOnly={['categories']}
                        />
                    )}
                </div>

                {/* Bulk AI re-categorisation: admins only, and only when a TypeSafe key is configured. */}
                {canManage && aiCategorize && <AiSort total={categories.find((c) => c.key === 'other')?.inUse ?? 0} />}
            </div>
        </AppLayout>
    );
}
