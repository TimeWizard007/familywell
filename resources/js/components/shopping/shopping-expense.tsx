import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { createPortal } from 'react-dom';

import { DuplicateWarning } from '@/components/duplicate-warning';
import { Picker } from '@/components/picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { catLabel, categoryMap, type CategoryDef } from '@/lib/categories';
import { useLocale, useT } from '@/lib/i18n';
import { xsrf } from '@/lib/save';
import { shoppingSessionKey } from '@/lib/wallet-money';

type SpendingList = { id: number; name: string; currency: string };
type Named = { id: number; name: string };

type Defaults = {
    today: string;
    currency: string;
    eventId: number;
    rememberedEventId: number | null;
    spendingLists: SpendingList[];
    shoppingLists: Named[];
    shops: Named[];
    categories: CategoryDef[];
};

export function useSpendingModuleOn(): boolean {
    const enabled = usePage<{ modules?: { enabled?: string[] } }>().props.modules?.enabled ?? [];
    return enabled.includes('spending');
}

async function getJson<T>(url: string): Promise<T> {
    const res = await fetch(url, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf() },
        credentials: 'same-origin',
    });
    if (!res.ok) throw new Error('expense');
    return (await res.json()) as T;
}

export function ShoppingExpensePrompt({
    sessionScope,
    shopName,
    shopId,
    shoppingListId,
    onSkip,
    onDone,
}: {
    sessionScope: string;
    shopName: string | null;
    shopId?: number | null;
    shoppingListId?: number | null;
    onSkip: () => void;
    onDone: () => void;
}) {
    const t = useT();
    const locale = useLocale();
    const [defaults, setDefaults] = useState<Defaults | null>(null);
    const [loadError, setLoadError] = useState(false);
    const [amount, setAmount] = useState('');
    const [eventId, setEventId] = useState('');
    const [category, setCategory] = useState('other');
    const [store, setStore] = useState(shopName ?? '');
    const [listId, setListId] = useState(shoppingListId ? String(shoppingListId) : '');
    const [spentAt, setSpentAt] = useState('');
    const [remember, setRemember] = useState(true);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [duplicate, setDuplicate] = useState<string | null>(null);

    useEffect(() => {
        let left = false;
        void getJson<Defaults>('/m/spending/finish-expense')
            .then((data) => {
                if (left) return;
                setDefaults(data);
                setEventId(String(data.eventId));
                setSpentAt(data.today);
                const matched = shopId
                    ? data.shops.find((shop) => shop.id === shopId)
                    : shopName
                      ? data.shops.find((shop) => shop.name === shopName)
                      : undefined;
                setStore(matched?.name ?? shopName ?? '');
            })
            .catch(() => {
                if (!left) setLoadError(true);
            });
        return () => {
            left = true;
        };
    }, [shopId, shopName]);

    const chosen = defaults?.spendingLists.find((list) => String(list.id) === eventId);
    const currency = chosen?.currency ?? defaults?.currency ?? '';
    const catMap = categoryMap(defaults?.categories ?? []);
    const matchedShop = defaults?.shops.find((shop) => shop.name === store);

    const save = async (addAnyway = false) => {
        if (!defaults || busy) return;
        setBusy(true);
        setError(null);
        try {
            const res = await fetch('/m/spending/finish-expense', {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrf(),
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    idempotency_key: `finish:${sessionScope}:${shoppingSessionKey(sessionScope)}`.slice(0, 80),
                    event_id: eventId ? Number(eventId) : null,
                    amount,
                    currency,
                    category,
                    store: store || null,
                    spent_at: spentAt,
                    shopping_list_id: listId ? Number(listId) : null,
                    shopping_shop_id: shopId ?? matchedShop?.id ?? null,
                    remember_list: remember,
                    add_anyway: addAnyway,
                }),
            });
            if (res.status === 422) {
                const body = (await res.json()) as { errors?: Record<string, string[]> };
                if (body.errors?.add_anyway?.[0]) {
                    setDuplicate(body.errors.add_anyway[0]);
                    return;
                }
                setError(t('shopping.finish_expense_error'));
                return;
            }
            if (!res.ok) {
                setError(t('shopping.finish_expense_error'));
                return;
            }
            onDone();
        } catch {
            setError(t('shopping.finish_expense_error'));
        } finally {
            setBusy(false);
        }
    };

    return createPortal(
        <div className="bg-background fixed inset-0 z-50 flex flex-col">
            <div className="border-border flex items-center justify-between border-b px-4 py-3">
                <h2 className="text-lg font-semibold">{t('shopping.finish_expense_title')}</h2>
                <Button type="button" variant="ghost" onClick={onSkip}>
                    {t('shopping.finish_expense_skip')}
                </Button>
            </div>
            <div className="flex-1 space-y-4 overflow-y-auto px-4 py-4">
                <p className="text-muted-foreground text-sm">{t('shopping.finish_expense_hint')}</p>
                {loadError && <p className="text-destructive text-sm">{t('shopping.finish_expense_error')}</p>}
                {defaults && (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="finish-amount">{t('shopping.finish_expense_amount')}</Label>
                            <Input id="finish-amount" inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} />
                        </div>
                        <div className="grid gap-2">
                            <Label>{t('spending.spending_list')}</Label>
                            <Picker
                                searchable
                                options={defaults.spendingLists.map((list) => ({ value: String(list.id), label: list.name }))}
                                selected={eventId ? [eventId] : []}
                                onChange={(next) => next[0] && setEventId(next[0])}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label>{t('spending.category')}</Label>
                            <Picker
                                searchable
                                options={defaults.categories.map((cat) => ({
                                    value: cat.key,
                                    label: catLabel(t, catMap, cat.key),
                                }))}
                                selected={[category]}
                                onChange={(next) => next[0] && setCategory(next[0])}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label>{t('spending.shop_optional')}</Label>
                            <Picker
                                searchable
                                options={[
                                    { value: '__none', label: t('spending.no_shop') },
                                    ...defaults.shops.map((shop) => ({ value: shop.name, label: shop.name })),
                                    ...(store && !defaults.shops.some((shop) => shop.name === store) ? [{ value: store, label: store }] : []),
                                ]}
                                selected={[store || '__none']}
                                onChange={(next) => setStore(next[0] === '__none' ? '' : (next[0] ?? ''))}
                                onCreate={(name) => setStore(name)}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label>{t('spending.shopping_list_optional')}</Label>
                            <Picker
                                searchable
                                options={[
                                    { value: '__none', label: t('spending.no_shopping_list') },
                                    ...defaults.shoppingLists.map((list) => ({ value: String(list.id), label: list.name })),
                                ]}
                                selected={[listId || '__none']}
                                onChange={(next) => setListId(next[0] === '__none' ? '' : (next[0] ?? ''))}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="finish-date">{t('spending.date')}</Label>
                            <Input id="finish-date" type="date" value={spentAt} onChange={(e) => setSpentAt(e.target.value)} />
                        </div>
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox checked={remember} onCheckedChange={(value) => setRemember(value === true)} />
                            {t('shopping.finish_expense_remember')}
                        </label>
                        {duplicate && (
                            <DuplicateWarning message={duplicate}>
                                <Button type="button" size="sm" disabled={busy} onClick={() => void save(true)}>
                                    {t('spending.add_anyway')}
                                </Button>
                            </DuplicateWarning>
                        )}
                        {error && <p className="text-destructive text-sm">{error}</p>}
                    </>
                )}
            </div>
            <div className="border-border flex gap-2 border-t px-4 py-3 pb-[calc(0.75rem+env(safe-area-inset-bottom))]">
                <Button type="button" variant="secondary" className="flex-1" onClick={onSkip} disabled={busy}>
                    {t('shopping.finish_expense_skip')}
                </Button>
                <Button type="button" className="flex-1" onClick={() => void save()} disabled={busy || !defaults || !amount}>
                    {t('shopping.finish_expense_save')}
                </Button>
            </div>
            <span className="sr-only">{locale}</span>
        </div>,
        document.body,
    );
}
