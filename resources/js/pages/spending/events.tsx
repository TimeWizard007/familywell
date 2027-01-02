import { useAddActions } from '@/lib/add-action';
import { openNewOnArrival } from '@/lib/create-intent';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    Archive,
    Banknote,
    Camera,
    ChartLine,
    ChevronDown,
    ChevronRight,
    ListPlus,
    Loader2,
    Plus,
    RotateCcw,
    Settings,
    Store,
    Tag,
    User,
    Wallet,
} from 'lucide-react';
import { FormEventHandler, useEffect, useRef, useState } from 'react';

import { useCategorySuggest } from '@/hooks/use-category-suggest';
import { useOptimistic } from '@/hooks/use-optimistic';
import { compressImage, makeThumbnail } from '@/lib/compress-image';

import { CategoryIcon } from '@/components/category-icon';
import { StoreMark } from '@/components/shopping/store-mark';
import { DuplicateWarning } from '@/components/duplicate-warning';
import { IconPicker } from '@/components/icon-picker';
import InputError from '@/components/input-error';
import { LucideIcon } from '@/components/lucide-icon';
import { MemberAvatar } from '@/components/member-avatar';
import { Picker } from '@/components/picker';
import { ShopMonthHint, type ShopTotals } from '@/components/shop-month-hint';
import { ToggleRow } from '@/components/toggle-row';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ResponsiveModal } from '@/components/ui/responsive-modal';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { CategoryCreateDialog } from '@/components/spending/category-create-dialog';
import { catColor, catIconName, catLabel, categoryChoices, categoryMap, defaultCategoryKey, type CategoryDef } from '@/lib/categories';
import { xsrf } from '@/lib/save';
import { defaultSpendingUi, orderCategoryGroups, type SpendingUi } from '@/lib/spending-view';
import { groupByDateBucket, localToday } from '@/lib/date-groups';
import { useLocale, useT } from '@/lib/i18n';
import { currencyOptions, money } from '@/lib/money';
import { save } from '@/lib/save';
import { type BreadcrumbItem } from '@/types';

type Member = { id: number; name: string };
type Event = {
    id: number;
    name: string;
    currency: string; // display currency of the card total
    baseCurrency: string; // what a new spend is frozen into; pre-selected in the quick-add form
    total: number;
    archived: boolean;
    icon: string | null;
    canEdit: boolean;
    countInMonthly: boolean; // the quick-add's monthly toggle defaults to the picked list's setting
    members: Member[];
};
// One row of the Expenses feed. `amount` is in the spend's own currency; `converted` in the feed currency.
type Expense = {
    id: number;
    amount: number;
    currency: string;
    converted: number;
    category: string;
    note: string | null;
    payer: string | null;
    date: string;
    list: string;
    list_id: number;
    store: string | null;
    shoppingList?: string | null;
    inMonthly: boolean; // false => kept out of the monthly figures (row shows a "not in monthly" marker)
};

// The family's day (FamilyClock). It used to be the UTC day: just after midnight in Romania, that's still yesterday.
const today = () => localToday();
// Select the whole value when the amount input gains focus, so a tap-and-type overwrites it.
const selectAllOnFocus = (e: React.FocusEvent<HTMLInputElement>) => e.target.select();

function Avatars({ members }: { members: Member[] }) {
    return (
        <div className="flex -space-x-2">
            {members.slice(0, 4).map((m) => (
                <MemberAvatar key={m.id} userId={m.id} name={m.name} ring className="size-7 text-xs" />
            ))}
            {members.length > 4 && <span className="text-muted-foreground ml-3 self-center text-xs">+{members.length - 4}</span>}
        </div>
    );
}

function ExpenseRow({
    e,
    catMap,
    currency,
    t,
    shortDate,
    shopLogos,
}: {
    e: Expense;
    catMap: ReturnType<typeof categoryMap>;
    currency: string;
    t: ReturnType<typeof useT>;
    shortDate: (d: string) => string;
    shopLogos: Record<string, string | null>;
}) {
    return (
        <li>
            <Link
                href={route('spending.show', e.list_id)}
                className="hover:bg-surface active:bg-surface -mx-2 flex items-center justify-between gap-3 rounded-lg px-2 py-2.5 transition-colors"
            >
                <div className="flex min-w-0 items-center gap-2.5">
                    <CategoryIcon icon={catIconName(catMap, e.category)} className="size-4 shrink-0" style={{ color: catColor(catMap, e.category) }} />
                    <div className="min-w-0">
                        <div className="text-primary truncate text-sm">{e.note || catLabel(t, catMap, e.category)}</div>
                        <div className="text-muted-foreground truncate text-xs">
                            {catLabel(t, catMap, e.category)} · {t('spending.spending_list')}: {e.list} · {shortDate(e.date)}
                            {e.store ? (
                                <>
                                    {' · '}
                                    <span className="inline-flex items-center gap-1 align-middle">
                                        <StoreMark store={e.store} logos={shopLogos} />
                                        {e.store}
                                    </span>
                                </>
                            ) : null}
                            {e.shoppingList ? <> · {t('spending.shopping_list_linked', { name: e.shoppingList })}</> : null}
                            {e.payer && <> · {e.payer.split(' ')[0]}</>}
                        </div>
                    </div>
                </div>
                <div className="shrink-0 text-right">
                    <div className="text-primary font-mono text-sm font-semibold tabular-nums">{money(e.amount, e.currency)}</div>
                    {e.currency !== currency && <div className="text-muted-foreground font-mono text-xs tabular-nums">{money(e.converted, currency)}</div>}
                    {!e.inMonthly && (
                        <div className="text-muted-foreground text-[10px] font-medium tracking-wide uppercase">{t('spending.not_in_monthly')}</div>
                    )}
                </div>
            </Link>
        </li>
    );
}

