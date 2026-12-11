/* Service worker của Ảnh Trong Ngày.
   Hiện chỉ làm một việc: nhận ảnh khách chia sẻ từ thư viện ảnh (Web Share Target, Android) — cất tạm vào
   Cache "share-inbox" rồi mở trang đặt in, trang này tự lấy ảnh ra và tải lên như ảnh chọn bình thường.
   Không cache trang hay dữ liệu đơn (tránh khách thấy giá / trạng thái cũ). Giai đoạn 8 thêm Web Push vào đây. */
const INBOX = 'share-inbox';
const MAX_FILES = 200;

self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));

self.addEventListener('fetch', (event) => {
  const url = new URL(event.request.url);
  if (event.request.method !== 'POST' || url.origin !== self.location.origin || url.pathname !== '/chia-se') return;
  event.respondWith((async () => {
    try {
      const form = await event.request.formData();
      const files = form.getAll('photos').filter((f) => f && typeof f === 'object' && f.size > 0).slice(0, MAX_FILES);
      const cache = await caches.open(INBOX);
      await Promise.all((await cache.keys()).map((k) => cache.delete(k)));
      await Promise.all(files.map((f, i) => cache.put('/share-inbox/' + Date.now() + '-' + i, new Response(f, {
        headers: { 'Content-Type': f.type || 'application/octet-stream', 'X-Name': encodeURIComponent(f.name || 'anh.jpg') }
      }))));
    } catch (e) {
      /* không đọc được ảnh chia sẻ: vẫn mở trang đặt in */
    }
    return Response.redirect('/dat-in?share=1', 303);
  })());
});
