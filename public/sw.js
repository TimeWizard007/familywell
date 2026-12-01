// FamilyWell service worker — Web Push only (no offline caching; Octane serves fresh pages).
// Shows a notification when a push arrives (even with the app closed) and focuses/opens the app on tap.
// FW-003 P4: optional notification actions open a confirm page (GET never mutates). Feature-detect actions.

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (event) => event.waitUntil(self.clients.claim()));

self.addEventListener('push', (event) => {
    event.waitUntil(
        (async () => {
            let payload = {};
            try {
                payload = event.data ? event.data.json() : {};
            } catch (e) {
                payload = { body: event.data && event.data.text() };
            }
            const data = payload.data || {};
            const url = data.url || payload.url || '/dashboard';
            // Unique tag per notification (see PushAlert): every action is its own notification showing
            // exactly what happened, never collapsed into a "N new updates" count.
            const tag = payload.tag || undefined;

            const options = {
                body: payload.body || '',
                icon: payload.icon || '/icons/icon-192.png',
                badge: payload.badge || '/icons/icon-192.png',
                tag,
                data: {
                    url,
                    confirmSnooze: data.confirmSnooze || null,
                    confirmDone: data.confirmDone || null,
                    kind: data.kind || null,
                    taskId: data.taskId || null,
                    occurrenceKey: data.occurrenceKey || null,
                },
            };

            // Progressive enhancement: attach OS actions only when the browser reports support.
            const maxActions = typeof Notification !== 'undefined' && typeof Notification.maxActions === 'number' ? Notification.maxActions : 0;
            const rawActions = Array.isArray(payload.actions)
                ? payload.actions
                : Array.isArray(data.actions)
                  ? data.actions
                  : [];
            if (maxActions > 0 && rawActions.length) {
                options.actions = rawActions.slice(0, maxActions).map((a) => ({
                    action: a.action,
                    title: a.title,
                }));
            }

            await self.registration.showNotification(payload.title || 'FamilyWell', options);
        })(),
    );
});

function openUrl(url) {
    return self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((wins) => {
        for (const w of wins) {
            if ('focus' in w) {
                if ('navigate' in w) w.navigate(url);
                return w.focus();
            }
        }
        if (self.clients.openWindow) return self.clients.openWindow(url);
    });
}

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const data = event.notification.data || {};
    let url = data.url || '/dashboard';

    // Never mutate from the service worker. Action clicks open the authenticated confirm page;
    // body click keeps the original open/focus behaviour.
    if (event.action === 'snooze_15' && data.confirmSnooze) {
        url = data.confirmSnooze;
    } else if (event.action === 'mark_done' && data.confirmDone) {
        url = data.confirmDone;
    }

    event.waitUntil(openUrl(url));
});
