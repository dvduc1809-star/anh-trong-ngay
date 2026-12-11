/* Trang thanh toán / theo dõi đơn */
(function () {
  'use strict';
  var root = document.getElementById('track');
  if (!root) return;
  var track = root.getAttribute('data-track');
  var status = root.getAttribute('data-status');
  var FINAL = { done: 1, cancelled: 1 };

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
      b.textContent = document.documentElement.lang === 'en' ? 'Copied' : 'Đã chép';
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

  /* "Đơn của tôi": nhớ đơn này trên máy (tối đa 10 đơn gần nhất; bọc try/catch vì có trình duyệt chặn bộ nhớ) */
  try {
    var KEY = 'atn_orders_v1', mine = JSON.parse(localStorage.getItem(KEY) || '[]');
    if (!Array.isArray(mine)) mine = [];
    var total = parseInt(root.getAttribute('data-total') || '0', 10);
    var me = { t: track, c: root.getAttribute('data-code') || '', d: root.getAttribute('data-created') || '', s: total ? String(total).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + 'đ' : '' };
    mine = [me].concat(mine.filter(function (o) { return o && o.t !== track; })).slice(0, 10);
    localStorage.setItem(KEY, JSON.stringify(mine));
  } catch (e) { /* chế độ riêng tư: bỏ qua */ }

  /* "In lại đơn này": tạo bản nháp mới từ ảnh còn lưu rồi mở trang đặt in */
  var re = document.getElementById('reorder');
  if (re) {
    re.addEventListener('click', function () {
      re.disabled = true;
      var err = document.getElementById('reorderErr');
      fetch('/api/orders/' + track + '/reorder', { method: 'POST', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json().then(function (j) { j.status = r.status; return j; }); })
        .then(function (j) {
          if (!j.ok) {
            re.disabled = false;
            err.textContent = j.error === 'photos_deleted' ? root.getAttribute('data-err-gone') : root.getAttribute('data-err');
            err.hidden = false;
            return;
          }
          var byPhoto = {};
          j.items.forEach(function (i) {
            (byPhoto[i.photo_id] = byPhoto[i.photo_id] || []).push({ sizeId: i.size_id, qty: i.qty, fit: i.fit, addons: i.addons, crop: i.fit === 'fill' ? i.crop : null });
          });
          try {
            sessionStorage.setItem('atn_draft_v2', JSON.stringify({
              draft: { track: j.track, token: j.token },
              photos: j.photos.map(function (p) { return { id: p.id, lines: byPhoto[p.id] || [] }; })
            }));
          } catch (e) { /* không lưu được thì khách chọn lại khổ */ }
          location.href = '/dat-in';
        })
        .catch(function () { re.disabled = false; err.textContent = root.getAttribute('data-err'); err.hidden = false; });
    });
  }

  /* Theo dõi trạng thái */
  if (FINAL[status]) return;
  var every = status === 'pending' ? 5000 : 15000, timer = null;
  function poll() {
    if (document.hidden) { timer = setTimeout(poll, every); return; }
    fetch('/api/orders/' + track, { headers: { Accept: 'application/json' }, cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (j.ok && j.status !== status) location.reload(); else timer = setTimeout(poll, every); })
      .catch(function () { timer = setTimeout(poll, every * 2); });
  }
  timer = setTimeout(poll, every);
  document.addEventListener('visibilitychange', function () { if (!document.hidden) { clearTimeout(timer); poll(); } });
})();
