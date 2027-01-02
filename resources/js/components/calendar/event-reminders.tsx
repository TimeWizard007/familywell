import { router } from '@inertiajs/react';
import { Bell } from 'lucide-react';

import { SettingsGroup, SettingsRow, SettingsSwitch } from '@/components/settings-ui';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';

export type EventReminders = {
    offsets: number[];
    muted: boolean;
    allDayHour: number;
    presets: number[];
    shared?: {
        id: number;
        offset: number;
        recipientMode: string;
        recipientIds: number[];
        channels: { in_app: boolean; push: boolean; email: boolean };
    }[];
    sharedMuted?: boolean;
    canConfigureShared?: boolean;
};

export const REMINDER_PRESETS = [0, 5, 15, 30, 60, 120, 1440, 10080, 20160];

export function reminderLabel(minutes: number, t: ReturnType<typeof useT>): string {
    if (minutes === 0) return t('calendar.reminder_at_start');
    if (minutes % 10080 === 0) return t('calendar.reminder_weeks_before', { count: minutes / 10080 });
    if (minutes % 1440 === 0) return t('calendar.reminder_days_before', { count: minutes / 1440 });
    if (minutes % 60 === 0) return t('calendar.reminder_hours_before', { count: minutes / 60 });
    return t('calendar.reminder_minutes_before', { count: minutes });
}

export function EventReminders({ eventId, reminders }: { eventId: number; reminders: EventReminders }) {
    const t = useT();
    const save = (offsets: number[], muted: boolean) => {
        router.patch(`/m/calendar/events/${eventId}/reminders`, { offsets, muted }, { preserveScroll: true });
    };
    const unused = reminders.presets.filter((n) => !reminders.offsets.includes(n));

    return (
        <>
            <SettingsGroup label={t('calendar.reminders_shared')}>
                {(reminders.shared ?? []).length === 0 ? (
                    <SettingsRow title={t('calendar.reminders_shared_none')} />
                ) : (
                    (reminders.shared ?? []).map((row) => <SettingsRow key={row.id} icon={Bell} title={reminderLabel(row.offset, t)} />)
                )}
                <SettingsRow
                    title={t('calendar.reminder_mute_shared')}
                    right={
                        <SettingsSwitch
                            on={!!reminders.sharedMuted}
                            onToggle={() =>
                                router.patch(
                                    `/m/calendar/events/${eventId}/reminders`,
                                    { shared_muted: !reminders.sharedMuted },
                                    { preserveScroll: true },
                                )
                            }
                            label={t('calendar.reminder_mute_shared')}
                        />
                    }
                />
            </SettingsGroup>
            <SettingsGroup label={t('calendar.reminders_mine')}>
                <SettingsRow icon={Bell} title={t('calendar.reminder_only_you')} sub={t('calendar.reminder_only_you_hint')} />
                {reminders.offsets.length === 0 ? (
                    <SettingsRow title={t('calendar.reminders_none')} />
                ) : (
                    reminders.offsets.map((offset) => (
                        <SettingsRow
                            key={offset}
                            title={reminderLabel(offset, t)}
                            right={
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    onClick={() =>
                                        save(
                                            reminders.offsets.filter((n) => n !== offset),
                                            reminders.muted,
                                        )
                                    }
                                >
                                    {t('calendar.reminder_remove')}
                                </Button>
                            }
                        />
                    ))
                )}
                {unused.length > 0 && reminders.offsets.length < 5 && (
                    <div data-scroll-x className="flex gap-2 overflow-x-auto px-4 py-3">
                        {unused.map((offset) => (
                            <Button
                                key={offset}
                                type="button"
                                size="sm"
                                variant="outline"
                                className="shrink-0"
                                onClick={() =>
                                    save(
                                        [...reminders.offsets, offset].sort((a, b) => a - b),
                                        reminders.muted,
                                    )
                                }
                            >
                                {reminderLabel(offset, t)}
                            </Button>
                        ))}
                    </div>
                )}
                <SettingsRow
                    title={t('calendar.reminder_mute_event')}
                    right={
                        <SettingsSwitch
                            on={reminders.muted}
                            onToggle={() => save(reminders.offsets, !reminders.muted)}
                            label={t('calendar.reminder_mute_event')}
                        />
                    }
                />
            </SettingsGroup>
        </>
    );
}
