import { Head, Link, router } from '@inertiajs/react';
import { Calendar, ChevronLeft, Plus, Settings, ShoppingCart, Store, Trash2, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import { BulkChoice, BuyConfirm } from '@/components/shopping/buy-confirm';
import { DepartmentChips, type DepartmentOption } from '@/components/shopping/department-chips';
import { GroupSelect } from '@/components/shopping/group-select';
import { ItemCard, steppedQuantity } from '@/components/shopping/item-card';
import { QuantityEditor, type CustomUnit, type QuantityDraft } from '@/components/shopping/quantity-editor';
import { ShoppingExpensePrompt, useSpendingModuleOn } from '@/components/shopping/shopping-expense';
import { hasRedeemableWallet, ShoppingWalletBar, ShoppingWalletReview, useWalletModuleOn } from '@/components/shopping/shopping-wallet';
import { SelectionBar } from '@/components/shopping/selection-bar';
import { ShopLogo } from '@/components/shopping/shop-logo';
import { ViewBar } from '@/components/shopping/view-bar';
import { createPortal } from 'react-dom';

import { AisleEditor } from '@/components/aisle-editor';
import { DuplicateWarning } from '@/components/duplicate-warning';
import { Picker } from '@/components/picker';
import { ConfirmDialog } from '@/components/confirm-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ResponsiveModal } from '@/components/ui/responsive-modal';
import { compressImage, makeThumbnail } from '@/lib/compress-image';
import { useOptimistic } from '@/hooks/use-optimistic';
import AppLayout from '@/layouts/app-layout';
import { useAddAction } from '@/lib/add-action';
import { useLocale, useT } from '@/lib/i18n';
import { backClick } from '@/lib/nav-origin';
import { loadEcho } from '@/lib/realtime';
import { save } from '@/lib/save';
import { aisleIcon, composeQuantity, displayItemQuantity, unitSuffix } from '@/lib/shopping';
import { postBulkState } from '@/lib/shopping-bulk';
import { newClientKey, PendingAdds, saveTick, send, useQueuedBought } from '@/lib/shopping-outbox';
import { BULK_MAX, groupCheck, pruneSelection, setIds, toggleId, uniqueIds } from '@/lib/shopping-selection';
import { arrangeActive, comparePurchased, defaultShoppingUi, type ShoppingUi } from '@/lib/shopping-view';
import { type BreadcrumbItem } from '@/types';

type Aisle = { slug: string; name: string; icon: string };
type Item = {
    id: number;
    name: string;
    quantity: string | null;
    quantityMode: string | null;
    quantityAmount: string | null;
    quantityUnit: string | null;
    department: string;
    bought: boolean;
    boughtAt?: string | null;
    note: string | null;
    assignedTo?: number | null;
    dueDate: string | null;
    store: string | null;
    altStores: string[];
    listId: number;
    listName: string;
};
type Shop = { id: number; name: string; icon: string; color: string; logo?: string | null; automaticLogo?: string | null; hasCustomLogo?: boolean };
type ListRef = { id: number; name: string };
type Draft = {
    name: string;
    department: string;
    note: string;
    due_date: string;
    shops: string[];
    list_id: number | null;
    quantityChanged: boolean;
} & QuantityDraft;

export default function ShopDetail({
    shop: serverShop,
    aisles,
    items: serverItems,
    shops = [],
    lists = [],
    defaultListId = null,
    virtual = false,
    units = [],
    departments = [],
    members = [],
    shoppingUi = defaultShoppingUi,
    familyId = 0,
}: {
    shop: Shop;
    aisles: Aisle[];
    items: Item[];
    shops?: string[];
    lists?: ListRef[];
    defaultListId?: number | null;
    // The "No shop" bucket reuses this page in `virtual` mode: no real shop entity, so rename, aisle
    // editing and add-at-shop are hidden and items render as one flat list. The title is localised here.
    virtual?: boolean;
    units?: CustomUnit[];
    departments?: DepartmentOption[];
    members?: { id: number; name: string }[];
    shoppingUi?: ShoppingUi;
    familyId?: number;
}) {
    const t = useT();
    const locale = useLocale();
    const [ui, setUi] = useState(shoppingUi);
    useEffect(() => setUi(shoppingUi), [shoppingUi]);
    useEffect(() => {
        if (!familyId) return;
        const channel = `family.${familyId}`;
        let left = false;
        void loadEcho().then((echo) => {
            if (left || !echo) return;
            echo.private(channel).listen('.ShoppingChanged', () => router.reload());
        });
        return () => {
            left = true;
            window.Echo?.leave(channel);
        };
    }, [familyId]);
    const [createdUnits, setCreatedUnits] = useState<CustomUnit[]>([]);
    const allUnits = [...units, ...createdUnits.filter((c) => !units.some((u) => u.slug === c.slug))];
    // Optimistic rename: shadow the server shop with the pending name so the title/breadcrumb flip on
    // Enter, not after the round trip. Cleared on settle; the reloaded prop is then authoritative.
    const nameOpt = useOptimistic<string>();
    const shop: Shop = { ...serverShop, name: nameOpt.get(serverShop.id, serverShop.name) };
    // Optimistic removal: a deleted item disappears immediately, reappearing only if the delete fails.
    const removedOpt = useOptimistic<boolean>();
    const items = serverItems.filter((i) => !removedOpt.get(i.id, false));
    const shopTitle = virtual ? t('shopping.no_shop') : shop.name;
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('nav.shopping'), href: '/m/shopping' },
        { title: t('shopping.tab_shops'), href: '/m/shopping/shops' },
        { title: shopTitle, href: virtual ? '/m/shopping/shops/none' : `/m/shopping/shops/${shop.id}` },
    ];

    const boughtOpt = useOptimistic<boolean>();
    // A tick queued offline (lib/shopping-outbox) wins until it has synced.
    const queuedBought = useQueuedBought();
    const isBought = (i: Item) => queuedBought.get(i.id) ?? boughtOpt.get(i.id, i.bought);
    // Sends the new value, not the bare toggle, so a replayed tick sets instead of flipping again; with no
    // connection it waits in the outbox.
    const [pendingBuy, setPendingBuy] = useState<{ item: Item; bought: boolean } | null>(null);
    const buyOpener = useRef<HTMLElement | null>(null);
    const commitBuy = (item: Item, boughtValue: boolean) => {
        boughtOpt.set(item.id, boughtValue);
        void saveTick({
            kind: 'bought',
            key: newClientKey(),
            method: 'patch',
            url: route('shopping.items.update', item.id),
            data: { bought: boughtValue },
            itemId: item.id,
        }).then(() => boughtOpt.clear(item.id));
    };
    const [selecting, setSelecting] = useState(false);
    const [selected, setSelected] = useState<Set<number>>(new Set());
    const [bulkPending, setBulkPending] = useState(false);
    const [bulkError, setBulkError] = useState<string | null>(null);
    const [pendingBulk, setPendingBulk] = useState<{ bought: boolean; ids: number[] } | null>(null);
    const [pendingBulkChoice, setPendingBulkChoice] = useState(false);
    const requestBuy = (item: Item, boughtValue: boolean, event?: { currentTarget: EventTarget | null }) => {
        if (selecting) {
            setSelected((current) => toggleId(current, item.id));
            return;
        }
        buyOpener.current = event?.currentTarget instanceof HTMLElement ? event.currentTarget : null;
        const needsConfirm = boughtValue ? ui.confirmPurchase : ui.confirmRestore;
        if (!needsConfirm) commitBuy(item, boughtValue);
        else setPendingBuy({ item, bought: boughtValue });
    };
    useEffect(() => {
        if (pendingBuy && !serverItems.some((item) => item.id === pendingBuy.item.id)) {
            setPendingBuy(null);
        }
    }, [serverItems, pendingBuy]);
    useEffect(() => {
        const live = new Set(serverItems.map((item) => item.id));
        setSelected((current) => {
            const next = pruneSelection(current, live);
            return next.size === current.size ? current : next;
        });
    }, [serverItems]);
    useEffect(() => {
        if (pendingBulk === null) return;
        const still = pendingBulk.ids.filter((id) => serverItems.some((item) => item.id === id && item.bought === !pendingBulk.bought));
        if (still.length === 0) setPendingBulk(null);
        else if (still.length !== pendingBulk.ids.length) setPendingBulk({ bought: pendingBulk.bought, ids: still });
    }, [serverItems, pendingBulk]);
    const selectedActive = items.filter((item) => selected.has(item.id) && !isBought(item));
    const selectedBought = items.filter((item) => selected.has(item.id) && isBought(item));
    const qty = useOptimistic<Partial<Item>>();
    const displayItem = (item: Item): Item => ({ ...item, ...qty.get(item.id, {}) });
    const stepItem = (item: Item, delta: 1 | -1) => {
        const current = displayItem(item);
        const next = steppedQuantity(current, delta, allUnits);
        if (!next) return;
        qty.set(item.id, next);
        void save('patch', route('shopping.items.update', item.id), { quantity_step: delta }).then(() => qty.clear(item.id));
    };
    const patchUi = (patch: Partial<ShoppingUi>) => {
        setUi((current) => ({ ...current, ...patch }));
        void save('patch', route('shopping.appearance.update'), {
            ...(patch.display ? { display: patch.display } : {}),
            ...(patch.grouping ? { grouping: patch.grouping } : {}),
        });
    };

    // Item editor: null = closed, 0 = new item at this shop, >0 = editing that id.
    const [editingId, setEditingId] = useState<number | null>(null);
    const [picker, setPicker] = useState<string | null>(null);
    useEffect(() => setPicker(null), [editingId]);
    const emptyDraft = (): Draft => ({
        name: '',
        quantityMode: 'structured',
        quantity: '',
        amount: '1',
        unit: 'pcs',
        department: aisles[0]?.slug ?? 'other',
        note: '',
        due_date: '',
        shops: virtual ? [] : [shop.name],
        list_id: defaultListId,
        quantityChanged: false,
    });
    const [draft, setDraft] = useState<Draft>(emptyDraft);
    const skipAutosave = useRef(true);
    const openNew = () => {
        skipAutosave.current = true;
        setDraft(emptyDraft());
        setEditingId(0);
    };
    const openEdit = (i: Item) => {
        skipAutosave.current = true;
        const shopsSel = [...new Set([i.store, ...i.altStores].filter(Boolean) as string[])];
        setDraft({
            name: i.name,
            ...(i.quantityMode === 'structured'
                ? { quantityMode: 'structured' as const, quantity: i.quantity ?? '', amount: i.quantityAmount ?? '', unit: i.quantityUnit }
                : { quantityMode: 'text' as const, quantity: i.quantity ?? '', amount: '', unit: null }),
            department: i.department,
            note: i.note ?? '',
            due_date: i.dueDate ?? '',
            // On the "No shop" page there's no shop to pre-select; leave it empty so picking one moves
            // the item out of this bucket.
            shops: shopsSel.length ? shopsSel : virtual ? [] : [shop.name],
            list_id: i.listId,
            quantityChanged: false,
        });
        setEditingId(i.id);
    };
    useAddAction(openNew, { label: 'add.page_shopping_item', icon: ShoppingCart }); // the nav "+" adds an item at this shop

    const buildPayload = (d: Draft) => {
        const shopsUniq = [...new Set(d.shops)];
        const quantity =
            d.quantityMode === 'structured' && d.amount.trim()
                ? { quantity_mode: 'structured' as const, quantity_amount: d.amount, quantity_unit: d.unit }
                : { quantity_mode: 'text' as const, quantity: d.quantityMode === 'text' && d.quantity.trim() ? d.quantity : null };
        return {
            name: d.name.trim(),
            ...quantity,
            department: d.department,
            note: d.note || null,
            due_date: d.due_date || null,
            // Virtual bucket has no shop to default to: keep store null unless the user picks one.
            store: shopsUniq[0] ?? (virtual ? null : shop.name),
            alt_stores: shopsUniq.slice(1),
            quantity_changed: d.quantityChanged,
        };
    };
    const patchItem = (id: number) => void save('patch', route('shopping.items.update', id), buildPayload(draft));
    // `adding` guards a double-tap from creating duplicate items.
    const [adding, setAdding] = useState(false);
    // Soft duplicate warning from the server ("Milk is already on this list"), shown in the footer with
    // Add anyway / Cancel. Cleared when the name changes or the sheet closes.
    const [dupWarning, setDupWarning] = useState<string | null>(null);
    useEffect(() => setDupWarning(null), [draft.name, editingId]);
    const addItem = (addAnyway = false) => {
        if (!draft.name.trim() || adding) return;
        setAdding(true);
        const opts = {
            preserveScroll: true,
            onSuccess: () => setEditingId(null),
            onQueued: () => setEditingId(null),
            onError: (errors: Record<string, string>) => setDupWarning(errors.add_anyway ?? null),
            onFinish: () => setAdding(false),
        };
        const payload = { ...buildPayload(draft), add_anyway: addAnyway, client_key: newClientKey() };
        const add = (url: string, data: Record<string, unknown>) =>
            send({ kind: 'add', key: payload.client_key, method: 'post', url, data, page: window.location.pathname, name: payload.name }, opts);
        if (virtual) {
            // No shop to add "at": add straight to the chosen list (store stays whatever the picker set).
            if (!draft.list_id) return void setAdding(false);
            add(route('shopping.items.store', draft.list_id), payload);
        } else {
            add(route('shopping.shops.items.store', shop.id), { ...payload, list_id: draft.list_id });
        }
    };
    // Editing auto-saves (debounced); new items commit via the Add button.
    useEffect(() => {
        if (!editingId) return;
        if (skipAutosave.current) {
            skipAutosave.current = false;
            return;
        }
        if (!draft.name.trim()) return;
        if (draft.quantityMode === 'structured' && draft.amount.trim() && !composeQuantity(draft.amount, unitSuffix(draft.unit, allUnits))) return;
        const t = setTimeout(() => patchItem(editingId), 500);
        return () => clearTimeout(t);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [draft, editingId]);
    const deleteItem = () => {
        const id = editingId;
        if (!id) return;
        setEditingId(null);
        removedOpt.set(id, true);
        void save('delete', route('shopping.items.destroy', id)).then(() => removedOpt.clear(id));
    };
    const [settingsOpen, setSettingsOpen] = useState(false);
    const [aislesOpen, setAislesOpen] = useState(false);
    const [removeLogoOpen, setRemoveLogoOpen] = useState(false);
    const [logoBusy, setLogoBusy] = useState(false);
    const logoInput = useRef<HTMLInputElement>(null);
    const [name, setName] = useState(shop.name);
    // Focus (shopping) mode: full-screen run through this shop's items. Auto-opens when arriving via a
    // store header's ?focus=1 deep link.
    const [focus, setFocus] = useState(() => typeof window !== 'undefined' && new URLSearchParams(window.location.search).get('focus') === '1');
    const [walletReview, setWalletReview] = useState(false);
    const [expensePrompt, setExpensePrompt] = useState(false);
    const walletOn = useWalletModuleOn();
    const spendingOn = useSpendingModuleOn();
    const sessionScope = `shop-${shop.id}`;
    const shopWalletName = virtual ? null : shop.name;
    const shopListIds = [...new Set(serverItems.map((item) => item.listId))];
    const shopListId = shopListIds.length === 1 ? shopListIds[0] : null;
    const afterWallet = () => {
        if (spendingOn) {
            setExpensePrompt(true);
            return;
        }
        setFocus(false);
    };
    const finishShopping = async () => {
        if (walletOn && shopWalletName && (await hasRedeemableWallet(shopWalletName, shop.id, sessionScope))) {
            setWalletReview(true);
            return;
        }
        afterWallet();
    };
    const saveName = () => {
        const n = name.trim();
        if (!n || n === shop.name) return;
        nameOpt.set(shop.id, n);
        void save('patch', route('shopping.shops.update', shop.id), { name: n }).then(() => nameOpt.clear(shop.id));
    };
    const uploadLogo = async (file: File | undefined) => {
        if (!file) return;
        setLogoBusy(true);
        try {
            const photo = await compressImage(file, 1_200_000);
            const thumb = await makeThumbnail(file, 640);
            router.post(
                route('shopping.shops.logo.upload', shop.id),
                { photo, photo_thumb: thumb ?? undefined },
                { forceFormData: true, preserveScroll: true, onFinish: () => setLogoBusy(false) },
            );
        } catch {
            setLogoBusy(false);
        }
    };
    const removeLogo = () => {
        setLogoBusy(true);
        router.delete(route('shopping.shops.logo.delete', shop.id), {
            preserveScroll: true,
            onFinish: () => {
                setLogoBusy(false);
                setRemoveLogoOpen(false);
            },
        });
    };

    // Split into "to buy" (grouped by the shop's aisles, walk order) and a bought pile at the bottom.
    // Computed each render (not memoised) so an optimistic check moves the item immediately.
    const toBuy = items.filter((i) => !isBought(i));
    const done = [...items.filter((i) => isBought(i))].sort(comparePurchased);
    const bySlug = new Map(aisles.map((a) => [a.slug, a]));
    const otherSlug = bySlug.has('other') ? 'other' : aisles[aisles.length - 1]?.slug;
    // No shop = no aisles: render one headerless group. Otherwise group by the shop's aisles in walk order.
    const groups: { aisle: Aisle | null; items: Item[] }[] = virtual
        ? toBuy.length
            ? [{ aisle: null, items: toBuy }]
            : []
        : aisles
              .map((a) => ({
                  aisle: a as Aisle | null,
                  items: toBuy.filter((i) => (bySlug.has(i.department) ? i.department : otherSlug) === a.slug),
              }))
              .filter((g) => g.items.length > 0);
    const memberName = (id: number | null | undefined) => members.find((m) => m.id === id)?.name;
    const departmentLabel = (slug: string) => {
        const known = departments.find((d) => d.slug === slug);
        if (!known) return slug;
        const label = known.label || known.name;
        return known.archived ? `${label} (${t('shopping.archived')})` : label;
    };
    const primaryStore = (item: Item) => item.store || '';
    const sections = arrangeActive(
        toBuy.map((item) => ({ ...item, store: primaryStore(item) })),
        ui.grouping,
        'aisle',
        locale,
        { noShop: t('shopping.no_shop'), department: departmentLabel },
        () =>
            groups.map((group) => ({
                key: group.aisle?.slug ?? 'all',
                label: group.aisle?.name ?? '',
                icon: group.aisle?.icon,
                items: group.items.map((item) => ({ ...item, store: primaryStore(item) })),
            })),
    );
    const metaLine = (item: Item) =>
        [
            displayItemQuantity(item, allUnits, t),
            departmentLabel(item.department),
            [item.store, ...item.altStores].filter(Boolean).join(', '),
            memberName(item.assignedTo),
            item.note,
            item.listName,
        ]
            .filter(Boolean)
            .join(' · ');
    const card = (item: Item, boughtValue: boolean) => (
        <ItemCard
            key={item.id}
            item={displayItem(item)}
            display={ui.display}
            meta={metaLine(displayItem(item))}
            boughtLabel={boughtValue ? t('shopping.mark_bought') : t('shopping.mark_not_bought')}
            editLabel={t('shopping.edit_item')}
            decreaseLabel={t('shopping.decrease')}
            increaseLabel={t('shopping.increase')}
            onToggle={(event) => requestBuy(item, boughtValue, event)}
            onEdit={() => openEdit(item)}
            onStep={(delta) => stepItem(item, delta)}
            selecting={selecting}
            selected={selected.has(item.id)}
            selectLabel={t('shopping.select_items')}
            units={allUnits}
        />
    );
    const remaining = toBuy.length;
    const visibleIds = uniqueIds([...sections.flatMap((group) => group.items.map((item) => item.id)), ...done.map((item) => item.id)]);
    const exitSelection = () => {
        setSelecting(false);
        setSelected(new Set());
        setBulkError(null);
        setPendingBulk(null);
        setPendingBulkChoice(false);
    };
    const intendedBulkIds = (boughtValue: boolean, frozen?: number[]) => {
        const live = (boughtValue ? selectedActive : selectedBought).map((item) => item.id);
        const source = frozen ? frozen.filter((id) => live.includes(id)) : live;
        return uniqueIds(source);
    };
    const runBulk = async (boughtValue: boolean, frozen?: number[]) => {
        const ids = intendedBulkIds(boughtValue, frozen);
        if (ids.length === 0) {
            setPendingBulk(null);
            return;
        }
        if (ids.length > BULK_MAX) {
            setBulkError(t('shopping.bulk_limit', { count: BULK_MAX }));
            setPendingBulk(null);
            return;
        }
        setBulkPending(true);
        setBulkError(null);
        const result = await postBulkState(route('shopping.items.state'), ids, boughtValue);
        setBulkPending(false);
        setPendingBulk(null);
        if (!result.ok) {
            setSelected((current) =>
                pruneSelection(
                    current,
                    serverItems.map((item) => item.id),
                ),
            );
            setBulkError(result.message ?? t('shopping.bulk_failed'));
            return;
        }
        exitSelection();
    };
    const requestBulk = (boughtValue: boolean) => {
        const ids = intendedBulkIds(boughtValue);
        if (ids.length === 0) return;
        if (ids.length > BULK_MAX) {
            setBulkError(t('shopping.bulk_limit', { count: BULK_MAX }));
            return;
        }
        setPendingBulk({ bought: boughtValue, ids });
    };
    const confirmSelection = () => {
        if (selected.size === 0) return;
        if (selectedActive.length > 0 && selectedBought.length > 0) {
            setPendingBulkChoice(true);
            return;
        }
        requestBulk(selectedActive.length > 0);
    };
    const bulkConfirmDescription = (bought: boolean, ids: number[]) => {
        const counted = t(bought ? 'shopping.confirm_buy_selected_body' : 'shopping.confirm_restore_selected_body', { count: ids.length });
        const changing = items.filter((item) => ids.includes(item.id)).map((item) => item.name);
        const unchanged = items.filter((item) => selected.has(item.id) && !ids.includes(item.id)).map((item) => item.name);
        if (unchanged.length === 0) return counted;

        return `${counted} ${t(bought ? 'shopping.confirm_buy_selected_mixed' : 'shopping.confirm_restore_selected_mixed', {
            changing: changing.join(', '),
            unchanged: unchanged.join(', '),
        })}`;
    };

    const shopOptions = [...new Set([...shops, ...draft.shops].filter(Boolean))].map((s) => ({ value: s, label: s, icon: Store }));

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={shopTitle} />
            <div className={`mx-auto flex w-full max-w-2xl flex-col gap-4 p-4 ${selecting ? 'pb-24' : ''}`}>
                <div className="flex items-center gap-2">
                    <Link
                        href="/m/shopping/shops"
                        onClick={backClick}
                        aria-label={t('shopping.back_to_shops')}
                        className="text-muted-foreground hover:text-primary -ml-1 flex size-8 items-center justify-center"
                    >
                        <ChevronLeft className="size-5" />
                    </Link>
                    <ShopLogo name={shopTitle} logo={virtual ? null : shop.logo} fallbackLogo={virtual ? null : shop.automaticLogo} className="size-10 rounded-xl" />
                    <div className="min-w-0 flex-1">
                        <h1 className="font-heading text-primary truncate text-2xl">{shopTitle}</h1>
                        <p className="text-muted-foreground text-sm">{t('shopping.to_buy', { n: remaining })}</p>
                    </div>
                    {/* No shop entity to configure on the virtual bucket. */}
                    {!virtual && (
                        <button
                            type="button"
                            onClick={() => setSettingsOpen(true)}
                            aria-label={t('shopping.shop_settings')}
                            className="border-border text-primary hover:bg-surface flex size-10 items-center justify-center rounded-full border"
                        >
                            <Settings className="size-5" />
                        </button>
                    )}
                </div>

                {!selecting && (
                    <div className="flex justify-end">
                        <Button type="button" variant="sun" className="min-h-11" onClick={() => setSelecting(true)}>
                            {t('shopping.select_items')}
                        </Button>
                    </div>
                )}

                {selecting && (
                    <SelectionBar
                        countLabel={t('shopping.selected_count', { count: selected.size })}
                        emptyHint={selected.size === 0 ? t('shopping.bulk_empty') : null}
                        confirmLabel={t('shopping.confirm_selection', { count: selected.size })}
                        confirmDisabled={selected.size === 0}
                        clearLabel={t('shopping.clear_selection')}
                        exitLabel={t('shopping.cancel')}
                        selectAllLabel={t('shopping.select_all')}
                        error={bulkError}
                        pending={bulkPending}
                        onConfirm={confirmSelection}
                        onClear={() => setSelected(new Set())}
                        onExit={exitSelection}
                        onSelectAll={() => setSelected((current) => setIds(current, visibleIds, groupCheck(visibleIds, current) !== 'checked'))}
                        className="top-2"
                    />
                )}

                {items.length === 0 && (
                    <div className="text-muted-foreground rounded-xl border border-dashed p-10 text-center text-sm">
                        {virtual ? t('shopping.no_shop_empty') : t('shopping.nothing_needed_at', { store: shop.name })}
                    </div>
                )}

                <ViewBar
                    display={ui.display}
                    grouping={ui.grouping}
                    labels={{
                        list: t('shopping.view_list'),
                        tile: t('shopping.view_tiles'),
                        name: t('shopping.group_name'),
                        shop: t('shopping.group_shop'),
                        department: t('shopping.group_department'),
                        shop_order: t('shopping.group_shop_order'),
                    }}
                    onDisplay={(display) => patchUi({ display })}
                    onGrouping={(grouping) => patchUi({ grouping })}
                />

                {sections.map((group) => {
                    const Icon = group.icon ? aisleIcon(group.icon) : null;
                    return (
                        <div key={group.key} className="flex flex-col gap-2">
                            {(group.label || selecting) && (
                                <div className="text-muted-foreground flex items-center gap-1.5 px-1 text-xs font-semibold tracking-widest uppercase">
                                    {selecting && (
                                        <GroupSelect
                                            state={groupCheck(
                                                group.items.map((item) => item.id),
                                                selected,
                                            )}
                                            label={
                                                ui.grouping === 'shop'
                                                    ? t('shopping.select_shop')
                                                    : ui.grouping === 'department'
                                                      ? t('shopping.select_department')
                                                      : t('shopping.select_all')
                                            }
                                            onToggle={() => {
                                                const ids = group.items.map((item) => item.id);
                                                setSelected((current) => setIds(current, ids, groupCheck(ids, current) !== 'checked'));
                                            }}
                                        />
                                    )}
                                    {Icon && <Icon className="size-4" />} {group.label}
                                </div>
                            )}
                            <div className={ui.display === 'tile' ? 'grid grid-cols-1 gap-2 min-[480px]:grid-cols-2' : 'flex flex-col gap-2'}>
                                {group.items.map((item) => card(item, true))}
                            </div>
                        </div>
                    );
                })}

                {done.length > 0 && (
                    <div className="mt-2 flex flex-col gap-2">
                        <div className="text-muted-foreground flex items-center gap-1.5 px-1 text-xs font-semibold tracking-widest uppercase">
                            {selecting && (
                                <GroupSelect
                                    state={groupCheck(
                                        done.map((item) => item.id),
                                        selected,
                                    )}
                                    label={t('shopping.select_all')}
                                    onToggle={() => {
                                        const ids = done.map((item) => item.id);
                                        setSelected((current) => setIds(current, ids, groupCheck(ids, current) !== 'checked'));
                                    }}
                                />
                            )}
                            {t('shopping.purchased')}
                        </div>
                        <div className={ui.display === 'tile' ? 'grid grid-cols-1 gap-2 min-[480px]:grid-cols-2' : 'flex flex-col gap-2'}>
                            {done.map((item) => card(item, false))}
                        </div>
                    </div>
                )}

                <PendingAdds />

                {/* Add an item at this shop (goes to your default list unless you pick another). */}
                <Button type="button" variant="outline" onClick={openNew} className="mt-1">
                    <Plus className="size-4" /> {t('shopping.add_item')}
                </Button>
                {remaining > 0 && (
                    <Button type="button" onClick={() => setFocus(true)}>
                        <ShoppingCart className="size-4" /> {t('shopping.start_shopping')}
                    </Button>
                )}
            </div>

            {/* Focus (shopping) mode: full-screen run through this shop's unbought items. */}
            {focus &&
                createPortal(
                    <div className="bg-primary text-primary-foreground fixed inset-0 z-[60] flex flex-col">
                        <div className="px-5 pt-[calc(1rem+env(safe-area-inset-top))] pb-4">
                            <div className="flex items-start justify-between gap-3">
                                <div className="min-w-0">
                                    <div className="text-accent-strong-foreground/60 text-[11px] font-semibold tracking-widest uppercase">
                                        {t('shopping.focus_mode')}
                                    </div>
                                    <h2 className="font-heading mt-1 flex items-center gap-1.5 truncate text-2xl">
                                        <Store className="size-5" /> {shopTitle}
                                    </h2>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setFocus(false)}
                                    aria-label={t('shopping.exit_shopping_mode')}
                                    className="hover:bg-primary-foreground/10 flex size-9 shrink-0 items-center justify-center rounded-lg transition-colors"
                                >
                                    <X className="size-5" />
                                </button>
                            </div>
                            <ShoppingWalletBar
                                shopName={shopWalletName}
                                shopId={virtual ? null : shop.id}
                                sessionScope={sessionScope}
                                onFinish={() => void finishShopping()}
                            />
                        </div>
                        <div className="flex-1 space-y-6 overflow-y-auto px-5 pb-[calc(2rem+env(safe-area-inset-bottom))]">
                            {groups.map((g) => {
                                const AisleIcon = g.aisle ? aisleIcon(g.aisle.icon) : null;
                                return (
                                    <section key={g.aisle?.slug ?? 'all'} className="space-y-2">
                                        {g.aisle && AisleIcon && (
                                            <h3 className="text-accent-strong-foreground/60 flex items-center gap-1.5 text-xs font-semibold tracking-widest uppercase">
                                                <AisleIcon className="size-3.5" /> {g.aisle.name}
                                            </h3>
                                        )}
                                        {g.items.map((i) => (
                                            <button
                                                key={i.id}
                                                type="button"
                                                onClick={(event) => requestBuy(i, !isBought(i), event)}
                                                className="border-primary-foreground/15 hover:bg-primary-foreground/5 flex w-full items-center gap-3 rounded-2xl border p-4 text-left transition-colors"
                                            >
                                                <span className="border-primary-foreground/40 flex size-6 shrink-0 rounded-full border-2" />
                                                <div className="min-w-0 flex-1">
                                                    <div className="font-medium">{i.name}</div>
                                                    <div className="text-accent-strong-foreground/60 text-sm">
                                                        {displayItemQuantity(i, allUnits, t) ? `${displayItemQuantity(i, allUnits, t)} · ` : ''}
                                                        {t('shopping.from_list', { list: i.listName })}
                                                    </div>
                                                </div>
                                            </button>
                                        ))}
                                    </section>
                                );
                            })}
                            {remaining === 0 && <p className="text-accent-strong-foreground/80 py-10 text-center">{t('shopping.everything_done')}</p>}
                        </div>
                    </div>,
                    document.body,
                )}

            {walletReview && shopWalletName && (
                <ShoppingWalletReview
                    shopName={shopWalletName}
                    shopId={shop.id}
                    sessionScope={sessionScope}
                    onSkip={() => {
                        setWalletReview(false);
                        afterWallet();
                    }}
                    onDone={() => {
                        setWalletReview(false);
                        afterWallet();
                    }}
                    onBack={() => setWalletReview(false)}
                />
            )}

            {expensePrompt && (
                <ShoppingExpensePrompt
                    sessionScope={sessionScope}
                    shopName={shopWalletName}
                    shopId={virtual ? null : shop.id}
                    shoppingListId={shopListId}
                    onSkip={() => {
                        setExpensePrompt(false);
                        setFocus(false);
                    }}
                    onDone={() => {
                        setExpensePrompt(false);
                        setFocus(false);
                    }}
                />
            )}

            {/* Item editor (add / edit) */}
            <ResponsiveModal
                open={editingId !== null}
                onOpenChange={(v) => {
                    if (v) return;
                    if (editingId && draft.name.trim()) patchItem(editingId); // flush the last edit
                    setEditingId(null);
                }}
                title={editingId ? t('shopping.edit_item') : t('shopping.add_item_title')}
                footer={
                    editingId ? undefined : dupWarning ? (
                        <DuplicateWarning message={dupWarning}>
                            <Button size="sm" disabled={adding} onClick={() => addItem(true)}>
                                {t('shopping.add_anyway')}
                            </Button>
                            <Button size="sm" variant="ghost" onClick={() => setEditingId(null)}>
                                {t('common.cancel')}
                            </Button>
                        </DuplicateWarning>
                    ) : (
                        <Button
                            className="w-full"
                            disabled={
                                !draft.name.trim() ||
                                adding ||
                                (draft.quantityMode === 'structured' &&
                                    !!draft.amount.trim() &&
                                    !composeQuantity(draft.amount, unitSuffix(draft.unit, allUnits)))
                            }
                            onClick={() => addItem()}
                        >
                            <Plus className="size-4" /> {t('shopping.add_item')}
                        </Button>
                    )
                }
            >
                <div className="flex flex-col gap-5">
                    <div className="grid gap-2">
                        <Label className="text-muted-foreground text-xs font-semibold tracking-widest uppercase">{t('shopping.item_label')}</Label>
                        <Input
                            autoFocus
                            value={draft.name}
                            onChange={(e) => setDraft((d) => ({ ...d, name: e.target.value }))}
                            placeholder={t('shopping.item_placeholder_shop')}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="item-quantity" className="text-muted-foreground text-xs font-semibold tracking-widest uppercase">
                            {t('shopping.quantity')}
                        </Label>
                        <QuantityEditor
                            id="item-quantity"
                            value={draft}
                            units={allUnits}
                            onChange={(next) => setDraft((d) => ({ ...d, ...next, quantityChanged: true }))}
                            onUnitCreated={(unit) => setCreatedUnits((prev) => [...prev, unit])}
                            unitOpen={picker === 'unit'}
                            onUnitOpenChange={(open) => setPicker(open ? 'unit' : null)}
                        />
                    </div>

                    {!editingId && lists.length > 0 && (
                        <div className="grid gap-2">
                            <Label className="text-muted-foreground text-xs font-semibold tracking-widest uppercase">
                                {t('shopping.list_label')}
                            </Label>
                            <Picker
                                placeholder={t('shopping.pick_list')}
                                options={lists.map((l) => ({ value: String(l.id), label: l.name }))}
                                selected={draft.list_id ? [String(draft.list_id)] : []}
                                onChange={(next) => setDraft((d) => ({ ...d, list_id: next[0] ? Number(next[0]) : null }))}
                                open={picker === 'list'}
                                onOpenChange={(open) => setPicker(open ? 'list' : null)}
                            />
                        </div>
                    )}

                    <div className="grid gap-2">
                        <Label className="text-muted-foreground text-xs font-semibold tracking-widest uppercase">{t('shopping.tab_shops')}</Label>
                        <Picker
                            multi
                            searchable
                            placeholder={t('shopping.pick_shops')}
                            options={shopOptions}
                            selected={draft.shops}
                            onChange={(next) => setDraft((d) => ({ ...d, shops: [...new Set(next)] }))}
                            onCreate={() => {}}
                            open={picker === 'shops'}
                            onOpenChange={(open) => setPicker(open ? 'shops' : null)}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label className="text-muted-foreground text-xs font-semibold tracking-widest uppercase">
                            {t('shopping.department_label')}
                        </Label>
                        <DepartmentChips
                            departments={departments.length ? departments : aisles}
                            selected={draft.department}
                            onSelect={(slug) => setDraft((d) => ({ ...d, department: slug }))}
                            open={picker === 'department'}
                            onOpenChange={(open) => setPicker(open ? 'department' : null)}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label className="text-muted-foreground text-xs font-semibold tracking-widest uppercase">{t('shopping.note_label')}</Label>
                        <Input
                            value={draft.note}
                            onChange={(e) => setDraft((d) => ({ ...d, note: e.target.value }))}
                            placeholder={t('shopping.note_placeholder')}
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label className="text-muted-foreground text-xs font-semibold tracking-widest uppercase">
                            {t('shopping.due_date_label')}
                        </Label>
                        <div className="border-border flex h-10 w-full items-center gap-2 rounded-md border px-3">
                            <Calendar className="text-muted-foreground size-4 shrink-0" />
                            <input
                                type="date"
                                value={draft.due_date}
                                onChange={(e) => setDraft((d) => ({ ...d, due_date: e.target.value }))}
                                className="text-primary w-full min-w-0 bg-transparent text-base outline-none md:text-sm"
                            />
                            {draft.due_date && (
                                <button
                                    type="button"
                                    onClick={() => setDraft((d) => ({ ...d, due_date: '' }))}
                                    className="text-muted-foreground hover:text-primary text-xs"
                                >
                                    {t('shopping.clear')}
                                </button>
                            )}
                        </div>
                    </div>

                    {!!editingId && (
                        <button
                            type="button"
                            onClick={deleteItem}
                            className="text-destructive flex items-center justify-center gap-2 py-1 text-sm font-medium"
                        >
                            <Trash2 className="size-4" /> {t('shopping.delete_item')}
                        </button>
                    )}
                </div>
            </ResponsiveModal>

            <ResponsiveModal open={settingsOpen} onOpenChange={setSettingsOpen} title={t('shopping.shop_settings')}>
                <div className="flex flex-col gap-4">
                    <div className="grid gap-2">
                        <label className="text-muted-foreground text-xs font-semibold tracking-widest uppercase">{t('shopping.name_label')}</label>
                        <Input
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            onBlur={saveName}
                            onKeyDown={(e) => e.key === 'Enter' && saveName()}
                        />
                        <p className="text-text-muted text-xs">{t('shopping.rename_hint')}</p>
                    </div>
                    <div className="grid gap-2">
                        <label className="text-muted-foreground text-xs font-semibold tracking-widest uppercase">{t('shopping.logo_label')}</label>
                        <div className="flex items-center gap-3">
                            <ShopLogo name={shop.name} logo={shop.logo} fallbackLogo={shop.automaticLogo} className="size-12 rounded-xl" />
                            <p className="text-muted-foreground min-w-0 flex-1 text-sm">
                                {shop.hasCustomLogo ? t('shopping.logo_custom') : t('shopping.logo_automatic')}
                            </p>
                        </div>
                        <p className="text-text-muted text-xs">{t('shopping.logo_hint')}</p>
                        <input
                            ref={logoInput}
                            type="file"
                            accept="image/jpeg,image/png,image/gif,image/webp,image/bmp"
                            hidden
                            onChange={(e) => {
                                const file = e.target.files?.[0];
                                e.target.value = '';
                                void uploadLogo(file);
                            }}
                        />
                        <div className="flex flex-col gap-2 sm:flex-row">
                            <Button type="button" variant="outline" className="min-h-11 flex-1" disabled={logoBusy} onClick={() => logoInput.current?.click()}>
                                {shop.hasCustomLogo ? t('shopping.replace_logo') : t('shopping.upload_logo')}
                            </Button>
                            {shop.hasCustomLogo && (
                                <Button type="button" variant="outline" className="min-h-11 flex-1" disabled={logoBusy} onClick={() => setRemoveLogoOpen(true)}>
                                    {t('shopping.remove_logo')}
                                </Button>
                            )}
                        </div>
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        // The shop's aisles page (design S1f): starting set, order, rename, add.
                        onClick={() => router.visit(`/m/shopping/shops/${shop.id}/aisles`)}
                    >
                        {t('shopping.edit_departments')}
                    </Button>
                </div>
            </ResponsiveModal>
            <ConfirmDialog
                open={removeLogoOpen}
                title={t('shopping.remove_logo')}
                description={t('shopping.remove_logo_confirm')}
                confirmLabel={t('shopping.remove_logo')}
                cancelLabel={t('shopping.cancel')}
                pending={logoBusy}
                destructive
                onCancel={() => setRemoveLogoOpen(false)}
                onConfirm={removeLogo}
            />

            {!virtual && (
                <AisleEditor open={aislesOpen} onOpenChange={setAislesOpen} shopId={shop.id} shopName={shop.name} reloadKeys={['items', 'aisles']} />
            )}
            <BuyConfirm
                open={pendingBuy !== null}
                title={pendingBuy?.bought ? t('shopping.confirm_buy_title') : t('shopping.confirm_restore_title')}
                description={t(pendingBuy?.bought ? 'shopping.confirm_buy_body' : 'shopping.confirm_restore_body', {
                    name: pendingBuy?.item.name ?? '',
                })}
                confirmLabel={t('shopping.confirm')}
                cancelLabel={t('shopping.cancel')}
                pending={false}
                onCancel={() => setPendingBuy(null)}
                onClosed={() => buyOpener.current?.focus()}
                onConfirm={() => {
                    if (!pendingBuy) return;
                    const choice = pendingBuy;
                    setPendingBuy(null);
                    if (!serverItems.some((item) => item.id === choice.item.id)) return;
                    commitBuy(choice.item, choice.bought);
                }}
            />
            <BulkChoice
                open={pendingBulkChoice}
                title={t('shopping.mixed_bulk_title')}
                description={t('shopping.selected_count', { count: selected.size })}
                buyLabel={t('shopping.buy_selected')}
                restoreLabel={t('shopping.restore_selected')}
                cancelLabel={t('shopping.cancel')}
                onBuy={() => {
                    setPendingBulkChoice(false);
                    requestBulk(true);
                }}
                onRestore={() => {
                    setPendingBulkChoice(false);
                    requestBulk(false);
                }}
                onCancel={() => setPendingBulkChoice(false)}
            />
            <BuyConfirm
                open={pendingBulk !== null}
                title={pendingBulk?.bought ? t('shopping.confirm_buy_selected_title') : t('shopping.confirm_restore_selected_title')}
                description={pendingBulk ? bulkConfirmDescription(pendingBulk.bought, pendingBulk.ids) : ''}
                confirmLabel={t('shopping.confirm')}
                cancelLabel={t('shopping.cancel')}
                pending={bulkPending}
                onCancel={() => setPendingBulk(null)}
                onConfirm={() => {
                    if (pendingBulk === null) return;
                    void runBulk(pendingBulk.bought, pendingBulk.ids);
                }}
            />
        </AppLayout>
    );
}
