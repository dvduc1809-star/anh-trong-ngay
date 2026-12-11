/* Đăng ký service worker (nhận ảnh chia sẻ từ thư viện ảnh trên Android). Không có thì web vẫn chạy bình thường. */
if ('serviceWorker' in navigator && window.isSecureContext) {
  window.addEventListener('load', function () {
    navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(function () { /* trình duyệt chặn: bỏ qua */ });
  });
}
