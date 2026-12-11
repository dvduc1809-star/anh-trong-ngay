/*
 * Service worker tối giản để trình duyệt cho cài web như ứng dụng (PWA) và nhận ảnh chia sẻ từ thư viện (Android).
 * Không lưu đệm trang (tránh hiện dữ liệu đơn cũ); giai đoạn sau thêm nhận thông báo đẩy (Web Push).
 */
self.addEventListener('install', () => self.skipWaiting());
self.addEventListener('activate', (e) => e.waitUntil(self.clients.claim()));
self.addEventListener('fetch', () => { /* để trình duyệt tự xử lý như bình thường */ });
