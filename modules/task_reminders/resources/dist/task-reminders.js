// Pre-built module frontend (shell runtime). Slots:
//   - task.editor.fields : Reminder row / picker (simple + advanced + snooze)
//   - task.row.badges    : bell when a reminder is set
// Persist via onPatch → tasks endpoint → task.saved. Family send_hour via PATCH /m/task-reminders/settings.
const { React, registerSlot, useT } = window.Familywell;
const h = React.createElement;

const PRESETS = [0, 5, 15, 30, 60, 120, 1440, 10080];
const MAX = 43200;
// Latest snooze for this page load, so the settings row can show a snooze started in the open sheet.
const snoozeCache = {};
let focusReminderRow = false;

function snoozeFor(task) {
    if (task && task.id != null && snoozeCache[task.id]) return snoozeCache[task.id];
    return (task && task.reminder_snooze) || {};
}
const REPEAT_EVERY_PRESETS = [5, 10, 15, 30, 60, 120];
const OVERDUE_EVERY_PRESETS = [5, 10, 15, 30, 60];

function offsetLabel(t, n) {
    if (n === null || n === undefined) return t('task_reminders.off');
    if (n === 0) return t('task_reminders.at_due');
    if (n < 60) return t('task_reminders.n_minutes', { count: n });
    if (n < 1440) return t('task_reminders.n_hours', { count: n / 60 });
    if (n % 10080 === 0) return t('task_reminders.n_weeks', { count: n / 10080 });
    if (n % 1440 === 0) return t('task_reminders.n_days', { count: n / 1440 });
    return t('task_reminders.n_minutes', { count: n });
}

function padHour(hr) {
    return String(hr).padStart(2, '0') + ':00';
}

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

