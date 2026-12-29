import { Head, Link, router } from '@inertiajs/react';
import { BookMarked, Settings } from 'lucide-react';
import { FormEvent, useMemo, useState } from 'react';

import { ConfirmDialog } from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import { Picker } from '@/components/picker';
import { ShoppingTabs } from '@/components/shopping/shopping-tabs';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ResponsiveModal } from '@/components/ui/responsive-modal';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { useT } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';

type Entry = {
    name_key: string;
    display_name: string;
    category: string | null;
    categoryLabel: string | null;
};

type Category = { slug: string; label: string; archived: boolean };

export default function Dictionary({
    entries,
    categories,
    canManage,
}: {
    entries: Entry[];
    categories: Category[];
    canManage: boolean;
}) {
    const t = useT();
    const breadcrumbs: BreadcrumbItem[] = [{ title: t('nav.shopping'), href: '/m/shopping' }];
    const [query, setQuery] = useState('');
    const [editing, setEditing] = useState<Entry | null>(null);
    const [category, setCategory] = useState('');
    const [forgetting, setForgetting] = useState<Entry | null>(null);
    const [pending, setPending] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const needle = query.trim().toLocaleLowerCase();
    const visible = useMemo(
        () =>
            entries.filter((entry) => {
                if (!needle) {
                    return true;
                }
                return (
                    entry.display_name.toLocaleLowerCase().includes(needle) ||
                    (entry.categoryLabel ?? '').toLocaleLowerCase().includes(needle)
                );
            }),
        [entries, needle],
    );

    const openEdit = (entry: Entry) => {
        setEditing(entry);
        setCategory(entry.category ?? '');
        setError(null);
    };

    const save = (event: FormEvent) => {
        event.preventDefault();
        if (!editing || !category) {
            setError(t('shopping.dictionary_category_required'));
            return;
        }
        setPending(true);
        router.patch(
            route('shopping.dictionary.update'),
            { name: editing.display_name, category },
            {
                preserveScroll: true,
                onSuccess: () => setEditing(null),
                onError: (errors) => setError(errors.category ?? errors.name ?? t('shopping.dictionary_category_required')),
                onFinish: () => setPending(false),
            },
        );
    };

    const forget = () => {
        if (!forgetting) {
            return;
        }
        setPending(true);
        router.delete(route('shopping.dictionary.forget'), {
            data: { name: forgetting.display_name },
            preserveScroll: true,
            onSuccess: () => setForgetting(null),
            onFinish: () => setPending(false),
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('shopping.dictionary_title')} />
            <div className="mx-auto flex w-full max-w-2xl flex-col gap-4 p-4">
                <div className="flex items-center justify-between">
                    <h1 className="font-heading text-primary text-[34px] leading-tight font-bold tracking-tight">{t('nav.shopping')}</h1>
                    <Link
                        href={route('shopping.settings')}
                        aria-label={t('shopping.shopping_settings')}
                        className="border-border text-primary hover:bg-surface flex size-10 items-center justify-center rounded-full border transition-colors"
                    >
                        <Settings className="size-5" />
                    </Link>
                </div>

                <ShoppingTabs view="dictionary" />

                <div className="flex flex-col gap-1">
                    <h2 className="text-primary text-lg font-semibold">{t('shopping.dictionary_title')}</h2>
                    <p className="text-muted-foreground text-sm">{t('shopping.dictionary_lede')}</p>
                </div>

                <Button variant="outline" className="w-full justify-start" asChild>
                    <Link href="/m/shopping/settings/departments">{t('shopping.dictionary_manage_categories')}</Link>
                </Button>

                <Input
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder={t('shopping.dictionary_search')}
                    aria-label={t('shopping.dictionary_search')}
                    className="text-base md:text-sm"
                />

                {entries.length === 0 ? (
                    <div className="text-muted-foreground flex flex-col items-center gap-2 rounded-xl border border-dashed p-10 text-center">
                        <BookMarked className="size-6" />
                        <p className="text-sm">{t('shopping.dictionary_empty')}</p>
                    </div>
                ) : visible.length === 0 ? (
                    <p className="text-muted-foreground text-sm">{t('shopping.dictionary_no_matches')}</p>
                ) : (
                    <div className="bg-surface-card overflow-hidden rounded-[22px] border">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('shopping.dictionary_product')}</TableHead>
                                    <TableHead className="hidden md:table-cell">{t('shopping.dictionary_category')}</TableHead>
                                    {canManage ? <TableHead className="w-[1%] whitespace-nowrap">{t('shopping.dictionary_actions')}</TableHead> : null}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {visible.map((entry) => (
                                    <TableRow key={entry.name_key}>
                                        <TableCell className="w-full max-w-0">
                                            <span className="block truncate font-medium">{entry.display_name}</span>
                                            <span className="text-muted-foreground mt-0.5 block truncate md:hidden">
                                                {entry.categoryLabel ?? t('shopping.dictionary_no_category')}
                                            </span>
                                        </TableCell>
                                        <TableCell className="hidden max-w-0 md:table-cell md:w-full">
                                            <span className="text-muted-foreground block truncate">
                                                {entry.categoryLabel ?? t('shopping.dictionary_no_category')}
                                            </span>
                                        </TableCell>
                                        {canManage ? (
                                            <TableCell>
                                                <div className="flex flex-col items-stretch gap-1 sm:flex-row sm:justify-end">
                                                    <Button type="button" size="sm" variant="outline" onClick={() => openEdit(entry)}>
                                                        {t('shopping.dictionary_edit')}
                                                    </Button>
                                                    <Button type="button" size="sm" variant="ghost" onClick={() => setForgetting(entry)}>
                                                        {t('shopping.dictionary_forget')}
                                                    </Button>
                                                </div>
                                            </TableCell>
                                        ) : null}
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                )}

                {!canManage ? <p className="text-muted-foreground text-sm">{t('shopping.dictionary_admin_only')}</p> : null}
            </div>

            <ResponsiveModal
                open={editing !== null}
                onOpenChange={(open) => !open && !pending && setEditing(null)}
                title={t('shopping.dictionary_edit')}
                footer={
                    <Button type="submit" form="edit-dictionary" disabled={pending || !category} className="w-full">
                        {t('shopping.dictionary_save')}
                    </Button>
                }
            >
                <form id="edit-dictionary" onSubmit={save} className="flex flex-col gap-4">
                    <p className="text-primary font-medium">{editing?.display_name}</p>
                    <div className="grid gap-2">
                        <Label>{t('shopping.dictionary_category')}</Label>
                        <Picker
                            searchable
                            options={categories
                                .filter((row) => !row.archived)
                                .map((row) => ({ value: row.slug, label: row.label }))}
                            selected={category ? [category] : []}
                            onChange={(next) => setCategory(next[0] ?? '')}
                        />
                        <InputError message={error ?? undefined} />
                    </div>
                </form>
            </ResponsiveModal>

            <ConfirmDialog
                open={forgetting !== null}
                title={t('shopping.dictionary_forget_title')}
                description={t('shopping.dictionary_forget_body')}
                confirmLabel={t('shopping.dictionary_forget')}
                cancelLabel={t('shopping.cancel')}
                pending={pending}
                destructive
                onCancel={() => !pending && setForgetting(null)}
                onConfirm={forget}
            />
        </AppLayout>
    );
}
