/*
 * Admin › Đơn hàng (SPEC 10.2): tự làm mới danh sách mỗi 15 giây bằng AJAX (thay cho tải lại cả trang mỗi 60 giây của v1);
 * kêu "ting" và hiện thông báo trình duyệt khi có đơn mới đã thanh toán (bật / tắt theo từng tài khoản).
 * Không làm mới khi người dùng đang gõ / chọn trong danh sách, để không mất thao tác dở.
 */
(function () {
  'use strict';
  var bar = document.getElementById('liveBar');
  var live = document.getElementById('live');
  if (!bar || !live) return;
  var EVERY = 15000;
  var seq = parseInt(bar.getAttribute('data-seq') || '0', 10);
  var tab = bar.getAttribute('data-tab') || 'active';
  var q = bar.getAttribute('data-q') || '';
  var csrf = bar.getAttribute('data-csrf');
  var text = document.getElementById('liveText');
  var cbSound = document.getElementById('alertSound');
  var cbBrowser = document.getElementById('alertBrowser');
  var timer = null, fails = 0, busy = false;

  /* Hỏi lại trước khi bấm nút có data-confirm (thay cho onclick nội dòng) */
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-confirm]');
    if (b && !window.confirm(b.getAttribute('data-confirm'))) { e.preventDefault(); e.stopPropagation(); }
  }, true);

  /* Tiếng "ting" dựng bằng Web Audio (không cần tệp âm thanh). Trình duyệt chỉ cho phát sau khi người dùng bấm vào trang. */
  var ctx = null;
  function unlock() {
    if (ctx) return;
    var AC = window.AudioContext || window.webkitAudioContext;
    if (!AC) return;
    try { ctx = new AC(); } catch (e) { ctx = null; }
  }
  document.addEventListener('pointerdown', unlock, { once: true });
  document.addEventListener('keydown', unlock, { once: true });
  function ting() {
    if (!ctx) return false;
    try {
      if (ctx.state === 'suspended') ctx.resume();
      var t = ctx.currentTime;
      [[1318.5, 0], [1760, 0.16]].forEach(function (n) {
        var o = ctx.createOscillator(), g = ctx.createGain();
        o.type = 'sine'; o.frequency.value = n[0];
        g.gain.setValueAtTime(0.0001, t + n[1]);
        g.gain.exponentialRampToValueAtTime(0.35, t + n[1] + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, t + n[1] + 0.5);
        o.connect(g); g.connect(ctx.destination);
        o.start(t + n[1]); o.stop(t + n[1] + 0.55);
      });
      window.__atnTing = (window.__atnTing || 0) + 1; // để test đếm số lần kêu
      return true;
    } catch (e) { return false; }
  }

  function notifyBrowser(list) {
    if (!cbBrowser.checked || !('Notification' in window) || Notification.permission !== 'granted') return;
    var first = list[0];
    var body = list.map(function (x) { return x.code + ' · ' + x.name + ' · ' + x.total; }).join('\n');
    try {
      var n = new Notification(list.length > 1 ? list.length + ' đơn mới đã thanh toán' : 'Đơn mới đã thanh toán ' + first.code, { body: body, tag: 'atn-paid', renotify: true });
      n.onclick = function () { window.focus(); n.close(); };
    } catch (e) { /* Android Chrome chỉ cho thông báo qua service worker: bỏ qua */ }
  }

  function setState(state, msg) {
    bar.setAttribute('data-state', state);
    text.textContent = msg;
  }

  function editing() {
    var a = document.activeElement;
    return a && live.contains(a) && /^(INPUT|SELECT|TEXTAREA)$/.test(a.tagName);
  }

  function poll() {
    clearTimeout(timer);
    if (busy) return;
    if (editing()) { timer = setTimeout(poll, 3000); return; }
    busy = true;
    var url = '/admin/api/don?tab=' + encodeURIComponent(tab) + '&q=' + encodeURIComponent(q) + '&since=' + seq;
    fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' })
      .then(function (r) {
        if (r.redirected || !r.ok) throw new Error(r.redirected ? 'login' : 'http ' + r.status);
        return r.json();
      })
      .then(function (j) {
        fails = 0;
        if (!editing()) live.innerHTML = j.html;
        if (j.newPaid && j.newPaid.length) {
          if (cbSound.checked && !ting()) setState('ok', 'Có đơn mới đã thanh toán — bấm vào trang một lần để bật tiếng "ting".');
          notifyBrowser(j.newPaid);
        }
        seq = Math.max(seq, j.seq || 0);
        bar.setAttribute('data-seq', String(seq));
        setState('ok', 'Tự cập nhật mỗi 15 giây · ' + j.time);
      })
      .catch(function (err) {
        fails++;
        setState('error', err && err.message === 'login' ? 'Phiên đăng nhập đã hết — tải lại trang để đăng nhập.' : 'Mất kết nối, đang thử lại…');
      })
      .then(function () {
        busy = false;
        timer = setTimeout(poll, Math.min(EVERY * Math.pow(2, fails), 120000));
      });
  }
  timer = setTimeout(poll, EVERY);
  document.addEventListener('visibilitychange', function () { if (!document.hidden && !busy) poll(); });

  function savePrefs() {
    return fetch('/admin/canh-bao', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF': csrf, Accept: 'application/json' },
      body: JSON.stringify({ sound: cbSound.checked, browser: cbBrowser.checked }),
    }).catch(function () { setState('error', 'Không lưu được cài đặt cảnh báo.'); });
  }
  cbSound.addEventListener('change', function () { unlock(); if (cbSound.checked) ting(); savePrefs(); });
  cbBrowser.addEventListener('change', function () {
    if (cbBrowser.checked && 'Notification' in window && Notification.permission !== 'granted') {
      Promise.resolve(Notification.requestPermission()).then(function (p) {
        if (p !== 'granted') { cbBrowser.checked = false; setState('error', 'Trình duyệt chưa cho phép thông báo của trang này.'); }
        savePrefs();
      });
      return;
    }
    if (cbBrowser.checked && !('Notification' in window)) { cbBrowser.checked = false; setState('error', 'Trình duyệt này không hỗ trợ thông báo.'); }
    savePrefs();
  });
  window.__atnPoll = poll; // để test gọi ngay, không chờ 15 giây
})();
