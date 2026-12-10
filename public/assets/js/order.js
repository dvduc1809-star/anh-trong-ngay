/* Ảnh Trong Ngày — luồng đặt in (bước 1: ảnh & cỡ, bước 2: nhận ảnh & liên hệ) */
(function () {
  'use strict';

  var app = document.getElementById('app');
  if (!app) return;
  var B = JSON.parse(app.getAttribute('data-boot'));
  var I = B.i18n || {};
  var STORE = 'atn_draft_v1';

  function T(k, vars) {
    var s = I[k] != null ? I[k] : k;
    if (vars) Object.keys(vars).forEach(function (v) { s = s.split('{' + v + '}').join(vars[v]); });
    return s;
  }
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  var EN = B.lang === 'en';
  function num(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, EN ? ',' : '.'); }
  function vnd(n) { return num(n) + (EN ? '₫' : 'đ'); }

  /* ---------- trạng thái ---------- */
  var S = {
    step: 1,
    sizeId: B.sizes.length ? (B.sizes.find(function (s) { return s.name === '10×15'; }) || B.sizes[0]).id : null,
    fit: 'fill',
    laminate: false,
    photos: [],
    method: null,
    zoneId: null,
    slot: null,
    slots: [],
    day: null,
    draft: null,
    busy: false
  };
  var keySeq = 0;

  function size() { return B.sizes.find(function (s) { return s.id === S.sizeId; }) || B.sizes[0]; }

  /* ---------- hình học: phải khớp với App\Images ---------- */
  function orient(iw, ih, pw, ph) {
    var a = Math.min(pw, ph), b = Math.max(pw, ph);
    return iw > ih ? [b, a] : [a, b];
  }
  function defaultCrop(iw, ih, pw, ph) {
    var p = orient(iw, ih, pw, ph), pr = p[0] / p[1], ir = iw / ih;
    if (ir > pr) { var w = pr / ir * 100; return { x: (100 - w) / 2, y: 0, w: w, h: 100 }; }
    var h = ir / pr * 100; return { x: 0, y: (100 - h) / 2, w: 100, h: h };
  }
  /* Giữ tâm khung khi đổi khổ giấy */
  function adaptCrop(c, iw, ih, pw, ph) {
    if (!c) return null;
    var p = orient(iw, ih, pw, ph), ratio = p[0] / p[1];
    var cx = (c.x + c.w / 2) / 100 * iw, cy = (c.y + c.h / 2) / 100 * ih;
    var wpx = c.w / 100 * iw, hpx = wpx / ratio;
    if (hpx > ih) { hpx = ih; wpx = hpx * ratio; }
    if (wpx > iw) { wpx = iw; hpx = wpx / ratio; }
    var x = Math.min(Math.max(cx - wpx / 2, 0), iw - wpx), y = Math.min(Math.max(cy - hpx / 2, 0), ih - hpx);
    return { x: x / iw * 100, y: y / ih * 100, w: wpx / iw * 100, h: hpx / ih * 100 };
  }
  function cropOf(p) { var s = size(); return S.fit === 'fit' ? { x: 0, y: 0, w: 100, h: 100 } : (p.crop || defaultCrop(p.w, p.h, s.w, s.h)); }
  function lowRes(p) {
    if (!p.w) return false;
    var s = size(), o = orient(p.w, p.h, s.w, s.h), c = cropOf(p);
    var dpi = Math.min((p.w * c.w / 100) / (o[0] / 25.4), (p.h * c.h / 100) / (o[1] / 25.4));
    return dpi < B.warnDpi;
  }

  /* ---------- lưu tạm trong phiên ---------- */
  var saveTimer = null;
  function save() {
    clearTimeout(saveTimer);
    saveTimer = setTimeout(function () {
      if (!S.draft) return;
      try {
        sessionStorage.setItem(STORE, JSON.stringify({
          draft: S.draft, sizeId: S.sizeId, fit: S.fit, laminate: S.laminate, method: S.method, zoneId: S.zoneId,
          photos: S.photos.filter(function (p) { return p.id; }).map(function (p) { return { id: p.id, qty: p.qty, crop: p.crop }; }),
          name: $('name').value, phone: $('phone').value, address: $('address').value, note: $('note').value
        }));
      } catch (e) { /* bộ nhớ đầy hoặc chế độ riêng tư */ }
    }, 200);
  }
  function clearSaved() { try { sessionStorage.removeItem(STORE); } catch (e) {} }

  /* ---------- gọi API ---------- */
  function api(method, url, body) {
    var opts = { method: method, headers: { 'Accept': 'application/json' }, credentials: 'same-origin' };
    if (S.draft) opts.headers['X-Draft-Token'] = S.draft.token;
    if (body !== undefined) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
    return fetch(url, opts).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'bad_response' }; }).then(function (j) { j.status = r.status; return j; });
    });
  }
  function ensureDraft() {
    if (S.draft) return Promise.resolve(S.draft);
    if (ensureDraft.p) return ensureDraft.p;
    ensureDraft.p = api('POST', '/api/drafts', { lang: B.lang }).then(function (j) {
      ensureDraft.p = null;
      if (!j.ok) throw j;
      S.draft = { track: j.track, token: j.token };
      save();
      return S.draft;
    }, function (e) { ensureDraft.p = null; throw e; });
    return ensureDraft.p;
  }

  /* ---------- xử lý ảnh trên máy khách ---------- */
  function loadImage(blob) {
    return new Promise(function (resolve, reject) {
      var url = URL.createObjectURL(blob), img = new Image();
      img.onload = function () { resolve({ img: img, url: url }); };
      img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('decode')); };
      img.src = url;
    });
  }
  var heicLib = null;
  function loadHeicLib() {
    if (window.heic2any) return Promise.resolve(window.heic2any);
    if (heicLib) return heicLib;
    heicLib = new Promise(function (resolve, reject) {
      var s = document.createElement('script');
      s.src = '/assets/vendor/heic2any.min.js';
      s.onload = function () { resolve(window.heic2any); };
      s.onerror = function () { heicLib = null; reject(new Error('heic lib')); };
      document.head.appendChild(s);
    });
    return heicLib;
  }
  function isHeic(f) { return /hei[cf]/i.test(f.type) || /\.(heic|heif)$/i.test(f.name || ''); }
  function canvasBlob(c, q) {
    return new Promise(function (res, rej) { c.toBlob(function (b) { b ? res(b) : rej(new Error('toBlob')); }, 'image/jpeg', q); });
  }
  function prepare(file) {
    return loadImage(file).catch(function (e) {
      if (!isHeic(file)) throw e;
      return loadHeicLib().then(function (lib) { return lib({ blob: file, toType: 'image/jpeg', quality: 0.92 }); })
        .then(function (out) { return loadImage(Array.isArray(out) ? out[0] : out); });
    }).then(function (r) {
      var img = r.img, w = img.naturalWidth, h = img.naturalHeight;
      if (!w || !h) throw new Error('decode');
      var scale = Math.min(1, B.maxEdge / Math.max(w, h));
      var tw = Math.round(w * scale), th = Math.round(h * scale);
      var thumbScale = Math.min(1, 640 / Math.max(w, h));
      var tc = document.createElement('canvas');
      tc.width = Math.max(1, Math.round(w * thumbScale)); tc.height = Math.max(1, Math.round(h * thumbScale));
      tc.getContext('2d').drawImage(img, 0, 0, tc.width, tc.height);
      var keepOriginal = scale === 1 && /jpe?g/i.test(file.type) && !isHeic(file) && file.size < 15 * 1024 * 1024;
      var up;
      if (keepOriginal) {
        up = Promise.resolve(file);
      } else {
        var c = document.createElement('canvas');
        c.width = tw; c.height = th;
        var ctx = c.getContext('2d');
        ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, tw, th);
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(img, 0, 0, tw, th);
        up = canvasBlob(c, 0.92).then(function (b) { c.width = c.height = 0; return b; });
      }
      return Promise.all([up, canvasBlob(tc, 0.8)]).then(function (res) {
        URL.revokeObjectURL(r.url);
        tc.width = tc.height = 0;
        return { blob: res[0], thumb: URL.createObjectURL(res[1]), w: tw, h: th };
      });
    });
  }

  /* ---------- hàng đợi tải lên ---------- */
  var queue = [], active = 0, MAX_PAR = 2;
  function enqueue(p) { queue.push(p); pump(); }
  function pump() {
    while (active < MAX_PAR && queue.length) {
      var p = queue.shift();
      if (S.photos.indexOf(p) === -1) continue;
      active++;
      run(p).then(done, done);
    }
    function done() { active--; pump(); renderBar(); }
  }
  function run(p) {
    var job = p.blob ? Promise.resolve() : (p.status = 'processing', renderPhoto(p), prepare(p.file).then(function (r) {
      p.blob = r.blob; p.url = r.thumb; p.w = r.w; p.h = r.h; p.file = null;
    }));
    return job.then(function () {
      return ensureDraft();
    }).then(function () {
      return uploadWithRetry(p, 0);
    }).catch(function (e) {
      if (e && e.message === 'decode') { p.status = 'unsupported'; }
      else if (p.status !== 'failed' && p.status !== 'unsupported') { p.status = 'failed'; }
      renderPhoto(p); renderBar();
    });
  }
  function uploadWithRetry(p, attempt) {
    p.status = 'uploading'; p.progress = 0; renderPhoto(p);
    return upload(p).catch(function (err) {
      if (err && err.fatal) {
        p.status = err.unsupported ? 'unsupported' : 'failed';
        if (err.message) showPhotoErr(err.message);
        throw err;
      }
      if (attempt >= 3) { p.status = 'failed'; throw err; }
      return new Promise(function (r) { setTimeout(r, [1000, 3000, 6000][attempt]); }).then(function () { return uploadWithRetry(p, attempt + 1); });
    });
  }
  function upload(p) {
    return new Promise(function (resolve, reject) {
      var x = new XMLHttpRequest(), fd = new FormData();
      fd.append('photo', p.blob, (p.name || 'anh').replace(/\.(heic|heif|png|webp)$/i, '') + (/\.jpe?g$/i.test(p.name) ? '' : '.jpg'));
      x.open('POST', '/api/drafts/' + S.draft.track + '/photos');
      x.setRequestHeader('X-Draft-Token', S.draft.token);
      x.setRequestHeader('Accept', 'application/json');
      x.timeout = 120000;
      x.upload.onprogress = function (e) { if (e.lengthComputable) { p.progress = Math.round(e.loaded / e.total * 100); renderProgress(p); } };
      x.onload = function () {
        var j = {}; try { j = JSON.parse(x.responseText); } catch (e) {}
        if (x.status === 201 && j.ok) {
          p.id = j.photo.id; p.w = j.photo.w; p.h = j.photo.h; p.status = 'done'; p.blob = null;
          renderPhoto(p); renderBar(); save(); resolve();
          return;
        }
        var e = new Error();
        if (x.status === 415 || x.status === 422 && (j.error === 'image_too_small' || j.error === 'image_too_many_pixels')) { e.fatal = true; e.unsupported = true; }
        else if (j.error === 'too_many_photos') { e.fatal = true; e.message = T('err_too_many', { n: B.maxPhotos }); }
        else if (x.status === 413) { e.fatal = true; e.unsupported = true; p.reason = 'too_large'; }
        else if (x.status === 404 || x.status === 409) { e.fatal = true; e.message = T('err_generic'); }
        else if (x.status === 429) { e.fatal = true; e.message = T('err_rate'); }
        reject(e);
      };
      x.onerror = x.ontimeout = function () { reject(new Error('network')); };
      x.send(fd);
    });
  }

  /* ---------- thêm / xoá ảnh ---------- */
  function addFiles(list) {
    var files = Array.prototype.filter.call(list || [], function (f) { return /^image\//.test(f.type) || isHeic(f); });
    var room = B.maxPhotos - S.photos.length;
    if (files.length > room) { showPhotoErr(T('err_too_many', { n: B.maxPhotos })); files = files.slice(0, Math.max(0, room)); }
    files.forEach(function (f) {
      var p = { key: ++keySeq, file: f, name: f.name || 'anh.jpg', qty: 1, crop: null, status: 'processing', progress: 0, w: 0, h: 0 };
      S.photos.push(p);
      renderPhotos();
      enqueue(p);
    });
    if (files.length) renderPhotos();
  }
  function removePhoto(p) {
    S.photos = S.photos.filter(function (x) { return x !== p; });
    if (p.url && p.url.indexOf('blob:') === 0) URL.revokeObjectURL(p.url);
    if (p.id && S.draft) api('DELETE', '/api/drafts/' + S.draft.track + '/photos/' + p.id);
    renderPhotos(); renderBar(); save();
  }
  function showPhotoErr(msg) { var e = $('photoErr'); e.textContent = msg; e.hidden = !msg; }

  /* ---------- vẽ giao diện bước 1 ---------- */
  function renderSizes() {
    var max = 29.7, k = 38 / max;
    $('sizes').innerHTML = B.sizes.map(function (s) {
      var gw = Math.max(5, Math.round(s.w / 10 * k)), gh = Math.max(7, Math.round(s.h / 10 * k));
      return '<button type="button" class="size" data-id="' + s.id + '" aria-pressed="' + (s.id === S.sizeId) + '">' +
        '<span class="tick"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3.4" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></span>' +
        '<span class="g"><i style="width:' + gw + 'px;height:' + gh + 'px"></i></span><b>' + esc(s.name) + '</b><small>' + vnd(s.price) + '</small></button>';
    }).join('');
  }
  function renderMode() {
    $('modeFill').setAttribute('aria-pressed', S.fit === 'fill');
    $('modeFit').setAttribute('aria-pressed', S.fit === 'fit');
    $('modeHint').textContent = T(S.fit === 'fill' ? 'fill_hint' : 'fit_hint');
    $('cropLabel').hidden = S.fit === 'fit';
  }
  function sheetHtml(p) {
    var s = size(), o = p.w ? orient(p.w, p.h, s.w, s.h) : [s.w, s.h], c = cropOf(p);
    var img = '';
    if (p.url) {
      img = S.fit === 'fit' ? '<img alt="" src="' + esc(p.url) + '">' :
        '<img alt="" src="' + esc(p.url) + '" style="width:' + (10000 / c.w) + '%;height:' + (10000 / c.h) + '%;left:' + (-c.x / c.w * 100) + '%;top:' + (-c.y / c.h * 100) + '%">';
    }
    return '<span class="sheet' + (S.fit === 'fit' ? ' fit' : '') + '" style="aspect-ratio:' + o[0] + '/' + o[1] + '"><span class="in">' + img + '</span>' +
      '<i class="cm tl"></i><i class="cm tr"></i><i class="cm bl"></i><i class="cm br"></i></span>';
  }
  function overlayHtml(p) {
    if (p.status === 'processing') return '<span class="overlay">' + esc(T('processing')) + '</span>';
    if (p.status === 'uploading') return '<span class="overlay"><span data-pct>' + esc(T('uploading', { p: p.progress || 0 })) + '</span><span class="bar"><i style="width:' + (p.progress || 0) + '%"></i></span></span>';
    if (p.status === 'failed') return '<span class="overlay fail" data-retry>' + esc(T('upload_failed')) + '</span>';
    if (p.status === 'unsupported') return '<span class="overlay fail">' + esc(T(p.reason === 'too_large' ? 'too_large' : 'unsupported')) + '</span>';
    return '';
  }
  function photoInner(p) {
    var warn = p.status === 'done' && lowRes(p);
    return '<button type="button" class="proofbox" data-crop aria-label="' + esc(T('crop_title')) + ' ' + esc(p.name) + '">' +
      '<span class="fname">' + esc(p.name) + '</span>' + sheetHtml(p) +
      (warn ? '<span class="badge-warn" data-testid="lowres"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M12 3l10 18H2z"/><path d="M12 10v5"/></svg>' + esc(T('low_res')) + '</span>' : '') +
      overlayHtml(p) + '</button>' +
      '<button type="button" class="x" data-remove aria-label="' + esc(T('remove')) + '"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>' +
      '<div class="stepper"><button type="button" data-dec aria-label="' + esc(T('less')) + '"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14"/></svg></button>' +
      '<span data-qty>' + p.qty + '</span><button type="button" data-inc aria-label="' + esc(T('more')) + '"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M12 5v14"/></svg></button></div>';
  }
  function renderPhotos() {
    var has = S.photos.length > 0;
    $('picker').hidden = has;
    $('photosWrap').hidden = !has;
    $('photoCount').textContent = T('photos_count', { n: S.photos.length });
    var box = $('photos');
    box.innerHTML = S.photos.map(function (p) {
      return '<div class="ph" data-key="' + p.key + '" style="position:relative">' + photoInner(p) + '</div>';
    }).join('') + (S.photos.length < B.maxPhotos ? '<button type="button" class="add" id="addMore"><i><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></i>' + esc(T('add_photos')) + '</button>' : '');
  }
  function renderPhoto(p) {
    var el = document.querySelector('.ph[data-key="' + p.key + '"]');
    if (el) el.innerHTML = photoInner(p);
  }
  function renderProgress(p) {
    var el = document.querySelector('.ph[data-key="' + p.key + '"]');
    if (!el) return;
    var t = el.querySelector('[data-pct]'), b = el.querySelector('.overlay .bar i');
    if (t) t.textContent = T('uploading', { p: p.progress });
    if (b) b.style.width = p.progress + '%';
  }

  /* ---------- tính tiền (máy chủ tính lại khi chốt đơn) ---------- */
  function quote() {
    var s = size(), qty = 0;
    S.photos.forEach(function (p) { if (p.status === 'done') qty += p.qty; });
    var unit = s.price + (S.laminate ? B.laminatePrice : 0), sub = unit * qty, fee = 0, zone = null;
    if (S.method === 'ship') {
      zone = B.zones.find(function (z) { return z.id === S.zoneId; }) || null;
      if (zone) fee = (B.freeShipFrom > 0 && sub >= B.freeShipFrom) ? 0 : zone.fee;
    }
    return { qty: qty, unit: unit, sub: sub, fee: fee, total: sub + fee, zone: zone };
  }
  function pendingUploads() { return S.photos.some(function (p) { return p.status === 'processing' || p.status === 'uploading'; }); }
  function renderBar() {
    var q = quote(), s = size();
    var lbl = T('prints', { n: q.qty, size: s.name }) + (S.laminate ? T('prints_laminated') : '');
    $('barCount').textContent = lbl;
    $('barTotal').textContent = vnd(q.total);
    var lines = $('barLines');
    document.querySelector('.bar-bottom').classList.toggle('s2', S.step === 2);
    if (S.step === 2) {
      lines.hidden = false;
      lines.innerHTML = '<div><span>' + esc(lbl) + '</span><span>' + vnd(q.sub) + '</span></div>' +
        '<div><span>' + esc(S.method === 'ship' ? (q.zone && q.fee === 0 ? T('free_ship') : T('fee')) : T('pickup_line')) + '</span><span>' + vnd(q.fee) + '</span></div>';
      $('barCount').hidden = true;
      $('nextLabel').textContent = T('pay') + ' · ' + vnd(q.total);
      $('next').disabled = S.busy;
    } else {
      lines.hidden = true;
      $('barCount').hidden = false;
      var waiting = pendingUploads();
      $('nextLabel').textContent = waiting ? T('wait_uploads') : T('continue');
      $('next').disabled = waiting || q.qty < 1;
    }
    padForBar();
  }
  function padForBar() {
    var bar = document.querySelector('.bar-bottom');
    var fixed = getComputedStyle(bar).position === 'fixed';
    app.style.paddingBottom = fixed ? (bar.offsetHeight + 24) + 'px' : '';
  }
  window.addEventListener('resize', padForBar);

  /* ---------- bước 2 ---------- */
  function renderMethods() {
    $('mPickup').setAttribute('aria-pressed', S.method === 'pickup');
    $('mShip').setAttribute('aria-pressed', S.method === 'ship');
    $('pickupBox').hidden = S.method !== 'pickup';
    $('shipBox').hidden = S.method !== 'ship';
    $('slotTitle').textContent = T(S.method === 'ship' ? 'slot_ship' : 'slot_pickup');
    var fees = B.zones.map(function (z) { return z.fee; });
    $('shipFrom').textContent = fees.length ? T('ship_from', { p: vnd(Math.min.apply(null, fees)) }) : '';
    $('mShip').hidden = !B.zones.length;
    $('zones').innerHTML = B.zones.map(function (z) {
      return '<button type="button" role="radio" data-zone="' + z.id + '" aria-checked="' + (z.id === S.zoneId) + '"><span class="rd"></span><span class="nm">' + esc(z.name) + '</span><span class="fee">' + vnd(z.fee) + '</span></button>';
    }).join('');
  }
  function dayLabel(slot) {
    if (slot.day === 0) return T('today');
    if (slot.day === 1) return T('tomorrow');
    var d = slot.date.split('-'); return d[2] + '/' + d[1];
  }
  function loadSlots() {
    var q = Math.max(1, quote().qty);
    $('slots').innerHTML = '';
    return api('GET', '/api/slots?qty=' + q).then(function (j) {
      S.slots = j.slots || [];
      if (S.slot && !S.slots.some(function (s) { return s.value === S.slot; })) S.slot = null;
      renderSlots();
    }, function () { $('slotNote').textContent = T('err_network'); });
  }
  function renderSlots() {
    var days = [];
    S.slots.forEach(function (s) { if (days.indexOf(s.date) === -1) days.push(s.date); });
    if (S.slot) S.day = S.slot.slice(0, 10);
    if (!S.day || days.indexOf(S.day) === -1) S.day = days[0] || null;
    $('days').hidden = days.length < 1;
    $('days').innerHTML = days.map(function (d) {
      var first = S.slots.find(function (s) { return s.date === d; });
      return '<button type="button" data-day="' + d + '" aria-pressed="' + (d === S.day) + '">' + esc(dayLabel(first)) + '<small>' + esc(first.time) + '+</small></button>';
    }).join('');
    $('slots').innerHTML = S.slots.filter(function (s) { return s.date === S.day; }).map(function (s) {
      return '<button type="button" class="slot" data-slot="' + esc(s.value) + '" aria-pressed="' + (s.value === S.slot) + '" aria-label="' + esc(dayLabel(s) + ' ' + s.time) + '">' + esc(s.time) + '</button>';
    }).join('');
    $('slotNote').textContent = S.slots.length ? T('cutoff_note', { t: B.cutoff }) : T('no_slots');
  }

  /* ---------- kiểm tra & gửi đơn ---------- */
  var PHONE_VN = /^0[2-9]\d{8}$/, PHONE_INT = /^\+[1-9]\d{6,14}$/;
  function normPhone(v) {
    var s = v.replace(/[\s.\-()]/g, '');
    if (s.indexOf('00') === 0) s = '+' + s.slice(2);
    var m = s.match(/^\+84(\d{9})$/) || s.match(/^84([35789]\d{8})$/);
    if (m) s = '0' + m[1];
    return PHONE_VN.test(s) || PHONE_INT.test(s) ? s : null;
  }
  function fieldErr(id, msg) {
    var f = $(id); if (!f) return;
    var m = f.querySelector('.msg');
    f.classList.toggle('err', !!msg);
    if (m) { m.textContent = msg || ''; m.hidden = !msg; }
  }
  function inlineErr(id, msg) { var e = $(id); e.textContent = msg || ''; e.hidden = !msg; }
  function clearErrors() {
    ['fName', 'fPhone', 'fAddress', 'fNote'].forEach(function (f) { fieldErr(f, ''); });
    ['errMethod', 'errZone', 'errSlot', 'formErr'].forEach(function (e) { inlineErr(e, ''); });
  }
  function validate() {
    clearErrors();
    var first = null, ok = true;
    function bad(el, fn) { ok = false; fn(); if (!first) first = el; }
    if (!S.method) bad($('mPickup'), function () { inlineErr('errMethod', T('err_method')); });
    if (S.method === 'ship') {
      if (!S.zoneId) bad($('zones'), function () { inlineErr('errZone', T('err_zone')); });
      if ($('address').value.trim().length < 5) bad($('address'), function () { fieldErr('fAddress', T('err_address')); });
    }
    if (!S.slot) bad($('slots'), function () { inlineErr('errSlot', S.slots.length ? T('err_slot') : T('no_slots')); });
    if ($('name').value.trim().length < 2) bad($('name'), function () { fieldErr('fName', T('err_name')); });
    if (!normPhone($('phone').value)) bad($('phone'), function () { fieldErr('fPhone', T('err_phone')); });
    if (first) { first.scrollIntoView({ behavior: 'smooth', block: 'center' }); if (first.focus) first.focus({ preventScroll: true }); }
    return ok;
  }
  function submit() {
    if (S.busy || !validate()) return;
    S.busy = true; renderBar();
    $('nextLabel').textContent = T('sending');
    var body = {
      size_id: S.sizeId, fit_mode: S.fit, laminate: S.laminate,
      photos: S.photos.filter(function (p) { return p.id; }).map(function (p) { return { id: p.id, qty: p.qty, crop: S.fit === 'fill' ? cropOf(p) : null }; }),
      method: S.method, zone_id: S.zoneId, address: $('address').value.trim(), slot: S.slot,
      name: $('name').value.trim(), phone: $('phone').value.trim(), note: $('note').value.trim()
    };
    api('POST', '/api/drafts/' + S.draft.track + '/submit', body).then(function (j) {
      if (j.ok) {
        clearSaved();
        window.location.href = '/don/' + j.track;
        return;
      }
      S.busy = false; renderBar();
      if (j.error === 'validation') {
        var f = j.fields || {};
        if (f.slot) { inlineErr('errSlot', T('err_slot_taken')); loadSlots(); }
        if (f.name) fieldErr('fName', T('err_name'));
        if (f.phone) fieldErr('fPhone', T('err_phone'));
        if (f.address) fieldErr('fAddress', T('err_address'));
        if (f.zone) inlineErr('errZone', T('err_zone'));
        if (f.method) inlineErr('errMethod', T('err_method'));
        if (f.note) fieldErr('fNote', T('err_note'));
        if (f.size) { inlineErr('formErr', T('err_size')); }
        if (f.photos) { inlineErr('formErr', T('err_photos')); }
        return;
      }
      if (j.error === 'already_submitted' || (j.status === 409)) { clearSaved(); window.location.href = '/don/' + S.draft.track; return; }
      inlineErr('formErr', j.error === 'not_accepting' ? T('err_not_accepting') : j.error === 'payment_not_configured' ? T('err_payment') : j.error === 'rate_limited' ? T('err_rate') : T('err_generic'));
    }, function () {
      S.busy = false; renderBar(); inlineErr('formErr', T('err_network'));
    });
  }

  /* ---------- chuyển bước ---------- */
  function goStep(n, fromPop) {
    S.step = n;
    $('step1').hidden = n !== 1;
    $('step2').hidden = n !== 2;
    $('stepTitle').textContent = T(n === 1 ? 'size_title' : 'receive_title');
    $('stepNo').textContent = '0' + n + ' / 03';
    document.querySelectorAll('.steps [data-s]').forEach(function (el) { el.classList.toggle('on', +el.getAttribute('data-s') <= n); });
    if (n === 2) {
      if (!fromPop) history.pushState({ step: 2 }, '', '#nhan-anh');
      renderMethods(); loadSlots();
    }
    inlineErr('formErr', '');
    renderBar();
    window.scrollTo(0, 0);
  }
  window.addEventListener('popstate', function () { if (S.step === 2) goStep(1, true); });

  /* ---------- cửa sổ căn khung ---------- */
  function openCrop(p) {
    if (!p.url || !p.w || S.fit === 'fit') return;
    var s = size(), o = orient(p.w, p.h, s.w, s.h);
    var m = document.createElement('div');
    m.className = 'modal';
    m.setAttribute('role', 'dialog'); m.setAttribute('aria-modal', 'true'); m.setAttribute('aria-label', T('crop_title'));
    m.innerHTML = '<div class="box"><div class="modal-head"><h2>' + esc(T('crop_title')) + '</h2>' +
      '<button type="button" class="icon-btn" data-close aria-label="' + esc(T('cancel')) + '"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button></div>' +
      '<div class="stage" data-stage><img alt="" src="' + esc(p.url) + '"><span class="grid3"></span><span class="frame"></span></div>' +
      '<p class="hint" style="margin:0;text-align:center">' + esc(T('crop_hint')) + '</p>' +
      '<label class="zoom"><span class="label">' + esc(T('zoom')) + '</span><input type="range" min="1" max="4" step="0.01" value="1" data-zoom></label>' +
      '<div class="actions"><button type="button" class="btn ghost" data-reset>' + esc(T('reset')) + '</button><button type="button" class="btn" data-done>' + esc(T('done')) + '</button></div></div>';
    document.body.appendChild(m);
    document.body.style.overflow = 'hidden';
    var stage = m.querySelector('[data-stage]'), img = stage.querySelector('img'), zoomEl = m.querySelector('[data-zoom]');
    var maxW = Math.min(m.querySelector('.box').clientWidth - 40, 440), maxH = Math.min(window.innerHeight * 0.55, 440);
    var ratio = o[0] / o[1], W = maxW, H = W / ratio;
    if (H > maxH) { H = maxH; W = H * ratio; }
    W = Math.round(W); H = Math.round(H);
    stage.style.width = W + 'px'; stage.style.height = H + 'px';
    var base = Math.max(W / p.w, H / p.h);
    var c = cropOf(p);
    var z = Math.max(1, Math.min(4, (W / (c.w / 100)) / (p.w * base)));
    var dw, dh, ox, oy;
    function setZoom(nz, fx, fy) {
      fx = fx == null ? W / 2 : fx; fy = fy == null ? H / 2 : fy;
      var px = dw ? (fx - ox) / dw : null, py = dh ? (fy - oy) / dh : null;
      z = Math.max(1, Math.min(4, nz));
      dw = p.w * base * z; dh = p.h * base * z;
      if (px !== null) { ox = fx - px * dw; oy = fy - py * dh; }
      clamp(); paint();
    }
    function clamp() { ox = Math.min(0, Math.max(W - dw, ox)); oy = Math.min(0, Math.max(H - dh, oy)); }
    function paint() {
      img.style.width = dw + 'px'; img.style.height = dh + 'px';
      img.style.left = ox + 'px'; img.style.top = oy + 'px';
      zoomEl.value = z;
    }
    dw = p.w * base * z; dh = p.h * base * z;
    ox = -c.x / 100 * dw; oy = -c.y / 100 * dh;
    clamp(); paint();

    var pts = {}, start = null;
    stage.addEventListener('pointerdown', function (e) {
      stage.setPointerCapture(e.pointerId);
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      start = snapshot();
    });
    stage.addEventListener('pointermove', function (e) {
      if (!pts[e.pointerId]) return;
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      var ids = Object.keys(pts);
      if (ids.length === 1 && start && start.n === 1) {
        ox = start.ox + (e.clientX - start.x); oy = start.oy + (e.clientY - start.y); clamp(); paint();
      } else if (ids.length === 2 && start && start.n === 2) {
        var a = pts[ids[0]], b = pts[ids[1]], d = Math.hypot(a.x - b.x, a.y - b.y);
        var r = stage.getBoundingClientRect();
        setZoom(start.z * d / start.d, (a.x + b.x) / 2 - r.left, (a.y + b.y) / 2 - r.top);
      }
    });
    function snapshot() {
      var ids = Object.keys(pts), a = pts[ids[0]], b = pts[ids[1]];
      return ids.length === 2 ? { n: 2, z: z, d: Math.hypot(a.x - b.x, a.y - b.y) || 1 } : { n: 1, x: a.x, y: a.y, ox: ox, oy: oy };
    }
    function up(e) { delete pts[e.pointerId]; start = Object.keys(pts).length ? snapshot() : null; }
    stage.addEventListener('pointerup', up); stage.addEventListener('pointercancel', up);
    stage.addEventListener('wheel', function (e) {
      e.preventDefault(); var r = stage.getBoundingClientRect();
      setZoom(z * (e.deltaY < 0 ? 1.08 : 1 / 1.08), e.clientX - r.left, e.clientY - r.top);
    }, { passive: false });
    zoomEl.addEventListener('input', function () { setZoom(parseFloat(zoomEl.value)); });

    function close() { document.body.style.overflow = ''; m.remove(); document.removeEventListener('keydown', onKey); trigger && trigger.focus(); }
    function onKey(e) { if (e.key === 'Escape') close(); }
    var trigger = document.activeElement;
    document.addEventListener('keydown', onKey);
    m.addEventListener('click', function (e) {
      if (e.target === m || e.target.closest('[data-close]')) { close(); return; }
      if (e.target.closest('[data-reset]')) { var d = defaultCrop(p.w, p.h, s.w, s.h); z = Math.max(1, (W / (d.w / 100)) / (p.w * base)); dw = p.w * base * z; dh = p.h * base * z; ox = -d.x / 100 * dw; oy = -d.y / 100 * dh; clamp(); paint(); return; }
      if (e.target.closest('[data-done]')) {
        p.crop = { x: Math.max(0, -ox / dw * 100), y: Math.max(0, -oy / dh * 100), w: Math.min(100, W / dw * 100), h: Math.min(100, H / dh * 100) };
        renderPhoto(p); save(); close();
      }
    });
    m.querySelector('[data-done]').focus();
  }

  /* ---------- sự kiện ---------- */
  $('sizes').addEventListener('click', function (e) {
    var b = e.target.closest('.size'); if (!b) return;
    var id = +b.getAttribute('data-id');
    if (id === S.sizeId) return;
    S.sizeId = id;
    var s = size();
    S.photos.forEach(function (p) { if (p.crop && p.w) p.crop = adaptCrop(p.crop, p.w, p.h, s.w, s.h); });
    renderSizes(); renderPhotos(); renderBar(); save();
  });
  $('modeFill').addEventListener('click', function () { S.fit = 'fill'; renderMode(); renderPhotos(); save(); });
  $('modeFit').addEventListener('click', function () { S.fit = 'fit'; renderMode(); renderPhotos(); save(); });
  $('lam').addEventListener('click', function () { S.laminate = !S.laminate; $('lam').setAttribute('aria-checked', S.laminate); renderBar(); save(); });
  $('lamPrice').textContent = T('laminate_price', { p: num(B.laminatePrice) });
  $('pickBtn').addEventListener('click', function () { $('file').click(); });
  $('file').addEventListener('change', function () { addFiles(this.files); this.value = ''; });
  $('photos').addEventListener('click', function (e) {
    if (e.target.closest('#addMore')) { $('file').click(); return; }
    var el = e.target.closest('.ph'); if (!el) return;
    var p = S.photos.find(function (x) { return x.key === +el.getAttribute('data-key'); }); if (!p) return;
    if (e.target.closest('[data-remove]')) { removePhoto(p); return; }
    if (e.target.closest('[data-retry]')) { p.status = 'uploading'; renderPhoto(p); enqueue(p); renderBar(); return; }
    if (e.target.closest('[data-inc]')) { p.qty = Math.min(99, p.qty + 1); el.querySelector('[data-qty]').textContent = p.qty; renderBar(); save(); return; }
    if (e.target.closest('[data-dec]')) { p.qty = Math.max(1, p.qty - 1); el.querySelector('[data-qty]').textContent = p.qty; renderBar(); save(); return; }
    if (e.target.closest('[data-crop]')) openCrop(p);
  });
  ['dragenter', 'dragover'].forEach(function (ev) {
    app.addEventListener(ev, function (e) { if (S.step !== 1) return; e.preventDefault(); $('picker').classList.add('drag'); });
  });
  ['dragleave', 'drop'].forEach(function (ev) {
    app.addEventListener(ev, function (e) { if (S.step !== 1) return; e.preventDefault(); $('picker').classList.remove('drag'); if (ev === 'drop' && e.dataTransfer) addFiles(e.dataTransfer.files); });
  });
  $('next').addEventListener('click', function () {
    if (S.step === 1) {
      if (S.photos.some(function (p) { return p.status === 'failed'; })) { showPhotoErr(T('upload_failed')); return; }
      if (quote().qty < 1 || pendingUploads()) return;
      showPhotoErr('');
      goStep(2);
    } else submit();
  });
  $('back').addEventListener('click', function (e) { if (S.step === 2) { e.preventDefault(); history.back(); } });
  $('mPickup').addEventListener('click', function () { S.method = 'pickup'; inlineErr('errMethod', ''); renderMethods(); renderBar(); save(); });
  $('mShip').addEventListener('click', function () { S.method = 'ship'; inlineErr('errMethod', ''); renderMethods(); renderBar(); save(); });
  $('zones').addEventListener('click', function (e) {
    var b = e.target.closest('[data-zone]'); if (!b) return;
    S.zoneId = +b.getAttribute('data-zone'); inlineErr('errZone', ''); renderMethods(); renderBar(); save();
  });
  $('days').addEventListener('click', function (e) {
    var b = e.target.closest('[data-day]'); if (!b) return;
    S.day = b.getAttribute('data-day');
    if (S.slot && S.slot.slice(0, 10) !== S.day) S.slot = null;
    renderSlots();
  });
  $('slots').addEventListener('click', function (e) {
    var b = e.target.closest('[data-slot]'); if (!b) return;
    S.slot = b.getAttribute('data-slot'); inlineErr('errSlot', ''); renderSlots();
  });
  ['name', 'phone', 'address', 'note'].forEach(function (id) {
    $(id).addEventListener('input', function () { fieldErr('f' + id.charAt(0).toUpperCase() + id.slice(1), ''); save(); });
  });
  $('phone').addEventListener('blur', function () { var n = normPhone(this.value); if (this.value && !n) fieldErr('fPhone', T('err_phone')); });
  window.addEventListener('beforeunload', function (e) {
    if (pendingUploads()) { e.preventDefault(); e.returnValue = ''; }
  });

  /* ---------- khởi động ---------- */
  $('shopAddr').textContent = B.shopAddress;
  $('shopHours').textContent = T('hours', { open: B.open, close: B.close });
  if (B.mapUrl) { $('mapLink').href = B.mapUrl; $('mapLink').hidden = false; }
  renderSizes(); renderMode(); renderPhotos(); renderBar();
  if (location.hash === '#nhan-anh') history.replaceState(null, '', location.pathname);

  var saved = null;
  try { saved = JSON.parse(sessionStorage.getItem(STORE) || 'null'); } catch (e) {}
  if (saved && saved.draft) {
    S.draft = saved.draft;
    if (B.sizes.some(function (s) { return s.id === saved.sizeId; })) S.sizeId = saved.sizeId;
    S.fit = saved.fit === 'fit' ? 'fit' : 'fill';
    S.laminate = !!saved.laminate;
    S.method = saved.method || null;
    S.zoneId = saved.zoneId || null;
    $('name').value = saved.name || ''; $('phone').value = saved.phone || '';
    $('address').value = saved.address || ''; $('note').value = saved.note || '';
    $('lam').setAttribute('aria-checked', S.laminate);
    api('GET', '/api/drafts/' + S.draft.track).then(function (j) {
      if (!j.ok) { S.draft = null; clearSaved(); return; }
      if (j.submitted) { clearSaved(); window.location.href = '/don/' + S.draft.track; return; }
      var meta = {}, order = {};
      (saved.photos || []).forEach(function (p, i) { meta[p.id] = p; order[p.id] = i; });
      j.photos.sort(function (a, b) { return (order[a.id] != null ? order[a.id] : 1e6 + a.id) - (order[b.id] != null ? order[b.id] : 1e6 + b.id); });
      S.photos = j.photos.map(function (p) {
        var m = meta[p.id] || {};
        return { key: ++keySeq, id: p.id, name: p.name, w: p.w, h: p.h, qty: m.qty || 1, crop: m.crop || null, url: p.thumb, status: 'done' };
      });
      renderSizes(); renderMode(); renderPhotos(); renderBar();
    }, function () { /* mạng lỗi: giữ nguyên */ });
  }
  app.setAttribute('data-ready', '1');
  if (!B.accepting) { $('next').disabled = true; inlineErr('formErr', T('err_not_accepting')); $('pickBtn').disabled = true; }
})();
