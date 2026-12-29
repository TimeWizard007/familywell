import { useT } from '@/lib/i18n';

export function RequiredMark() {
    const t = useT();

    return (
        <span className="text-destructive">
            <span aria-hidden="true"> *</span>
            <span className="sr-only"> {t('common.required')}</span>
        </span>
    );
}
