/* Admin › Thông báo: hỏi lại trước thao tác khó đảo ngược; gửi thử Web Push tới chính trình duyệt đang mở. */
(function () {
  'use strict';
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-confirm]');
    if (b && !window.confirm(b.getAttribute('data-confirm'))) e.preventDefault();
  });

  var btn = document.getElementById('pushSelfTest');
  if (!btn) return;
  var msg = document.getElementById('pushSelfMsg');
  var say = function (t, bad) { msg.textContent = t; msg.style.color = bad ? 'var(--danger)' : ''; };
  var keyBytes = function (b64) {
    var pad = '='.repeat((4 - b64.length % 4) % 4), raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/')), out = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
  };
  btn.addEventListener('click', function () {
    if (!window.isSecureContext || !('serviceWorker' in navigator) || !('PushManager' in window)) { say('Trình duyệt này không hỗ trợ Web Push (cần HTTPS).', true); return; }
    btn.disabled = true;
    say('Đang đăng ký…');
    Promise.resolve(Notification.requestPermission()).then(function (perm) {
      if (perm !== 'granted') throw new Error('Trình duyệt chưa cho phép thông báo.');
      return navigator.serviceWorker.register('/sw.js').then(function () { return navigator.serviceWorker.ready; });
    }).then(function (reg) {
      var opts = { userVisibleOnly: true, applicationServerKey: keyBytes(btn.getAttribute('data-key')) };
      return reg.pushManager.subscribe(opts).catch(function () {
        return reg.pushManager.getSubscription().then(function (old) { return old ? old.unsubscribe() : null; }).then(function () { return reg.pushManager.subscribe(opts); });
      });
    }).then(function (sub) {
      return fetch('/admin/thong-bao/gui-thu', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', 'X-CSRF': btn.getAttribute('data-csrf'), Accept: 'application/json' },
        body: JSON.stringify({ channel: 'webpush', subscription: sub.toJSON() }),
      }).then(function (r) { return r.json(); });
    }).then(function (j) {
      say(j.ok ? 'Đã gửi. Thông báo sẽ hiện trong vài giây.' : 'Gửi thất bại: ' + (j.error || ''), !j.ok);
    }).catch(function (err) {
      say(err && err.message ? err.message : 'Không gửi được.', true);
    }).then(function () { btn.disabled = false; });
  });
})();
