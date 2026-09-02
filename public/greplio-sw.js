self.addEventListener('push', function (event) {
  let data = {};
  try {
    data = event.data ? event.data.json() : {};
  } catch (err) {
    data = {};
  }
  const title = data.title || 'Greplio';
  const options = {
    body: data.body || '',
    data: { actionUrl: typeof data.action_url === 'string' ? data.action_url : '', deliveryId: data.delivery_id || null },
    icon: '/images/favicon.ico'
  };
  event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', function (event) {
  event.notification.close();
  const actionUrl = event.notification.data && event.notification.data.actionUrl;
  const target = (typeof actionUrl === 'string' && actionUrl.startsWith('/'))
    ? actionUrl
    : '/dashboard';
  event.waitUntil(clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
    for (const client of list) {
      if ('focus' in client) {
        client.navigate(target);
        return client.focus();
      }
    }
    return clients.openWindow(target);
  }));
});