function xsrf() {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

function saveHour(hour, onDone) {
    fetch('/m/task-reminders/settings', {
        method: 'PATCH',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrf(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: JSON.stringify({ send_hour: hour }),
    }).then(() => onDone && onDone(hour));
}

async function snoozeRequest(method, taskId, body) {
    const res = await fetch(`/m/task-reminders/tasks/${taskId}/snooze`, {
        method,
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-XSRF-TOKEN': xsrf(),
            'X-CSRF-TOKEN': csrf(),
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    if (res.status === 401 || res.status === 419) {
        return { ok: false, reason: 'session' };
    }
    if (res.status === 422) {
        const json = await res.json().catch(() => ({}));
        return { ok: false, reason: 'stale', errors: json.errors };
    }
    if (!res.ok) return { ok: false, reason: 'error' };
    return { ok: true, json: await res.json() };
}

function formatWake(iso, locale) {
    if (!iso) return '';
    try {
        return new Date(iso).toLocaleString(locale || undefined, { weekday: 'short', hour: 'numeric', minute: '2-digit' });
    } catch {
        return iso;
    }
}

function scheduleLines(t, cfg) {
    const lines = [];
    const offset = cfg.offset;
    const every = cfg.repeatEvery;
    const max = cfg.repeatMax;
    const atDue = cfg.notifyAtDue;
    const overdueEvery = cfg.overdueEvery;
    const overdueMax = cfg.overdueMax;

    if (offset === null || offset === undefined) return [t('task_reminders.off')];
    if (offset > 0) {
        if (every && max > 1) {
            lines.push(t('task_reminders.preview_pre_repeat', { when: offsetLabel(t, offset), every, max }));
        } else {
            lines.push(t('task_reminders.preview_pre', { when: offsetLabel(t, offset) }));
        }
    }
    if (atDue || offset === 0) lines.push(t('task_reminders.preview_due'));
    if (overdueEvery && overdueMax > 0) {
        lines.push(t('task_reminders.preview_overdue', { every: overdueEvery, max: overdueMax }));
    }
    return lines.length ? lines : [t('task_reminders.off')];
}

const BELL = (cls) =>
    h(
        'svg',
        {
            viewBox: '0 0 24 24',
            fill: 'none',
            stroke: 'currentColor',
            strokeWidth: 2,
            strokeLinecap: 'round',
            strokeLinejoin: 'round',
            className: cls,
            'aria-hidden': true,
        },
        h('path', { d: 'M10.268 21a2 2 0 0 0 3.464 0' }),
        h('path', { d: 'M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326' }),
    );
const CHEVRON = h(
    'svg',
    {
        viewBox: '0 0 24 24',
        fill: 'none',
        stroke: 'currentColor',
        strokeWidth: 2,
        strokeLinecap: 'round',
        strokeLinejoin: 'round',
        className: 'text-muted-foreground size-5 shrink-0',
        'aria-hidden': true,
    },
    h('path', { d: 'm9 18 6-6-6-6' }),
);
function SnoozePanel({ task, onSnooze }) {
    const t = useT();
    const snooze = task.reminder_snooze || {};
    const [busy, setBusy] = React.useState(false);
    const [error, setError] = React.useState(null);
    const durations = snooze.durations || [5, 10, 15, 30, 60];
    const def = snooze.default_duration || 15;
    if (!task.id || (!snooze.can_snooze && !snooze.active && !snooze.can_cancel)) return null;

    const run = async (fn) => {
        setBusy(true);
        setError(null);
        const result = await fn();
        setBusy(false);
        if (!result.ok) {
            setError(
                result.reason === 'session'
                    ? t('task_reminders.snooze_session')
                    : result.reason === 'stale'
                      ? t('task_reminders.snooze_stale_occurrence')
                      : t('task_reminders.snooze_error'),
            );
            return;
        }
        if (task.id != null && result.json?.reminder_snooze) snoozeCache[task.id] = result.json.reminder_snooze;
        if (onSnooze && result.json?.reminder_snooze) onSnooze(result.json.reminder_snooze);
    };

    const ordered = [...durations].map(Number).sort((a, b) => a - b);
    const current = Number(snooze.duration_minutes);
    const snoozeChip = (m) => {
        const isCurrent = !!snooze.active && m === current;
        const isDefault = m === Number(def);
        // Idle default is a stronger outline, not the filled "this snooze is on" chip.
        const tone = isCurrent
            ? 'border border-primary bg-accent-strong text-accent-strong-foreground hover:bg-accent-strong/90'
            : isDefault && !snooze.active
              ? 'border-2 border-primary bg-surface-card text-primary hover:bg-surface'
              : 'border border-border bg-surface-card text-primary hover:bg-surface';
        return h(
            'button',
            {
                key: m,
                type: 'button',
                disabled: busy || !snooze.can_snooze,
                'data-testid': !snooze.active && isDefault ? 'snooze-default' : 'snooze-' + m,
                'aria-pressed': isCurrent,
                onClick: () =>
                    run(() =>
                        snoozeRequest('POST', task.id, {
                            minutes: m,
                            occurrence_key: snooze.occurrence_key,
                        }),
                    ),
                className:
                    'inline-flex min-h-11 min-w-11 max-w-full items-center rounded-full px-3 text-left text-sm font-semibold whitespace-normal transition-colors focus-visible:ring-ring focus-visible:ring-offset-background focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-hidden active:opacity-80 disabled:opacity-50 ' +
                    tone,
            },
            t('task_reminders.snooze_in', { minutes: m }),
        );
    };

    return h(
        'section',
        { className: 'border-border flex flex-col gap-2 border-t pt-4', 'data-testid': 'reminder-snooze' },
        h(
            'h3',
            { className: 'text-muted-foreground px-1 font-mono text-xs font-semibold tracking-[0.12em] uppercase' },
            t('task_reminders.snooze'),
        ),
        h(
            'div',
            { className: 'bg-surface-card flex flex-col gap-3 rounded-2xl border px-4 py-3' },
            snooze.active
                ? h('p', { className: 'text-primary text-sm font-semibold' }, t('task_reminders.snooze_until', { when: formatWake(snooze.until_at) }))
                : h('p', { className: 'text-muted-foreground text-sm' }, t('task_reminders.snooze_hint')),
            h(
                'div',
                { role: 'group', 'aria-label': t('task_reminders.snooze'), className: 'flex flex-wrap gap-2' },
                ordered.map(snoozeChip),
            ),
            snooze.active &&
                h(
                    'button',
                    {
                        type: 'button',
                        disabled: busy || !snooze.can_cancel,
                        'data-testid': 'snooze-cancel',
                        onClick: () =>
                            run(() =>
                                snoozeRequest('DELETE', task.id, {
                                    occurrence_key: snooze.occurrence_key,
                                }),
                            ),
                        className:
                            'border-border text-primary hover:bg-surface focus-visible:ring-ring focus-visible:ring-offset-background inline-flex min-h-11 w-full items-center justify-center rounded-full border px-4 text-sm font-semibold transition-colors focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-hidden active:opacity-80 disabled:opacity-50',
                    },
                    t('task_reminders.snooze_cancel'),
                ),
        ),
        error && h('p', { role: 'alert', className: 'text-destructive px-1 text-sm' }, error),
    );
}

function ReminderPicker({ task, onPatch }) {
    const t = useT();
    const raw = task.remind_offset_minutes;
    const val = raw === null || raw === undefined ? null : Number(raw);
    const custom = val !== null && !PRESETS.includes(val);
    const [editing, setEditing] = React.useState(custom);
    // Held open after a custom value is committed, so the field stays selected and Tab can leave it.
    const [customHeld, setCustomHeld] = React.useState(custom);
    const [customMin, setCustomMin] = React.useState(custom ? String(val) : '45');
    const customRef = React.useRef(null);
    const focusCustom = React.useRef(false);
    const [hour, setHour] = React.useState(Number(task.remind_send_hour ?? 9));
    const [advancedOpen, setAdvancedOpen] = React.useState(
        !!(task.remind_repeat_every_minutes || task.remind_overdue_every_minutes || (task.remind_notify_at_due && val > 0)),
    );
    const [notifyAtDue, setNotifyAtDue] = React.useState(!!task.remind_notify_at_due || val === 0);
    const [repeatEvery, setRepeatEvery] = React.useState(task.remind_repeat_every_minutes ?? '');
    const [repeatMax, setRepeatMax] = React.useState(Number(task.remind_repeat_max ?? 1));
    const [overdueEvery, setOverdueEvery] = React.useState(task.remind_overdue_every_minutes ?? '');
    const [overdueMax, setOverdueMax] = React.useState(Number(task.remind_overdue_max ?? 0));
    const [snoozeState, setSnoozeState] = React.useState(() => snoozeFor(task));
    const timed = !!task.dueTime;

    React.useEffect(() => {
        setSnoozeState(snoozeFor(task));
    }, [task.reminder_snooze]);

    const showCustom = editing || customHeld || custom;
    React.useEffect(() => {
        if (focusCustom.current && customRef.current) {
            focusCustom.current = false;
            customRef.current.focus();
        }
    }, [showCustom]);

    const patchSimple = (n) => {
        setEditing(false);
        setCustomHeld(false);
        onPatch({ remind_offset_minutes: n });
        if (n === 0) setNotifyAtDue(true);
        if (n === null) setAdvancedOpen(false);
    };

    const patchAdvanced = (partial) => {
        const nextOffset = partial.offset !== undefined ? partial.offset : val;
        if (nextOffset === null || nextOffset === undefined) return;
        const nextNotify = partial.notifyAtDue !== undefined ? partial.notifyAtDue : notifyAtDue;
        const nextRepeatEvery = partial.repeatEvery !== undefined ? partial.repeatEvery : repeatEvery;
        const nextRepeatMax = partial.repeatMax !== undefined ? partial.repeatMax : repeatMax;
        const nextOverdueEvery = partial.overdueEvery !== undefined ? partial.overdueEvery : overdueEvery;
        const nextOverdueMax = partial.overdueMax !== undefined ? partial.overdueMax : overdueMax;
        onPatch({
            remind_offset_minutes: nextOffset,
            remind_advanced: true,
            remind_notify_at_due: nextOffset === 0 ? true : !!nextNotify,
            remind_repeat_every_minutes: nextOffset === 0 || nextRepeatEvery === '' ? null : Number(nextRepeatEvery),
            remind_repeat_max: nextOffset === 0 || nextRepeatEvery === '' ? 1 : Math.max(1, Number(nextRepeatMax) || 1),
            remind_overdue_every_minutes: nextOverdueEvery === '' || !nextOverdueMax ? null : Number(nextOverdueEvery),
            remind_overdue_max: nextOverdueEvery === '' ? 0 : Math.max(0, Number(nextOverdueMax) || 0),
        });
    };

    const chipCls = (on) =>
        'inline-flex min-h-11 min-w-11 max-w-full items-center rounded-full border px-3 text-left text-sm font-semibold whitespace-normal transition-colors focus-visible:ring-ring focus-visible:ring-offset-background focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-hidden active:opacity-80 ' +
        (on
            ? 'border-primary bg-accent-strong text-accent-strong-foreground hover:bg-accent-strong/90'
            : 'border-border bg-surface-card text-primary hover:bg-surface');

    const choice = (key, label, on, onClick) =>
        h(
            'button',
            {
                key: String(key),
                type: 'button',
                onClick,
                'aria-pressed': on,
                className: chipCls(on),
            },
            label,
        );

    const preview = scheduleLines(t, {
        offset: val,
        repeatEvery: repeatEvery === '' ? null : Number(repeatEvery),
        repeatMax,
        notifyAtDue: val === 0 ? true : notifyAtDue,
        overdueEvery: overdueEvery === '' ? null : Number(overdueEvery),
        overdueMax,
    });

    return h(
        'div',
        { className: 'flex flex-col gap-4', 'data-testid': 'reminder-picker' },
        h(
            'div',
            {
                role: 'group',
                'aria-label': t('task_reminders.remind'),
                className: 'flex flex-wrap gap-2',
            },
            choice('off', t('task_reminders.off'), val === null && !editing, () => patchSimple(null)),
            PRESETS.map((n) => choice(n, offsetLabel(t, n), n === val && !showCustom, () => patchSimple(n))),
            choice('custom', t('task_reminders.custom'), showCustom, () => {
                focusCustom.current = true;
                setEditing(true);
                setCustomHeld(true);
            }),
        ),
        showCustom &&
            h(
                'div',
                { className: 'flex flex-col gap-2 px-1' },
                h('label', { className: 'text-muted-foreground text-sm' }, t('task_reminders.custom_minutes')),
                h('p', { className: 'text-muted-foreground text-sm' }, t('task_reminders.custom_hint')),
                h('input', {
                    type: 'number',
                    min: 0,
                    max: MAX,
                    value: customMin,
                    'data-testid': 'reminder-custom',
                    ref: customRef,
                    onChange: (e) => setCustomMin(e.target.value),
                    onBlur: () => {
                        const n = Math.max(0, Math.min(MAX, parseInt(customMin, 10) || 0));
                        setCustomMin(String(n));
                        // A preset number belongs to that chip. Any other value stays in this field.
                        setCustomHeld(!PRESETS.includes(n));
                        setEditing(false);
                        onPatch({ remind_offset_minutes: n });
                        if (n === 0) setNotifyAtDue(true);
                    },
                    className:
                        'border-border bg-surface-card text-primary focus-visible:ring-ring focus-visible:ring-offset-background min-h-11 rounded-xl border px-3 text-base focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-hidden',
                }),
            ),
        val !== null &&
            h(
                'div',
                { className: 'bg-surface-card flex flex-col gap-1.5 rounded-2xl border px-4 py-3', 'data-testid': 'reminder-preview' },
                h(
                    'p',
                    { className: 'text-muted-foreground font-mono text-xs font-semibold tracking-[0.12em] uppercase' },
                    t('task_reminders.preview'),
                ),
                h(
                    'div',
                    { className: 'flex flex-col gap-0.5' },
                    preview.map((line, i) => h('p', { key: i, className: 'text-primary text-sm leading-5' }, line)),
                ),
            ),
        val !== null &&
            h(
                'div',
                { className: 'overflow-hidden rounded-2xl border' },
                h(
                    'button',
                    {
                        type: 'button',
                        'data-testid': 'reminder-advanced-toggle',
                        'aria-expanded': advancedOpen,
                        onClick: () => setAdvancedOpen((o) => !o),
                        className:
                            'bg-surface-card hover:bg-surface focus-visible:ring-ring focus-visible:ring-offset-background flex min-h-11 w-full items-center gap-2 px-4 py-3 text-left focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:outline-hidden',
                    },
                    h('span', { className: 'text-primary min-w-0 flex-1 text-base font-semibold' }, t('task_reminders.advanced')),
                    h('span', { className: 'text-muted-foreground text-sm' }, advancedOpen ? '▾' : '▸'),
                ),
                advancedOpen &&
                    h(
                        'div',
                        { className: 'border-border flex flex-col gap-4 border-t px-4 py-4', 'data-testid': 'reminder-advanced' },
                        val > 0 &&
                            h(
                                'label',
                                { className: 'flex min-h-11 items-center justify-between gap-3' },
                                h('span', { className: 'text-primary text-sm' }, t('task_reminders.notify_at_due')),
                                h('input', {
                                    type: 'checkbox',
                                    checked: !!notifyAtDue,
                                    'data-testid': 'remind-notify-at-due',
                                    onChange: (e) => {
                                        setNotifyAtDue(e.target.checked);
                                        patchAdvanced({ notifyAtDue: e.target.checked });
                                    },
                                    className: 'size-5',
                                }),
                            ),
                        val > 0 &&
                            h(
                                'div',
                                { className: 'flex flex-col gap-2' },
                                h('label', { className: 'text-muted-foreground text-sm' }, t('task_reminders.repeat_every')),
                                h(
                                    'select',
                                    {
                                        value: repeatEvery === '' || repeatEvery === null ? '' : String(repeatEvery),
                                        'data-testid': 'remind-repeat-every',
                                        onChange: (e) => {
                                            const v = e.target.value;
                                            setRepeatEvery(v);
                                            if (v && repeatMax < 2) setRepeatMax(2);
                                            patchAdvanced({
                                                repeatEvery: v,
                                                repeatMax: v ? Math.max(2, repeatMax) : 1,
                                            });
                                        },
                                        className: 'border-border bg-surface text-primary min-h-11 rounded-xl border px-3 text-base',
                                    },
                                    h('option', { value: '' }, t('task_reminders.repeat_off')),
                                    REPEAT_EVERY_PRESETS.map((n) => h('option', { key: n, value: n }, t('task_reminders.every_minutes', { count: n }))),
                                ),
                                repeatEvery !== '' &&
                                    h(
                                        'label',
                                        { className: 'flex items-center justify-between gap-3' },
                                        h('span', { className: 'text-muted-foreground text-sm' }, t('task_reminders.repeat_max')),
                                        h('input', {
                                            type: 'number',
                                            min: 1,
                                            max: 20,
                                            value: repeatMax,
                                            'data-testid': 'remind-repeat-max',
                                            onChange: (e) => {
                                                const n = Math.max(1, Math.min(20, parseInt(e.target.value, 10) || 1));
                                                setRepeatMax(n);
                                                patchAdvanced({ repeatMax: n });
                                            },
                                            className: 'border-border bg-surface text-primary min-h-11 w-20 rounded-xl border px-2 text-base',
                                        }),
                                    ),
                            ),
                        h(
                            'div',
                            { className: 'flex flex-col gap-2' },
                            h('label', { className: 'text-muted-foreground text-sm' }, t('task_reminders.overdue_every')),
                            h(
                                'select',
                                {
                                    value: overdueEvery === '' || overdueEvery === null ? '' : String(overdueEvery),
                                    'data-testid': 'remind-overdue-every',
                                    onChange: (e) => {
                                        const v = e.target.value;
                                        setOverdueEvery(v);
                                        const max = v ? Math.max(1, overdueMax || 1) : 0;
                                        if (v && overdueMax < 1) setOverdueMax(1);
                                        if (!v) setOverdueMax(0);
                                        patchAdvanced({ overdueEvery: v, overdueMax: max });
                                    },
                                    className: 'border-border bg-surface text-primary min-h-11 rounded-xl border px-3 text-base',
                                },
                                h('option', { value: '' }, t('task_reminders.overdue_off')),
                                OVERDUE_EVERY_PRESETS.map((n) => h('option', { key: n, value: n }, t('task_reminders.every_minutes', { count: n }))),
                            ),
                            overdueEvery !== '' &&
                                h(
                                    'label',
                                    { className: 'flex items-center justify-between gap-3' },
                                    h('span', { className: 'text-muted-foreground text-sm' }, t('task_reminders.overdue_max')),
                                    h('input', {
                                        type: 'number',
                                        min: 1,
                                        max: 20,
                                        value: overdueMax || 1,
                                        'data-testid': 'remind-overdue-max',
                                        onChange: (e) => {
                                            const n = Math.max(1, Math.min(20, parseInt(e.target.value, 10) || 1));
                                            setOverdueMax(n);
                                            patchAdvanced({ overdueMax: n });
                                        },
                                        className: 'border-border bg-surface text-primary min-h-11 w-20 rounded-xl border px-2 text-base',
                                    }),
                                ),
                        ),
                    ),
            ),
        !timed &&
            val !== null &&
            h(
                'section',
                { className: 'flex flex-col gap-2' },
                h(
                    'h3',
                    { className: 'text-muted-foreground px-1 font-mono text-xs font-semibold tracking-[0.12em] uppercase' },
                    t('task_reminders.send_hour'),
                ),
                h(
                    'div',
                    { className: 'bg-surface-card flex items-center gap-3 rounded-2xl border px-4 py-3' },
                    h('span', { className: 'text-primary min-w-0 flex-1 text-base' }, t('task_reminders.send_hour_hint')),
                    h(
                        'select',
                        {
                            value: hour,
                            'aria-label': t('task_reminders.send_hour'),
                            'data-testid': 'reminder-send-hour',
                            onChange: (e) => {
                                const next = Number(e.target.value);
                                setHour(next);
                                onPatch({ remind_send_hour: next });
                                saveHour(next);
                            },
                            className: 'border-border bg-surface text-primary min-h-11 rounded-lg border px-2 text-base font-semibold',
                        },
                        Array.from({ length: 24 }, (_, i) => h('option', { key: i, value: i }, padHour(i))),
                    ),
                ),
            ),
        h(SnoozePanel, {
            task: { ...task, reminder_snooze: snoozeState || task.reminder_snooze },
            onSnooze: (next) => setSnoozeState(next),
        }),
    );
}

function ReminderRow({ className, onPush, body }) {
    const t = useT();
    const ref = React.useRef(null);
    React.useEffect(() => {
        if (!focusReminderRow) return;
        focusReminderRow = false;
        const node = ref.current;
        setTimeout(() => node?.focus(), 0);
    }, []);
    return h(
        'button',
        {
            type: 'button',
            ref,
            'data-testid': 'reminder-field',
            className,
            onClick: () => {
                focusReminderRow = true;
                onPush({ aside: t('task_reminders.remind'), render: (ctx) => h(ReminderPicker, ctx) });
            },
        },
        ...body,
    );
}

function ReminderField(props) {
    const t = useT();
    const task = props.task || {};
    const onPatch = props.onPatch;
    const raw = task.remind_offset_minutes;
    const val = raw === null || raw === undefined ? null : Number(raw);
    const [local, setLocal] = React.useState(val);
    const snooze = snoozeFor(task);

    React.useEffect(() => {
        setLocal(val);
    }, [val]);

    function pick(n) {
        setLocal(n);
        if (onPatch) onPatch({ remind_offset_minutes: n });
    }

    const reminderLabel = offsetLabel(t, local);
    const snoozeLine =
        snooze.active && snooze.until_at ? t('task_reminders.snooze_short', { when: formatWake(snooze.until_at) }) : null;
    const valueLabel = snoozeLine
        ? h(
              'span',
              { className: 'flex min-w-0 max-w-[62%] flex-col items-end text-right' },
              h('span', { className: 'text-primary text-base font-semibold whitespace-normal' }, reminderLabel),
              h('span', { className: 'text-muted-foreground text-xs whitespace-normal' }, snoozeLine),
          )
        : reminderLabel;

    if (props.variant === 'row') {
        const body = [
            BELL('text-primary size-5 shrink-0'),
            h('span', { key: 'k', className: 'text-primary min-w-0 flex-1 truncate text-[17px]' }, t('task_reminders.remind')),
            h(
                'span',
                { key: 'v', className: snoozeLine ? 'min-w-0' : 'text-primary shrink-0 text-base font-semibold' },
                valueLabel,
            ),
            CHEVRON,
        ];
        const cls = 'order-2 relative flex min-h-14 w-full items-center gap-3.5 border-b px-4 py-3 text-left last:border-b-0';
        if (props.push) {
            return h(ReminderRow, { className: cls, onPush: props.push, body });
        }
        return h(
            'label',
            { 'data-testid': 'reminder-field', className: cls },
            ...body,
            h(
                'select',
                {
                    value: local === null ? '' : String(local),
                    onChange: (e) => pick(e.target.value === '' ? null : Number(e.target.value)),
                    'aria-label': t('task_reminders.remind'),
                    className: 'absolute inset-0 size-full cursor-pointer opacity-0',
                },
                h('option', { value: '' }, t('task_reminders.off')),
                PRESETS.map((n) => h('option', { key: n, value: n }, offsetLabel(t, n))),
            ),
        );
    }

    return h(
        'div',
        { className: 'grid gap-2', 'data-testid': 'reminder-field' },
        h('label', { className: 'text-muted-foreground text-xs font-semibold tracking-widest uppercase' }, t('task_reminders.remind')),
        h(
            'div',
            { className: 'flex flex-wrap gap-2', 'data-scroll-x': true },
            h(
                'button',
                {
                    type: 'button',
                    onClick: () => pick(null),
                    className:
                        'rounded-full border px-3 py-1.5 text-sm transition-colors ' +
                        (local === null ? 'border-primary bg-accent-strong text-accent-strong-foreground' : 'border-border text-primary'),
                },
                t('task_reminders.off'),
            ),
            PRESETS.map((n) =>
                h(
                    'button',
                    {
                        key: n,
                        type: 'button',
                        onClick: () => pick(n),
                        className:
                            'rounded-full border px-3 py-1.5 text-sm transition-colors ' +
                            (local === n ? 'border-primary bg-accent-strong text-accent-strong-foreground' : 'border-border text-primary'),
                    },
                    offsetLabel(t, n),
                ),
            ),
        ),
    );
}

function ReminderBadge(props) {
    const t = useT();
    const task = props.task || {};
    if (task.remind_offset_minutes === null || task.remind_offset_minutes === undefined) return null;
    return h(
        'span',
        {
            'data-testid': 'reminder-badge',
            className: 'text-muted-foreground shrink-0',
            title: offsetLabel(t, Number(task.remind_offset_minutes)),
        },
        BELL('size-3.5'),
    );
}

registerSlot('task.editor.fields', ReminderField);
registerSlot('task.row.badges', ReminderBadge);