export default function Events({
    events,
    currencies,
    defaultCurrency,
    thisMonth,
    monthGroups = [],
    expenses,
    feedCap,
    categories,
    spendingUi = defaultSpendingUi,
    canManageCategories = false,
    members,
    shops,
    shopLogos = {},
    shoppingLists = [],
    shoppingShops = [],
    shopTotals,
    scanEnabled = false,
    aiCategorize = false,
}: {
    events: Event[];
    currencies: string[];
    scanEnabled?: boolean; // Gemini key present => "Scan receipt" shows in the quick-add sheet
    aiCategorize?: boolean; // TypeSafe key present => the note suggests a category as you type
    defaultCurrency: string; // family default, else the server's fallback (EUR)
    // Month-to-date total across every visible list, already rolled up server-side into one currency.
    thisMonth: { total: number; currency: string };
    monthGroups?: { key: string; amount: number; count: number }[];
    expenses: Expense[];
    feedCap: number;
    categories: CategoryDef[];
    spendingUi?: SpendingUi;
    canManageCategories?: boolean;
    members: Member[]; // whole family: payer options when no list is picked (the "Others" list takes everyone)
    shops: string[]; // shop picker suggestions (names used on spends + Shopping-module shops)
    shopLogos?: Record<string, string | null>;
    shoppingLists?: { id: number; name: string }[];
    shoppingShops?: { id: number; name: string }[];
    shopTotals: ShopTotals; // month-to-date per shop for the hint under the shop picker
}) {
    const t = useT();
    const locale = useLocale();
    const authId = usePage<{ auth: { user: { id: number } } }>().props.auth.user.id;
    // Month name in the viewer's locale ("September" / "Septembrie"); the server only sends the total.
    const monthName = new Date().toLocaleDateString(locale, { month: 'long' });
    const shortDate = (d: string) => new Date(d + 'T00:00:00').toLocaleDateString(locale, { month: 'short', day: 'numeric' });
    // Expenses feed section headers: relative buckets (Today … Earlier this month) then one per month.
    // The feed arrives newest-first, so the groups come out already in display order.
    const viewerToday = localToday();
    const expenseGroups = groupByDateBucket(expenses, (e) => e.date, viewerToday);
    const bucketLabel = (key: string) => {
        if (key === 'today') return t('dashboard.today');
        if (key === 'yesterday') return t('spending.yesterday');
        if (key === 'this_week') return t('spending.earlier_this_week');
        if (key === 'last_week') return t('spending.last_week');
        if (key === 'this_month') return t('spending.earlier_this_month');
        // 'YYYY-MM': month name, with the year only when it is not the current one. Capitalised by hand
        // (ro month names are lowercase) rather than CSS capitalize, which would also title-case the
        // multi-word labels above.
        const label = new Date(key + '-01T00:00:00').toLocaleDateString(locale, {
            month: 'long',
            year: key.slice(0, 4) === viewerToday.slice(0, 4) ? undefined : 'numeric',
        });
        return label.charAt(0).toUpperCase() + label.slice(1);
    };
    const catMap = categoryMap(categories);
    const [ui, setUi] = useState(spendingUi);
    useEffect(() => setUi(spendingUi), [spendingUi]);
    const [openGroups, setOpenGroups] = useState<Record<string, boolean>>({});
    const [groupPages, setGroupPages] = useState<Record<string, { items: Expense[]; next: string | null }>>({});
    const categoryGroups = orderCategoryGroups(
        monthGroups.map((group) => ({ ...group, total: group.amount, label: catLabel(t, catMap, group.key) })),
        ui.categoryOrder,
        locale,
    );
    const loadGroup = async (key: string, cursor: string | null) => {
        const params = new URLSearchParams({ category: key });
        if (cursor) params.set('cursor', cursor);
        const res = await fetch(`${route('spending.month.expenses')}?${params}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() },
        });
        if (!res.ok) return;
        const body = (await res.json()) as { expenses: Expense[]; next: string | null };
        setGroupPages((current) => {
            const previous = current[key]?.items ?? [];
            const ids = new Set(previous.map((item) => item.id));
            return {
                ...current,
                [key]: { items: [...previous, ...body.expenses.filter((item) => !ids.has(item.id))], next: body.next },
            };
        });
    };
    const saveUi = (patch: { display?: SpendingUi['display']; category_order?: SpendingUi['categoryOrder'] }, next: SpendingUi) => {
        setUi(next);
        router.patch(route('spending.appearance.update'), patch, { preserveScroll: true, preserveState: true, only: ['spendingUi'] });
    };
    const breadcrumbs: BreadcrumbItem[] = [{ title: t('nav.spending'), href: '/m/spending' }];

    // Expenses / Lists is a client-side tab (same pattern as Shopping's Lists / Shops): no navigation,
    // identical header + widget on both, instant switch. Expenses is the default — Spending is
    // expense-first; lists are the secondary way in.
    const [view, setView] = useState<'expenses' | 'lists'>('expenses');

    // The desktop header's add and ?new=1 from the global quick-add ADD AN EXPENSE. The mobile "+" offers both an
    // expense and a list, the current tab's first (the user, 2026-11-10), so on Lists it starts a list.
    const [adding, setAdding] = useState(openNewOnArrival);
    const [creating, setCreating] = useState(false);
    const addExpense = { label: 'create.spending', icon: Wallet, run: () => setAdding(true) };
    const addList = {
        label: 'create.spending_list',
        icon: ListPlus,
        run: () => {
            setView('lists'); // the new-list form lives on the Lists tab
            setCreating(true);
        },
    };
    useAddActions(view === 'lists' ? [addList, addExpense] : [addExpense, addList]);
    const amountRef = useRef<HTMLInputElement>(null);

    // Lists the viewer may add spends to; the picker offers these plus the "Others" default (value '').
    const editable = events.filter((ev) => ev.canEdit && !ev.archived);
    // Catch-all defaults on both axes ("Other" category + "Others" list) so an expense can be added fast
    // without picking anything.
    const defaultCategory = defaultCategoryKey(categories);
    // Category picker rows: the coloured category icon wrapped as a Picker-compatible component.
    // ponytail: rebuilt per render (useT() returns a fresh closure, so memoising is moot) — the wrappers
    // change identity and React remounts the ~8 tiny SVGs while the drawer is open; not measurable.
    const [newCategory, setNewCategory] = useState(false);
    const [categoryOpen, setCategoryOpen] = useState(false);
    const newCategoryButton = useRef<HTMLButtonElement>(null);
    // ponytail: quick-add covers amount/currency/category/list/payer/date/note. Split, receipts, payment
    // source and guests stay on the list page (tap the row to edit) — add here only if people ask.
    const spend = useForm({
        event_id: '' as string, // '' => the family's "Others" list (resolved server-side)
        amount: '',
        currency: defaultCurrency,
        category: defaultCategory,
        payer_key: 'u' + authId,
        spent_at: today(),
        note: '',
        store: '', // shop / merchant name ('' = none)
        shopping_list_id: '' as string,
        shopping_shop_id: '' as string,
        receipts: [] as File[], // the scanned photo, kept as the spend's receipt
        receipts_thumb: [] as File[],
        add_anyway: false, // set on "Add anyway" after the server's soft duplicate warning (errors.add_anyway)
        // Toggle state, always sent; the server stores null (= follow the list) when it matches the list.
        // No list picked = the "Others" list, which counts in monthly spending.
        count_in_monthly: true,
    });
    const categoryOptions = categoryChoices(categories, t, locale, spend.data.category).map((c) => ({
        value: c.key,
        label: catLabel(t, catMap, c.key) + (c.archived ? ` (${t('spending.archived')})` : ''),
        icon: ({ className }: { className?: string }) => <CategoryIcon icon={c.icon} className={className} style={{ color: c.color }} />,
    }));
    const chosen = editable.find((ev) => String(ev.id) === spend.data.event_id);

    // Scan a receipt from inside the sheet: the endpoint reads the photo into amount/currency/date/
    // category/note, we fill the open form (list + payer untouched) and keep the photo attached, so the
    // user just reviews and taps Save. Same flow as the list page's "Scan receipt".
    const scanInputRef = useRef<HTMLInputElement>(null);
    const [scanning, setScanning] = useState(false);
    const [scanError, setScanError] = useState<string | null>(null);
    const handleScanFile = async (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        e.target.value = ''; // let the same photo be picked again after an error
        if (!file) return;
        setScanError(null);
        setScanning(true);
        try {
            const photo = await compressImage(file, 800_000);
            const photoThumb = await makeThumbnail(file, 640);
            const body = new FormData();
            body.append('photo', photo);
            const xsrf = decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
            // Relative URL: same-origin fetch must target the origin the user is on so the session cookie is sent.
            const res = await fetch(route('spending.scan', undefined, false), {
                method: 'POST',
                headers: { 'X-XSRF-TOKEN': xsrf, Accept: 'application/json' },
                body,
                credentials: 'same-origin',
            });
            const data = await res.json();
            if (!res.ok) throw new Error(data.message || t('spending.scan_error_default'));
            spend.setData((d) => ({
                ...d,
                amount: data.amount != null ? String(data.amount) : d.amount,
                currency: data.currency ?? d.currency,
                category: data.category ?? d.category,
                note: data.note ?? d.note,
                store: data.store ?? d.store, // merchant read off the receipt header
                spent_at: data.date ?? d.spent_at,
                receipts: [photo],
                receipts_thumb: photoThumb ? [photoThumb] : [],
            }));
        } catch (err) {
            setScanError(err instanceof Error ? err.message : t('spending.scan_error_default'));
        } finally {
            setScanning(false);
        }
    };
    // Payer options follow the chosen list's roster; with no list, the "Others" list has everyone.
    const payers = chosen ? chosen.members : members;
    const pickList = (id: string) => {
        const ev = editable.find((e) => String(e.id) === id);
        spend.setData((d) => ({
            ...d,
            event_id: id,
            // A list's spends are frozen into its base currency, so pre-select that; back to the family default otherwise.
            currency: ev ? ev.baseCurrency : defaultCurrency,
            // Keep the payer if still on the roster, else fall back to the viewer.
            payer_key: (ev ? ev.members : members).some((m) => 'u' + m.id === d.payer_key) ? d.payer_key : 'u' + authId,
            // Follow the picked list's "count in monthly spending" (a project list starts off).
            count_in_monthly: ev ? ev.countInMonthly : true,
        }));
    };
    // Type-ahead category from the note (see useCategorySuggest). Active while the sheet is open.
    const suggest = useCategorySuggest({
        enabled: aiCategorize && adding,
        note: spend.data.note,
        amount: spend.data.amount,
        currency: spend.data.currency,
        eventId: spend.data.event_id || null,
        category: spend.data.category,
        defaultKey: defaultCategory,
        setCategory: (key) => spend.setData('category', key),
    });

    const closeAdd = () => {
        spend.reset();
        spend.clearErrors(); // else a duplicate warning would greet the next open
        setScanError(null);
        setAdding(false);
    };
    // addAnyway: the user confirmed the server's soft duplicate warning, so the re-post skips the check.
    const submitQuick = (addAnyway = false) => {
        spend.transform((d) => ({
            ...d,
            event_id: d.event_id || null,
            shopping_list_id: d.shopping_list_id || null,
            shopping_shop_id: d.shopping_shop_id || null,
            add_anyway: addAnyway,
        }));
        spend.post(route('spending.spends.quick'), { preserveScroll: true, onSuccess: closeAdd });
    };
    const submitSpend: FormEventHandler = (e) => {
        e.preventDefault();
        submitQuick();
    };

    // Pre-select the family's default currency; fall back to the first supported one when unset.
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '',
        currency: defaultCurrency,
        icon: null as string | null, // optional lucide key; null keeps the default Wallet icon
    });

    const archivedOpt = useOptimistic<boolean>();
    const isArchived = (ev: Event) => archivedOpt.get(ev.id, ev.archived);
    const active = events.filter((ev) => !isArchived(ev));
    const archived = events.filter((ev) => isArchived(ev));

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('spending.events.store'), { onSuccess: () => reset() });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('nav.spending')} />
            <div className="mx-auto flex w-full max-w-2xl flex-col gap-4 p-4">
                <div className="flex items-center justify-between">
                    <div>
                        <h1 className="font-heading text-primary text-2xl">{t('nav.spending')}</h1>
                        <p className="text-muted-foreground text-sm">{t('dashboard.spending_sub')}</p>
                    </div>
                    <div className="flex items-center gap-2">
                        {/* Analytics: global totals/trends across all lists (top-right, where the request put it). */}
                        <Button asChild variant="outline" size="icon" title={t('spending.analytics')} aria-label={t('spending.analytics')}>
                            <Link href={route('spending.analytics')}>
                                <ChartLine className="size-4" />
                            </Link>
                        </Button>
                        {/* Module settings: default currency + expense categories. Directly right of Analytics. */}
                        <Button asChild variant="outline" size="icon" title={t('spending.settings')} aria-label={t('spending.settings')}>
                            <Link href={route('spending.settings')}>
                                <Settings className="size-4" />
                            </Link>
                        </Button>
                        {/* Hidden on mobile: the nav's context-aware "+" adds an expense there. Desktop has no nav "+". */}
                        <Button className="hidden md:inline-flex" onClick={() => setAdding(true)}>
                            <Plus className="size-4" /> {t('spending.add_expense')}
                        </Button>
                    </div>
                </div>

                {/* This-month widget: total spent month-to-date across all visible lists. Tapping opens
                    Analytics pre-filtered to the same period (period=mtd), where the same number is broken
                    down by category/day. Mirrors the analytics "Total spent" card so the two read alike. */}
                <Link
                    href={route('spending.analytics', { period: 'mtd' })}
                    prefetch
                    className="bg-surface-card hover:border-accent flex items-center justify-between rounded-xl border p-4 transition-colors"
                >
                    <div className="flex flex-col gap-0.5">
                        <span className="font-heading text-primary text-lg capitalize">{monthName}</span>
                        <span className="text-primary font-mono text-2xl font-semibold tabular-nums">
                            {money(thisMonth.total, thisMonth.currency)}
                        </span>
                        <span className="text-muted-foreground text-xs">
                            {t('spending.total_spent')} · {t('spending.analytics')}
                        </span>
                    </div>
                    <ChevronRight className="text-muted-foreground size-5 shrink-0" />
                </Link>

                {/* Client-side Expenses / Lists tab — no page load, same bar in both. */}
                <div className="border-border bg-surface flex rounded-full border p-1">
                    {(['expenses', 'lists'] as const).map((v) => (
                        <button
                            key={v}
                            type="button"
                            onClick={() => setView(v)}
                            className={`flex-1 rounded-full px-4 py-1.5 text-sm font-medium capitalize transition-colors ${
                                view === v ? 'bg-accent-strong text-accent-strong-foreground' : 'text-primary'
                            }`}
                        >
                            {t(v === 'expenses' ? 'spending.tab_expenses' : 'spending.tab_lists')}
                        </button>
                    ))}
                </div>

                {/* Quick-add expense: bottom drawer on mobile, centered overlay on desktop. Closing cancels. */}
                <ResponsiveModal
                    open={adding}
                    onOpenChange={(o) => !o && closeAdd()}
                    title={t('spending.new_spend')}
                    autoFocusRef={amountRef}
                    footer={
                        <div className="flex flex-col gap-2">
                            {/* Camera above Save: shoot or pick a receipt and the fields above fill themselves. No
                                `capture` attribute on purpose (see the list page): iOS then offers Photos too. */}
                            {scanEnabled && (
                                <>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => scanInputRef.current?.click()}
                                        disabled={scanning}
                                        className="w-full"
                                    >
                                        {scanning ? (
                                            <>
                                                <Loader2 className="size-4 animate-spin" /> {t('spending.reading_receipt')}
                                            </>
                                        ) : (
                                            <>
                                                <Camera className="size-4" />{' '}
                                                {t(spend.data.receipts.length ? 'spending.rescan_receipt' : 'spending.scan_receipt')}
                                            </>
                                        )}
                                    </Button>
                                    <input ref={scanInputRef} type="file" accept="image/*" hidden onChange={handleScanFile} />
                                    {scanError && <p className="text-destructive text-center text-sm">{scanError}</p>}
                                </>
                            )}
                            {/* Soft duplicate warning from the server: Add anyway re-posts with add_anyway. */}
                            {spend.errors.add_anyway && (
                                <DuplicateWarning message={spend.errors.add_anyway}>
                                    <Button type="button" size="sm" disabled={spend.processing} onClick={() => submitQuick(true)}>
                                        {t('spending.add_anyway')}
                                    </Button>
                                    <Button type="button" size="sm" variant="ghost" onClick={closeAdd}>
                                        {t('common.cancel')}
                                    </Button>
                                </DuplicateWarning>
                            )}
                            <Button type="submit" form="quick-spend" disabled={spend.processing || !spend.data.amount} className="w-full">
                                {t('common.save')}
                            </Button>
                        </div>
                    }
                >
                    {/* The <form> holds no fields directly (inputs join via form="quick-spend"; the dropdowns
                        stay outside) so the Pickers' search boxes don't break iOS's prev/next keys. */}
                    <form id="quick-spend" onSubmit={submitSpend} className="hidden" />
                    <div className="flex flex-col gap-3">
                        <div className="grid grid-cols-[minmax(0,1fr)_auto] items-start gap-3">
                            <div className="grid gap-2">
                                <Label htmlFor="quick-amount">{t('spending.amount')}</Label>
                                {/* type=text + inputMode=decimal for the real iOS decimal pad; commas normalised to dots. */}
                                <Input
                                    id="quick-amount"
                                    form="quick-spend"
                                    ref={amountRef}
                                    type="text"
                                    inputMode="decimal"
                                    onFocus={selectAllOnFocus}
                                    value={spend.data.amount}
                                    onChange={(e) => spend.setData('amount', e.target.value.replace(/,/g, '.').replace(/[^\d.]/g, ''))}
                                    placeholder="0.00"
                                />
                                <InputError message={spend.errors.amount} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="quick-currency">{t('spending.currency')}</Label>
                                <div className="w-[120px]">
                                    <Picker
                                        id="quick-currency"
                                        fallbackIcon={Banknote}
                                        options={currencyOptions(currencies, locale)}
                                        selected={[spend.data.currency]}
                                        onChange={([c]) => c && spend.setData('currency', c)}
                                    />
                                </div>
                            </div>
                        </div>
                        {/* Note right under the amount: with AI on, typing it fills the category below. */}
                        <div className="grid gap-2">
                            <Label htmlFor="quick-note">{t('spending.note')}</Label>
                            <Textarea
                                id="quick-note"
                                form="quick-spend"
                                rows={2}
                                value={spend.data.note}
                                onChange={(e) => spend.setData('note', e.target.value)}
                                placeholder={t('spending.note_placeholder')}
                            />
                            <InputError message={spend.errors.note} />
                        </div>
                        <div className="grid gap-2">
                            <Label>{t('spending.category')}</Label>
                            {/* Searchable like the list picker below: type to filter the (possibly long) category list. */}
                            <Picker
                                searchable
                                fallbackIcon={Tag}
                                open={categoryOpen}
                                onOpenChange={setCategoryOpen}
                                options={categoryOptions}
                                selected={[spend.data.category]}
                                onChange={(next) => {
                                    suggest.onManualPick();
                                    spend.setData('category', next[0] ?? defaultCategory);
                                }}
                            />
                            <InputError message={spend.errors.category} />
                            {canManageCategories && (
                                <Button ref={newCategoryButton} type="button" variant="outline" className="min-h-11 w-full" onClick={() => setNewCategory(true)}>
                                    {t('spending.new_category')}
                                </Button>
                            )}
                            <CategoryCreateDialog
                                open={newCategory}
                                onOpenChange={setNewCategory}
                                returnFocus={newCategoryButton}
                                reloadOnly={['categories']}
                                onCreated={(key) => {
                                    spend.setData('category', key);
                                    setCategoryOpen(false);
                                }}
                            />
                        </div>
                        {/* Shop: searchable single-select over names already used (Spending + Shopping modules), with
                            "Add …" for a new one. '__none' stands in for '' because the Picker treats an empty
                            selection as "nothing picked" and single mode has no clear control. */}
                        <div className="grid gap-2">
                            <Label>{t('spending.shop_optional')}</Label>
                            <Picker
                                searchable
                                fallbackIcon={Store}
                                options={[
                                    { value: '__none', label: t('spending.no_shop') },
                                    // A scanned/typed name not in the suggestions still needs an option so it shows selected.
                                    ...(spend.data.store && !shops.includes(spend.data.store)
                                        ? [{ value: spend.data.store, label: spend.data.store }]
                                        : []),
                                    ...shops.map((name) => ({ value: name, label: name })),
                                ]}
                                selected={[spend.data.store || '__none']}
                                onChange={(next) => {
                                    const store = next[0] === '__none' ? '' : (next[0] ?? '');
                                    const shop = shoppingShops.find((item) => item.name === store);
                                    spend.setData({ ...spend.data, store, shopping_shop_id: shop ? String(shop.id) : '' });
                                }}
                                onCreate={(name) => spend.setData({ ...spend.data, store: name, shopping_shop_id: '' })}
                            />
                            <ShopMonthHint shop={spend.data.store} shopTotals={shopTotals} />
                        </div>
                        {shoppingLists.length > 0 && (
                            <div className="grid gap-2">
                                <Label>{t('spending.shopping_list_optional')}</Label>
                                <Picker
                                    searchable
                                    options={[
                                        { value: '__none', label: t('spending.no_shopping_list') },
                                        ...shoppingLists.map((list) => ({ value: String(list.id), label: list.name })),
                                    ]}
                                    selected={[spend.data.shopping_list_id || '__none']}
                                    onChange={(next) => spend.setData('shopping_list_id', next[0] === '__none' ? '' : (next[0] ?? ''))}
                                />
                            </div>
                        )}
                        {/* Which Spending list the expense goes to. Optional: no pick => the family's "Others" list. */}
                        <div className="grid gap-2">
                            <Label>{t('spending.spending_list')}</Label>
                            {/* Searchable (families end up with dozens of lists): type to filter. '__others' stands in
                                for the '' default because the Picker treats an empty selection as "nothing picked".
                                ponytail: no create-on-the-fly — events.store redirects to the new list's page, which
                                would drop the half-filled drawer; add when a JSON create endpoint exists. */}
                            <Picker
                                searchable
                                fallbackIcon={Wallet}
                                options={[
                                    { value: '__others', label: t('spending.others_list_hint') },
                                    ...editable.map((ev) => ({ value: String(ev.id), label: ev.name })),
                                ]}
                                selected={[spend.data.event_id || '__others']}
                                onChange={(next) => pickList(next[0] === '__others' ? '' : (next[0] ?? ''))}
                            />
                            <InputError message={spend.errors.event_id} />
                        </div>
                        <div className="grid grid-cols-2 items-start gap-3">
                            <div className="grid gap-2">
                                <Label htmlFor="quick-payer">{t('spending.paid_by_label')}</Label>
                                <Picker
                                    id="quick-payer"
                                    fallbackIcon={User}
                                    options={payers.map((m) => ({ value: 'u' + m.id, label: m.name }))}
                                    selected={[spend.data.payer_key]}
                                    onChange={([k]) => k && spend.setData('payer_key', k)}
                                />
                                <InputError message={spend.errors.payer_key} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="quick-date">{t('spending.date')}</Label>
                                <Input
                                    id="quick-date"
                                    form="quick-spend"
                                    type="date"
                                    value={spend.data.spent_at}
                                    onChange={(e) => spend.setData('spent_at', e.target.value)}
                                />
                                <InputError message={spend.errors.spent_at} />
                            </div>
                        </div>
                        <ToggleRow
                            label={t('spending.count_in_monthly')}
                            hint={t('spending.count_in_monthly_hint')}
                            on={spend.data.count_in_monthly}
                            onToggle={() => spend.setData('count_in_monthly', !spend.data.count_in_monthly)}
                        />
                    </div>
                </ResponsiveModal>

                {/* EXPENSES — flat feed of every spend across the visible lists, newest first. Rows follow the
                    analytics drill-down style; tapping one opens its list (where it can be edited). */}
                {view === 'expenses' && (
                    <div className="flex flex-col gap-3">
                        <div className="flex flex-wrap items-center gap-2">
                            <div className="bg-surface-card flex rounded-lg border p-1" role="group" aria-label={t('spending.view_label')}>
                                {(['chronological', 'category'] as const).map((mode) => (
                                    <button
                                        key={mode}
                                        type="button"
                                        aria-pressed={ui.display === mode}
                                        className={`min-h-11 rounded-md px-3 text-sm ${ui.display === mode ? 'bg-primary text-primary-foreground' : 'text-muted-foreground'}`}
                                        onClick={() => saveUi({ display: mode }, { ...ui, display: mode })}
                                    >
                                        {t(mode === 'chronological' ? 'spending.view_chronological' : 'spending.view_by_category')}
                                    </button>
                                ))}
                            </div>
                            {ui.display === 'category' && (
                                <div className="bg-surface-card flex rounded-lg border p-1" role="group" aria-label={t('spending.order_label')}>
                                    {(['name', 'amount'] as const).map((order) => (
                                        <button
                                            key={order}
                                            type="button"
                                            aria-pressed={ui.categoryOrder === order}
                                            className={`min-h-11 rounded-md px-3 text-sm ${ui.categoryOrder === order ? 'bg-primary text-primary-foreground' : 'text-muted-foreground'}`}
                                            onClick={() => saveUi({ category_order: order }, { ...ui, categoryOrder: order })}
                                        >
                                            {t(order === 'name' ? 'spending.order_name' : 'spending.order_amount')}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                        {ui.display === 'chronological' && expenses.length === 0 ? (
                            <div className="text-muted-foreground flex flex-col items-center gap-2 rounded-xl border border-dashed p-10 text-center">
                                <Wallet className="size-6" />
                                <p className="text-sm">{t('spending.no_expenses_empty')}</p>
                            </div>
                        ) : ui.display === 'category' && categoryGroups.length === 0 ? (
                            <div className="text-muted-foreground flex flex-col items-center gap-2 rounded-xl border border-dashed p-10 text-center">
                                <Wallet className="size-6" />
                                <p className="text-sm">{t('spending.category_empty')}</p>
                            </div>
                        ) : ui.display === 'chronological' ? (
                            <div className="flex flex-col gap-4">
                                {expenseGroups.map((group) => (
                                    <section key={group.key} className="flex flex-col gap-2">
                                        <h3 className="text-text-secondary px-1 text-sm font-medium">{bucketLabel(group.key)}</h3>
                                        <div className="bg-surface-card flex flex-col rounded-xl border px-4 py-1">
                                            <ul className="flex flex-col divide-y">
                                                {group.items.map((e) => (
                                                    <ExpenseRow key={e.id} e={e} catMap={catMap} currency={thisMonth.currency} t={t} shortDate={shortDate} shopLogos={shopLogos} />
                                                ))}
                                            </ul>
                                        </div>
                                    </section>
                                ))}
                            </div>
                        ) : (
                            <div className="flex flex-col gap-2">
                                {categoryGroups.map((group) => {
                                    const open = openGroups[group.key] ?? false;
                                    const page = groupPages[group.key];
                                    return (
                                        <section key={group.key} className="bg-surface-card rounded-xl border">
                                            <button
                                                type="button"
                                                aria-expanded={open}
                                                aria-label={t(open ? 'spending.collapse_category' : 'spending.expand_category', { name: group.label })}
                                                className="flex min-h-11 w-full items-center gap-3 px-3 py-2 text-left"
                                                onClick={() => {
                                                    setOpenGroups((current) => ({ ...current, [group.key]: !open }));
                                                    if (!open && !page) void loadGroup(group.key, null);
                                                }}
                                            >
                                                <CategoryIcon
                                                    icon={catIconName(catMap, group.key)}
                                                    className="size-4 shrink-0"
                                                    style={{ color: catColor(catMap, group.key) }}
                                                />
                                                <span className="text-primary min-w-0 flex-1 truncate text-sm font-medium">{group.label}</span>
                                                <span className="text-muted-foreground shrink-0 text-xs tabular-nums">
                                                    {group.count} {t(group.count === 1 ? 'spending.spend_one' : 'spending.spend_other')}
                                                </span>
                                                <span className="text-primary shrink-0 font-mono text-sm tabular-nums">{money(group.total, thisMonth.currency)}</span>
                                                <ChevronDown className={`size-4 shrink-0 transition-transform ${open ? 'rotate-180' : ''}`} />
                                            </button>
                                            {open && (
                                                <div className="border-t px-4 py-1">
                                                    <ul className="flex flex-col divide-y">
                                                        {(page?.items ?? []).map((e) => (
                                                            <ExpenseRow key={e.id} e={e} catMap={catMap} currency={thisMonth.currency} t={t} shortDate={shortDate} shopLogos={shopLogos} />
                                                        ))}
                                                    </ul>
                                                    {page?.next && (
                                                        <button type="button" className="min-h-11 w-full text-sm" onClick={() => void loadGroup(group.key, page.next)}>
                                                            {t('spending.show_more')}
                                                        </button>
                                                    )}
                                                </div>
                                            )}
                                        </section>
                                    );
                                })}
                            </div>
                        )}
                        {expenses.length >= feedCap && (
                            <p className="text-muted-foreground py-1 text-center text-xs">{t('spending.feed_capped', { count: feedCap })}</p>
                        )}
                    </div>
                )}

                {/* LISTS — the list cards (the former overview), with list creation living here now. */}
                {view === 'lists' && (
                    <>
                        {!creating && (
                            <Button variant="outline" className="self-start" onClick={() => setCreating(true)}>
                                <Plus className="size-4" /> {t('spending.new_list')}
                            </Button>
                        )}

                        {creating && (
                            <form onSubmit={submit} className="bg-surface-card flex flex-col gap-3 rounded-xl border p-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="name">{t('spending.event_name')}</Label>
                                    {/* Icon picker sits left of the name: pick a lucide icon for the list (defaults to Wallet). */}
                                    <div className="flex items-start gap-2">
                                        <IconPicker value={data.icon} onChange={(icon) => setData('icon', icon)} />
                                        <div className="flex-1">
                                            <Input
                                                id="name"
                                                autoFocus
                                                value={data.name}
                                                onChange={(e) => setData('name', e.target.value)}
                                                placeholder={t('spending.event_name_placeholder')}
                                            />
                                            <InputError message={errors.name} />
                                        </div>
                                    </div>
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="new-list-currency">{t('spending.home_currency')}</Label>
                                    <Picker
                                        id="new-list-currency"
                                        fallbackIcon={Banknote}
                                        options={currencies.map((c) => ({ value: c, label: c }))}
                                        selected={[data.currency]}
                                        onChange={([c]) => c && setData('currency', c)}
                                    />
                                </div>
                                <div className="flex gap-2">
                                    <Button type="submit" disabled={processing}>
                                        {t('spending.create_event')}
                                    </Button>
                                    <Button type="button" variant="ghost" onClick={() => setCreating(false)}>
                                        {t('common.cancel')}
                                    </Button>
                                </div>
                            </form>
                        )}

                        {active.length === 0 && !creating && (
                            <div className="text-muted-foreground flex flex-col items-center gap-2 rounded-xl border border-dashed p-10 text-center">
                                <Wallet className="size-6" />
                                <p className="text-sm">{t('spending.no_events_empty')}</p>
                            </div>
                        )}

                        <div className="flex flex-col gap-3">
                            {active.map((ev) => (
                                <Link
                                    key={ev.id}
                                    href={route('spending.show', ev.id)}
                                    prefetch
                                    className="bg-surface-card hover:border-accent flex items-center justify-between rounded-xl border p-4 text-left transition-colors"
                                >
                                    <div className="flex items-center gap-3">
                                        <span className="bg-accent-subtle text-primary flex size-10 items-center justify-center rounded-lg">
                                            <LucideIcon name={ev.icon} className="size-5" />
                                        </span>
                                        <div>
                                            <div className="text-primary font-medium">{ev.name}</div>
                                            <div className="text-muted-foreground font-mono text-sm tabular-nums">{money(ev.total, ev.currency)}</div>
                                        </div>
                                    </div>
                                    <Avatars members={ev.members} />
                                </Link>
                            ))}
                        </div>

                        {archived.length > 0 && (
                            <div className="mt-2 flex flex-col gap-2">
                                <h2 className="text-muted-foreground flex items-center gap-1.5 text-xs font-semibold tracking-widest uppercase">
                                    <Archive className="size-3.5" /> {t('spending.archived')}
                                </h2>
                                {archived.map((ev) => (
                                    <div key={ev.id} className="bg-surface flex items-center gap-3 rounded-xl border p-3 opacity-70">
                                        <span className="text-muted-foreground flex size-9 shrink-0 items-center justify-center rounded-lg border">
                                            <LucideIcon name={ev.icon} className="size-4.5" />
                                        </span>
                                        <Link href={route('spending.show', ev.id)} className="min-w-0 flex-1">
                                            <div className="text-primary truncate text-sm font-medium">{ev.name}</div>
                                            <div className="text-muted-foreground font-mono text-xs tabular-nums">{money(ev.total, ev.currency)}</div>
                                        </Link>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                archivedOpt.set(ev.id, false);
                                                void save('patch', route('spending.events.update', ev.id), { archived: false }).then(() =>
                                                    archivedOpt.clear(ev.id),
                                                );
                                            }}
                                            aria-label={t('spending.restore_event')}
                                            className="text-muted-foreground hover:text-primary flex size-8 items-center justify-center rounded-lg transition-colors"
                                        >
                                            <RotateCcw className="size-4" />
                                        </button>
                                    </div>
                                ))}
                            </div>
                        )}
                    </>
                )}
            </div>
        </AppLayout>
    );
}
