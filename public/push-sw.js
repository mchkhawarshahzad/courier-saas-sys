// Shows a push message and opens what it is about.
self.addEventListener('push', (e) => {
    const m = e.data ? e.data.json() : {};
    e.waitUntil(self.registration.showNotification(m.title || '', { body: m.body, tag: m.tag, data: { url: m.url } }));
});
self.addEventListener('notificationclick', (e) => {
    e.notification.close();
    const url = e.notification.data && e.notification.data.url;
    if (url && new URL(url).origin === self.location.origin) e.waitUntil(self.clients.openWindow(url));
});
