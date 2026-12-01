import { Head, router, useForm } from '@inertiajs/react';
import { Bell } from 'lucide-react';

import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';

type Props = {
    action: string;
    taskId: number | null;
    taskTitle: string | null;
    listUrl: string | null;
    occurrenceKey: string | null;
    minutes: number;
    ok: boolean;
    reason: string | null;
    labels: { title: string; confirm: string; cancel: string; hint: string };
};

export default function ReminderConfirm({ action, taskId, taskTitle, listUrl, occurrenceKey, minutes, ok, reason, labels }: Props) {
    const t = useT();
    const form = useForm({
        action,
        task_id: taskId,
        occurrence_key: occurrenceKey,
        minutes,
    });

    const reasonText =
        reason === 'stale'
            ? t('task_reminders.snooze_stale_occurrence')
            : reason === 'forbidden'
              ? t('task_reminders.snooze_not_available')
              : reason === 'unavailable' || reason === 'missing_task' || reason === 'unknown_action'
                ? t('task_reminders.snooze_not_available')
                : null;

    return (
        <>
            <Head title={labels.title} />
            <div className="bg-background text-primary flex min-h-dvh flex-col items-center justify-center px-5 py-10">
                <div className="bg-surface-card w-full max-w-md rounded-2xl border p-6 shadow-sm">
                    <div className="mb-4 flex items-center gap-3">
                        <span className="bg-accent-subtle text-primary flex size-10 items-center justify-center rounded-full">
                            <Bell className="size-5" />
                        </span>
                        <div className="min-w-0">
                            <h1 className="text-lg font-semibold">{labels.title}</h1>
                            {taskTitle && <p className="text-muted-foreground truncate text-sm">{taskTitle}</p>}
                        </div>
                    </div>
                    <p className="text-muted-foreground mb-6 text-sm">{ok ? labels.hint : reasonText}</p>
                    <div className="flex flex-col gap-2">
                        {ok && taskId ? (
                            <Button
                                type="button"
                                className="min-h-11 w-full"
                                disabled={form.processing}
                                data-testid="remind-action-confirm"
                                onClick={() => form.post('/m/task-reminders/action')}
                            >
                                {labels.confirm}
                            </Button>
                        ) : null}
                        <Button
                            type="button"
                            variant="outline"
                            className="min-h-11 w-full"
                            data-testid="remind-action-cancel"
                            onClick={() => router.visit(listUrl || '/m/tasks')}
                        >
                            {labels.cancel}
                        </Button>
                    </div>
                </div>
            </div>
        </>
    );
}
