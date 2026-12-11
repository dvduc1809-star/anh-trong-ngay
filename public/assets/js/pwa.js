/* Đăng ký service worker (cài web như ứng dụng, nhận ảnh chia sẻ từ thư viện ảnh Android). */
if ('serviceWorker' in navigator && window.isSecureContext) {
  window.addEventListener('load', () => { navigator.serviceWorker.register('/sw.js').catch(() => { /* trình duyệt không hỗ trợ: bỏ qua */ }); });
}
