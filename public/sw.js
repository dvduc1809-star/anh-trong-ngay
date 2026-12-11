/*
 * Service worker: cho cài web như ứng dụng (PWA), nhận ảnh chia sẻ từ thư viện (Android) và nhận thông báo đẩy (Web Push, SPEC 10.1).
 * Không lưu đệm trang (tránh hiện dữ liệu đơn cũ).
 */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));
self.addEventListener('fetch', () => { /* để trình duyệt tự xử lý như bình thường */ });

/* Tin đẩy từ máy chủ: {title, body, url, tag} (đã được giải mã bởi trình duyệt) */
self.addEventListener('push', (e) => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (err) { d = { body: e.data ? e.data.text() : '' }; }
  const opts = { body: d.body || '', icon: '/assets/img/icon-192.png', badge: '/assets/img/icon-192.png', data: { url: d.url || '/' } };
  if (d.tag) { opts.tag = d.tag; opts.renotify = true; }
  e.waitUntil(self.registration.showNotification(d.title || 'Ảnh Trong Ngày', opts));
});

/* Bấm vào thông báo: mở (hoặc chuyển tới) trang theo dõi đơn — chỉ đường dẫn trong cùng trang web */
self.addEventListener('notificationclick', (e) => {
  e.notification.close();
  let url = new URL('/', self.location.origin).href;
  try {
    const u = new URL((e.notification.data && e.notification.data.url) || '/', self.location.origin);
    if (u.origin === self.location.origin) url = u.href;
  } catch (err) { /* giữ trang chủ */ }
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
    for (const c of list) if (c.url === url && 'focus' in c) return c.focus();
    return self.clients.openWindow(url);
  }));
});
