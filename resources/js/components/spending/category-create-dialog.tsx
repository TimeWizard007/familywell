import { router } from '@inertiajs/react';
import { type RefObject, useEffect, useState } from 'react';

import { CategoryIcon } from '@/components/category-icon';
import { IconPicker } from '@/components/icon-picker';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { CATEGORY_COLORS } from '@/lib/categories';
import { useT } from '@/lib/i18n';
import { xsrf } from '@/lib/save';

// Creates a category without submitting the expense that is open behind it. The parent keeps the draft
// and selects the new key when this succeeds. A validation error stays in this dialog.
export function CategoryCreateDialog({
    open,
    onOpenChange,
    onCreated,
    returnFocus,
    reloadOnly,
    editing = null,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onCreated: (key: string) => void;
    returnFocus?: RefObject<HTMLButtonElement | null>;
    reloadOnly: string[];
    editing?: { id: number; name: string; icon: string; color: string } | null;
}) {
    const t = useT();
    const [name, setName] = useState('');
    const [icon, setIcon] = useState<string | null>('fuel');
    const [color, setColor] = useState(CATEGORY_COLORS[0]);
    const [error, setError] = useState('');
    const [saving, setSaving] = useState(false);

    useEffect(() => {
        if (!open) return;
        setName(editing?.name ?? '');
        setIcon(editing?.icon ?? 'fuel');
        setColor(editing?.color ?? CATEGORY_COLORS[0]);
        setError('');
    }, [open, editing]);

    async function save() {
        setSaving(true);
        setError('');
        const res = await fetch(editing ? route('spending.categories.update', editing.id) : route('spending.categories.store'), {
            method: editing ? 'PATCH' : 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrf(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ name, icon, color }),
        });
        const body = await res.json().catch(() => ({}));
        setSaving(false);
        if (!res.ok) {
            setError(body?.errors?.name?.[0] || body?.message || t('spending.category_name_invalid'));
            return;
        }
        router.reload({ only: reloadOnly });
        onCreated(body.key);
        setName('');
        setError('');
        onOpenChange(false);
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                className="max-h-[90vh] overflow-y-auto"
                onCloseAutoFocus={(e) => {
                    if (!returnFocus?.current) return;
                    e.preventDefault();
                    returnFocus.current.focus();
                }}
            >
                <DialogHeader>
                    <DialogTitle>{editing ? t('spending.edit_category') : t('spending.new_category')}</DialogTitle>
                    <DialogDescription>{editing ? t('spending.edit_category_desc') : t('spending.new_category_desc')}</DialogDescription>
                </DialogHeader>
                <div className="grid gap-3">
                    <div className="grid gap-1.5">
                        <Label htmlFor="new-category-name">{t('spending.category_name')}</Label>
                        <Input
                            id="new-category-name"
                            value={name}
                            maxLength={40}
                            onChange={(e) => setName(e.target.value)}
                            placeholder={t('spending.category_name_placeholder')}
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label>{t('spending.category_icon')}</Label>
                        <IconPicker value={icon} onChange={setIcon} ariaLabel={t('spending.change_category_icon')} className="size-11" />
                    </div>
                    <div className="grid gap-1.5">
                        <Label>{t('spending.category_color')}</Label>
                        <div className="flex flex-wrap gap-2">
                            {CATEGORY_COLORS.map((hex) => (
                                <button
                                    key={hex}
                                    type="button"
                                    aria-label={t('spending.category_color')}
                                    aria-pressed={color === hex}
                                    className="size-11 rounded-full border-2"
                                    style={{ background: hex, borderColor: color === hex ? 'currentColor' : 'transparent' }}
                                    onClick={() => setColor(hex)}
                                >
                                    <CategoryIcon icon={icon} className="mx-auto size-4 text-white" />
                                </button>
                            ))}
                        </div>
                    </div>
                    {error && <p className="text-sm text-destructive">{error}</p>}
                </div>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                        {t('spending.cancel')}
                    </Button>
                    <Button type="button" disabled={saving || name.trim() === ''} onClick={save}>
                        {editing ? t('spending.save_category') : t('spending.add_category')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
