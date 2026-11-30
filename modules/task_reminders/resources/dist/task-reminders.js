// Pre-built module frontend (shell runtime). Slots:
//   - task.editor.fields : Reminder row / picker (offset before due)
//   - task.row.badges    : bell when a reminder is set
// Persist via onPatch → tasks endpoint → task.saved. Family send_hour via PATCH /m/task-reminders/settings.
const { React, registerSlot, useT } = window.Familywell;
const h = React.createElement;

const PRESETS = [0, 5, 15, 30, 60, 120, 1440, 10080];
const MAX = 43200;

function offsetLabel(t, n) {
    if (n === null || n === undefined) return t('task_reminders.off');
    if (n === 0) return t('task_reminders.at_due');
    if (n < 60) return t('task_reminders.n_minutes', { count: n });
    if (n < 1440) return t('task_reminders.n_hours', { count: n / 60 });
    if (n % 10080 === 0) return t('task_reminders.n_weeks', { count: n / 10080 });
    if (n % 1440 === 0) return t('task_reminders.n_days', { count: n / 1440 });
    return t('task_reminders.n_minutes', { count: n });
}

function padHour(h) {
    return String(h).padStart(2, '0') + ':00';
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
const CHECK = h(
    'span',
    { className: 'bg-primary text-primary-foreground flex size-6 shrink-0 items-center justify-center rounded-full' },
    h(
        'svg',
        {
            viewBox: '0 0 24 24',
            fill: 'none',
            stroke: 'currentColor',
            strokeWidth: 3,
            strokeLinecap: 'round',
            strokeLinejoin: 'round',
            className: 'size-3.5',
            'aria-hidden': true,
        },
        h('path', { d: 'M20 6 9 17l-5-5' }),
    ),
);

function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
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

// Full picker (pushed into the task sheet): Off + presets + Custom, and the family date-only hour.
function ReminderPicker({ task, onPatch }) {
    const t = useT();
    const raw = task.remind_offset_minutes;
    const val = raw === null || raw === undefined ? null : Number(raw);
    const custom = val !== null && !PRESETS.includes(val);
    const [editing, setEditing] = React.useState(custom);
    const [customMin, setCustomMin] = React.useState(custom ? String(val) : '45');
    const [hour, setHour] = React.useState(Number(task.remind_send_hour ?? 9));
    const timed = !!task.dueTime;

    const pick = (n) => {
        setEditing(false);
        onPatch({ remind_offset_minutes: n });
    };

    const row = (n, label) => {
        const on = n === val && !editing;
        return h(
            'button',
            {
                key: String(n),
                type: 'button',
                onClick: () => pick(n),
                'aria-pressed': on,
                className: 'flex min-h-12 w-full items-center gap-2 border-b px-4 py-3 text-left last:border-b-0',
            },
            h('span', { className: 'text-primary shrink-0 text-base ' + (on ? 'font-bold' : '') }, label),
            h('span', { className: 'min-w-0 flex-1' }),
            on && CHECK,
        );
    };

    const hint =
        val === null
            ? null
            : timed
              ? t('task_reminders.hint_timed', { when: offsetLabel(t, val) })
              : t('task_reminders.hint_date', { when: offsetLabel(t, val), time: padHour(hour) });

    return h(
        'div',
        { className: 'flex flex-col gap-5', 'data-testid': 'reminder-picker' },
        h(
            'div',
            { className: 'bg-surface-card overflow-hidden rounded-2xl border' },
            row(null, t('task_reminders.off')),
            PRESETS.map((n) => row(n, offsetLabel(t, n))),
            h(
                'button',
                {
                    type: 'button',
                    onClick: () => setEditing(true),
                    'aria-pressed': editing,
                    className: 'flex min-h-12 w-full items-center gap-2 border-b px-4 py-3 text-left last:border-b-0',
                },
                h('span', { className: 'text-primary shrink-0 text-base ' + (editing ? 'font-bold' : '') }, t('task_reminders.custom')),
                h('span', { className: 'text-muted-foreground min-w-0 flex-1 truncate text-sm' }, t('task_reminders.custom_hint')),
                editing && CHECK,
            ),
        ),
        editing &&
            h(
                'div',
                { className: 'flex flex-col gap-2 px-1' },
                h('label', { className: 'text-muted-foreground text-sm' }, t('task_reminders.custom_minutes')),
                h('input', {
                    type: 'number',
                    min: 0,
                    max: MAX,
                    value: customMin,
                    'data-testid': 'reminder-custom',
                    onChange: (e) => setCustomMin(e.target.value),
                    onBlur: () => {
                        const n = Math.max(0, Math.min(MAX, parseInt(customMin, 10) || 0));
                        setCustomMin(String(n));
                        onPatch({ remind_offset_minutes: n });
                    },
                    className: 'border-border bg-surface-card text-primary rounded-xl border px-3 py-2 text-base',
                }),
            ),
        hint && h('p', { className: 'text-muted-foreground px-1 text-sm' }, hint),
        !timed &&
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
                            className: 'border-border bg-surface text-primary rounded-lg border px-2 py-1.5 text-base font-semibold',
                        },
                        Array.from({ length: 24 }, (_, i) => h('option', { key: i, value: i }, padHour(i))),
                    ),
                ),
            ),
    );
}

function ReminderField(props) {
    const t = useT();
    const task = props.task || {};
    const onPatch = props.onPatch;
    const raw = task.remind_offset_minutes;
    const val = raw === null || raw === undefined ? null : Number(raw);
    const [local, setLocal] = React.useState(val);

    React.useEffect(() => {
        setLocal(val);
    }, [val]);

    function pick(n) {
        setLocal(n);
        if (onPatch) onPatch({ remind_offset_minutes: n });
    }

    if (props.variant === 'row') {
        const body = [
            BELL('text-primary size-5 shrink-0'),
            h('span', { key: 'k', className: 'text-primary min-w-0 flex-1 truncate text-[17px]' }, t('task_reminders.remind')),
            h('span', { key: 'v', className: 'text-primary shrink-0 text-base font-semibold' }, offsetLabel(t, local)),
            CHEVRON,
        ];
        const cls = 'order-2 relative flex min-h-14 w-full items-center gap-3.5 border-b px-4 py-3 text-left last:border-b-0';
        if (props.push) {
            return h(
                'button',
                {
                    type: 'button',
                    'data-testid': 'reminder-field',
                    className: cls,
                    onClick: () => props.push({ aside: t('task_reminders.remind'), render: (ctx) => h(ReminderPicker, ctx) }),
                },
                ...body,
            );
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
