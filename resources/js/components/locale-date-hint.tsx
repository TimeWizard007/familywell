import { dayText } from '@/lib/i18n';

/** Locale date beside a native date control. The control itself stays native. */
export function LocaleDateHint({ value }: { value?: string | null }) {
    if (!value) return null;
    return <p className="text-muted-foreground text-xs">{dayText(value)}</p>;
}
