/* Trang thanh toán / theo dõi đơn */
(function () {
  'use strict';
  var root = document.getElementById('track');
  if (!root) return;
  var track = root.getAttribute('data-track');
  var status = root.getAttribute('data-status');
  var FINAL = { done: 1, cancelled: 1 };
  var updated = root.getAttribute('data-updated');

  /* "Đơn của tôi": nhớ các đơn đã mở trên thiết bị này (tối đa 10), trang chủ hiện lại */
  try {
    var KEY = 'atn_orders', list = JSON.parse(localStorage.getItem(KEY) || '[]');
    if (!Array.isArray(list)) list = [];
    list = list.filter(function (x) { return x && x.t !== track; });
    list.unshift({ t: track, c: root.getAttribute('data-code'), at: Date.now() });
    localStorage.setItem(KEY, JSON.stringify(list.slice(0, 10)));
  } catch (e) { /* trình duyệt chặn bộ nhớ: bỏ qua */ }

  /* Mã QR */
  var cv = document.getElementById('qr');
  function drawQr() {
    if (!cv || typeof qrcode !== 'function') return;
    var q = qrcode(0, 'M');
    q.addData(cv.getAttribute('data-payload'));
    q.make();
    var n = q.getModuleCount(), quiet = 2, cell = Math.floor(392 / (n + quiet * 2)), size = cell * (n + quiet * 2);
    cv.width = size; cv.height = size;
    var ctx = cv.getContext('2d');
    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, size, size);
    ctx.fillStyle = '#12161f';
    for (var r = 0; r < n; r++) for (var c = 0; c < n; c++) if (q.isDark(r, c)) ctx.fillRect((c + quiet) * cell, (r + quiet) * cell, cell, cell);
  }
  if (cv) {
    if (typeof qrcode === 'function') drawQr(); else window.addEventListener('load', drawQr);
  }
  var save = document.getElementById('saveQr');
  if (save && cv) {
    save.addEventListener('click', function () {
      var name = 'VietQR-' + save.getAttribute('data-name') + '.png';
      cv.toBlob(function (blob) {
        if (!blob) return;
        var file = null;
        try { file = new File([blob], name, { type: 'image/png' }); } catch (e) {}
        if (file && navigator.canShare && navigator.canShare({ files: [file] })) {
          navigator.share({ files: [file] }).catch(function () {});
          return;
        }
        var a = document.createElement('a');
        a.href = URL.createObjectURL(blob); a.download = name;
        document.body.appendChild(a); a.click();
        setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1500);
      }, 'image/png');
    });
  }

  /* Sao chép */
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-copy]');
    if (!b) return;
    var text = b.getAttribute('data-copy'), label = b.textContent;
    function ok() {
      b.classList.add('done');
      b.textContent = b.getAttribute('data-done') || (document.documentElement.lang === 'vi' ? 'Đã chép' : 'Copied');
      setTimeout(function () { b.classList.remove('done'); b.textContent = label; }, 1800);
    }
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(ok, fallback);
    } else fallback();
    function fallback() {
      var t = document.createElement('textarea');
      t.value = text; t.setAttribute('readonly', ''); t.style.position = 'fixed'; t.style.opacity = '0';
      document.body.appendChild(t); t.select();
      try { document.execCommand('copy'); ok(); } catch (err) {}
      t.remove();
    }
  });

  /* Đếm ngược giữ đơn */
  var cd = document.getElementById('countdown');
  var hold = parseInt(root.getAttribute('data-hold') || '0', 10);
  if (cd && status === 'pending') {
    var end = Date.now() + hold * 1000;
    var tick = setInterval(function () {
      var s = Math.max(0, Math.round((end - Date.now()) / 1000));
      cd.textContent = String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0');
      if (s === 0) { clearInterval(tick); setTimeout(function () { location.reload(); }, 1500); }
    }, 1000);
  }

  /* Thông báo Web Push (SPEC 10.1): bật cho đơn này trên thiết bị */
  var pbox = document.getElementById('pushBox');
  if (pbox) {
    var PT = {};
    try { PT = JSON.parse(pbox.getAttribute('data-i18n') || '{}'); } catch (e) { PT = {}; }
    var pbtn = document.getElementById('pushBtn'), pmsg = document.getElementById('pushMsg');
    var vapid = pbox.getAttribute('data-key');
    var ios = /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    var standalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || navigator.standalone === true;
    var supported = window.isSecureContext && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    var pushOn = false;
    var keyBytes = function (b64) {
      var pad = '='.repeat((4 - b64.length % 4) % 4), raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/')), out = new Uint8Array(raw.length);
      for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
      return out;
    };
    var pstate = function (state) {
      pushOn = state === 'on';
      pbox.setAttribute('data-state', state);
      pbtn.disabled = state === 'working';
      pbtn.hidden = state === 'denied' || state === 'unsupported' || state === 'ios';
      pbtn.textContent = state === 'on' ? PT.disable : state === 'working' ? PT.working : PT.enable;
      pmsg.textContent = state === 'on' ? PT.enabled : state === 'denied' ? PT.denied : state === 'unsupported' ? PT.unsupported
        : state === 'ios' ? PT.ios : state === 'error' ? PT.error : PT.body;
      pmsg.classList.toggle('err', state === 'error' || state === 'denied');
    };
    var send = function (method, body) {
      return fetch('/api/orders/' + track + '/push', { method: method, headers: { 'Content-Type': 'application/json', Accept: 'application/json' }, body: JSON.stringify(body) })
        .then(function (r) { if (!r.ok) throw new Error('http ' + r.status); return r.json(); });
    };
    var swReg = function () { return navigator.serviceWorker.register('/sw.js').then(function () { return navigator.serviceWorker.ready; }); };
    pbox.hidden = false;
    if (!supported) {
      pstate(ios && !standalone ? 'ios' : 'unsupported');
    } else if (Notification.permission === 'denied') {
      pstate('denied');
    } else {
      pstate('off');
      /* Đã bật trước đó trên thiết bị này: gửi lại cho đơn này (có thể là đơn khác của cùng khách) rồi hiện "đã bật" */
      if (Notification.permission === 'granted') {
        swReg().then(function (reg) { return reg.pushManager.getSubscription(); }).then(function (sub) {
          if (!sub) return;
          return send('POST', { subscription: sub.toJSON(), lang: document.documentElement.lang }).then(function () { pstate('on'); });
        }).catch(function () { pstate('off'); });
      }
      pbtn.addEventListener('click', function () {
        if (pushOn) {
          pstate('working');
          swReg().then(function (reg) { return reg.pushManager.getSubscription(); })
            .then(function (sub) { return sub ? send('DELETE', { endpoint: sub.endpoint }) : null; })
            .then(function () { pstate('off'); }, function () { pstate('error'); });
          return;
        }
        pstate('working');
        Promise.resolve(Notification.requestPermission()).then(function (perm) {
          if (perm !== 'granted') { pstate(perm === 'denied' ? 'denied' : 'off'); return; }
          return swReg().then(function (reg) {
            var opts = { userVisibleOnly: true, applicationServerKey: keyBytes(vapid) };
            return reg.pushManager.subscribe(opts).catch(function () {
              /* đăng ký cũ dùng khoá VAPID khác (tiệm vừa đổi khoá): huỷ rồi đăng ký lại */
              return reg.pushManager.getSubscription().then(function (old) { return old ? old.unsubscribe() : null; }).then(function () { return reg.pushManager.subscribe(opts); });
            });
          }).then(function (sub) {
            return send('POST', { subscription: sub.toJSON(), lang: document.documentElement.lang });
          }).then(function () { pstate('on'); });
        }).catch(function () { pstate('error'); });
      });
    }
  }

  /* Theo dõi trạng thái */
  if (FINAL[status]) return;
  var every = status === 'pending' ? 5000 : 15000, timer = null;
  function poll() {
    if (document.hidden) { timer = setTimeout(poll, every); return; }
    fetch('/api/orders/' + track, { headers: { Accept: 'application/json' }, cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (j.ok && (j.status !== status || (updated && j.updated !== updated))) location.reload(); else timer = setTimeout(poll, every); })
      .catch(function () { timer = setTimeout(poll, every * 2); });
  }
  timer = setTimeout(poll, every);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { clearTimeout(timer); poll(); } });
})();
