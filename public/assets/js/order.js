/* Ảnh Trong Ngày — luồng đặt in (bước 1: ảnh, khổ, số lượng; bước 2: giỏ, nhận ảnh, liên hệ).
 * Mỗi ảnh có một hoặc nhiều dòng (khổ + số lượng + chế độ in + tuỳ chọn thêm). Máy chủ tính lại mọi thứ khi chốt đơn. */
(function () {
  'use strict';

  var app = document.getElementById('app');
  if (!app) return;
  var B = JSON.parse(app.getAttribute('data-boot'));
  var I = B.i18n || {};
  var STORE = 'atn_draft_v2';

  function T(k, vars) {
    var s = I[k] != null ? I[k] : k;
    if (vars) Object.keys(vars).forEach(function (v) { s = s.split('{' + v + '}').join(vars[v]); });
    return s;
  }
  function $(id) { return document.getElementById(id); }
  function esc(s) { return String(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
  var EN = B.lang !== 'vi';
  function num(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, EN ? ',' : '.'); }
  function vnd(n) { return num(n) + (EN ? '₫' : 'đ'); }
  var ICON = {
    minus: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14"/></svg>',
    plus: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M12 5v14"/></svg>',
    x: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>',
    check: '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3.4" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>',
    warn: '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M12 3l10 18H2z"/><path d="M12 10v5"/></svg>'
  };

  /* ---------- danh mục ---------- */
  function sizeById(id) { return B.sizes.find(function (s) { return s.id === id; }) || null; }
  var LAM = B.addons.find(function (a) { return a.code === 'laminate'; }) || null;
  function addonsFor(sizeId) {
    return B.addons.filter(function (a) {
      return (!a.types.length || a.types.indexOf('print') !== -1) && (!a.sizes.length || a.sizes.indexOf(sizeId) !== -1);
    });
  }
  function addonById(id) { return B.addons.find(function (a) { return a.id === id; }) || null; }

  /* ---------- trạng thái ---------- */
  var S = {
    step: 1,
    defSize: sizeById(B.defaultSize) ? B.defaultSize : (B.sizes[0] ? B.sizes[0].id : null),
    fit: 'fill',
    laminate: false,
    photos: [],
    select: false,
    method: null,
    zoneId: null,
    slot: null,
    slots: [],
    day: null,
    draft: null,
    busy: false,
    coupon: null // {code, coupon:{kind,value,max_discount,types,sizes}}
  };
  var keySeq = 0;

  function newLine(sizeId) {
    var sid = sizeId || S.defSize;
    var adds = [];
    if (S.laminate && LAM && addonsFor(sid).indexOf(LAM) !== -1) adds.push(LAM.id);
    return { key: ++keySeq, sizeId: sid, qty: 1, fit: S.fit, addons: adds, crop: null };
  }
  function lineSize(l) { return sizeById(l.sizeId) || sizeById(S.defSize) || B.sizes[0]; }

  /* ---------- hình học & tính tiền: dùng chung calc.js (khớp App\Images, App\Pricing) ---------- */
  var G = window.ATN, orient = G.orient, defaultCrop = G.defaultCrop, adaptCrop = G.adaptCrop;
  function cropOf(p, l) { var s = lineSize(l); return l.fit === 'fit' ? { x: 0, y: 0, w: 100, h: 100 } : (l.crop || defaultCrop(p.w, p.h, s.w, s.h)); }
  function lowRes(p, l) {
    if (!p.w) return false;
    var s = lineSize(l);
    return G.dpi(p.w, p.h, cropOf(p, l), s.w, s.h) < B.warnDpi;
  }
  function setSize(p, l, sid) {
    var s = sizeById(sid); if (!s) return;
    if (l.crop && p.w) l.crop = adaptCrop(l.crop, p.w, p.h, s.w, s.h);
    l.sizeId = sid;
    var ok = addonsFor(sid).map(function (a) { return a.id; });
    l.addons = l.addons.filter(function (id) { return ok.indexOf(id) !== -1; });
  }

  /* ---------- tính tiền (máy chủ tính lại khi chốt đơn) ---------- */
  var CATALOG = { sizes: {}, addons: {} };
  B.sizes.forEach(function (s) { CATALOG.sizes[s.id] = { price: s.price, tiers: s.tiers, type: 'print' }; });
  B.addons.forEach(function (a) { CATALOG.addons[a.id] = { price: a.price }; });
  function nextTier(s, qty) {
    var n = G.nextTier(s.price, s.tiers, qty);
    return n ? { more: n.more, price: n.price, name: s.name } : null;
  }
  function allLines() {
    var out = [];
    S.photos.forEach(function (p) { if (p.status === 'done') p.lines.forEach(function (l) { out.push({ p: p, l: l }); }); });
    return out;
  }
  function quote() {
    var rows = allLines(), zone = null, fee = null;
    if (S.method === 'ship') {
      zone = B.zones.find(function (z) { return z.id === S.zoneId; }) || null;
      if (zone) fee = zone.fee;
    }
    var r = G.compute(rows.map(function (x) { return { size_id: x.l.sizeId, qty: x.l.qty, addons: x.l.addons, type: 'print' }; }),
      CATALOG, S.coupon ? S.coupon.coupon : null, fee, B.freeShipFrom);
    rows.forEach(function (x, i) { x.unit = r.lines[i].unit; x.addUnit = r.lines[i].addon_unit; x.total = r.lines[i].total; });
    return { rows: rows, bySize: r.qty_by_size, order: r.order, qty: r.qty, sub: r.subtotal, disc: r.discount, fee: r.ship_fee, total: r.total, zone: zone };
  }

  /* ---------- lưu tạm trong phiên ---------- */
  var saveTimer = null;
  function save() {
    clearTimeout(saveTimer);
    saveTimer = setTimeout(function () {
      if (!S.draft) return;
      try {
        sessionStorage.setItem(STORE, JSON.stringify({
          draft: S.draft, defSize: S.defSize, fit: S.fit, laminate: S.laminate, method: S.method, zoneId: S.zoneId,
          coupon: S.coupon ? S.coupon.code : null,
          photos: S.photos.filter(function (p) { return p.id; }).map(function (p) {
            return { id: p.id, lines: p.lines.map(function (l) { return { sizeId: l.sizeId, qty: l.qty, fit: l.fit, addons: l.addons, crop: l.crop }; }) };
          }),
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

  /* ---------- hàng đợi tải lên (2 luồng, tự gửi lại) ---------- */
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
      var p = { key: ++keySeq, file: f, name: f.name || 'anh.jpg', lines: [newLine()], status: 'processing', progress: 0, w: 0, h: 0 };
      S.photos.push(p);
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
    var k = 38 / 29.7;
    $('sizes').innerHTML = B.sizes.map(function (s) {
      var gw = Math.max(5, Math.round(s.w / 10 * k)), gh = Math.max(7, Math.round(s.h / 10 * k));
      return '<button type="button" class="size" data-id="' + s.id + '" aria-pressed="' + (s.id === S.defSize) + '">' +
        '<span class="tick">' + ICON.check + '</span>' +
        '<span class="g"><i style="width:' + gw + 'px;height:' + gh + 'px"></i></span><b>' + esc(s.name) + '</b><small>' + vnd(s.price) + '</small></button>';
    }).join('');
  }
  function renderMode() {
    $('modeFill').setAttribute('aria-pressed', S.fit === 'fill');
    $('modeFit').setAttribute('aria-pressed', S.fit === 'fit');
    $('modeHint').textContent = T(S.fit === 'fill' ? 'fill_hint' : 'fit_hint');
  }
  function sheetHtml(p, l, h) {
    var s = lineSize(l), o = p.w ? orient(p.w, p.h, s.w, s.h) : [s.w, s.h], c = cropOf(p, l), fit = l.fit === 'fit';
    var img = '';
    if (p.url) {
      img = fit ? '<img alt="" src="' + esc(p.url) + '">' :
        '<img alt="" src="' + esc(p.url) + '" style="width:' + (10000 / c.w) + '%;height:' + (10000 / c.h) + '%;left:' + (-c.x / c.w * 100) + '%;top:' + (-c.y / c.h * 100) + '%">';
    }
    // Ô nhỏ (giỏ, cửa sổ khổ): h là cạnh dài tối đa — giấy ngang thì thu chiều cao để không tràn ô
    if (h && o[0] > o[1]) h = Math.round(h * o[1] / o[0]);
    return '<span class="sheet' + (fit ? ' fit' : '') + '" style="aspect-ratio:' + o[0] + '/' + o[1] + (h ? ';height:' + h + 'px' : '') + '"><span class="in">' + img + '</span>' +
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
    var l = p.lines[0], s = lineSize(l), done = p.status === 'done';
    var warn = done && p.lines.some(function (x) { return lowRes(p, x); });
    var sel = S.select && p.sel;
    var extra = p.lines.length > 1 ? '<small>+' + (p.lines.length - 1) + '</small>' : '';
    return '<button type="button" class="proofbox" data-crop aria-label="' + esc((S.select ? T('select_photo') : T('crop_title')) + ' ' + p.name) + '"' + (S.select ? ' aria-pressed="' + !!sel + '"' : '') + '>' +
      '<span class="fname">' + esc(p.name) + '</span>' + sheetHtml(p, l) +
      (warn ? '<span class="badge-warn" data-testid="lowres">' + ICON.warn + esc(T('low_res')) + '</span>' : '') +
      (S.select ? '<span class="selmark' + (sel ? ' on' : '') + '">' + ICON.check + '</span>' : '') +
      overlayHtml(p) + '</button>' +
      '<button type="button" class="x" data-remove aria-label="' + esc(T('remove')) + '">' + ICON.x + '</button>' +
      '<div class="ph-row"><button type="button" class="linebtn" data-lines aria-label="' + esc(T('lines_title') + ' · ' + p.name) + '"' + (done ? '' : ' disabled') + '><b>' + esc(s.name) + '</b>' + extra +
      '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg></button>' +
      '<div class="stepper sm"><button type="button" data-dec aria-label="' + esc(T('less')) + '">' + ICON.minus + '</button>' +
      '<span data-qty>' + l.qty + '</span><button type="button" data-inc aria-label="' + esc(T('more')) + '">' + ICON.plus + '</button></div></div>';
  }
  function renderPhotos() {
    var has = S.photos.length > 0;
    $('picker').hidden = has;
    $('photosWrap').hidden = !has;
    $('photoCount').textContent = T('photos_count', { n: S.photos.length });
    $('selBtn').setAttribute('aria-pressed', S.select);
    $('selBtn').textContent = T(S.select ? 'select_done' : 'select_many');
    var box = $('photos');
    box.classList.toggle('selecting', S.select);
    box.innerHTML = S.photos.map(function (p) {
      return '<div class="ph" data-key="' + p.key + '">' + photoInner(p) + '</div>';
    }).join('') + (!S.select && S.photos.length < B.maxPhotos ? '<button type="button" class="add" id="addMore"><i><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></i>' + esc(T('add_photos')) + '</button>' : '');
    renderApply();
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

  /* ---------- chọn nhiều ảnh → áp dụng một lần ---------- */
  var AP = { sizeId: null, qty: 1, fit: 'fill', addons: [], asNew: false };
  function selected() { return S.photos.filter(function (p) { return p.sel && p.status === 'done'; }); }
  function addonToggles(sizeId, chosen, attr) {
    return addonsFor(sizeId).map(function (a) {
      var on = chosen.indexOf(a.id) !== -1;
      return '<button type="button" class="tog" role="switch" ' + attr + '="' + a.id + '" aria-checked="' + on + '"><span class="track-sw"><i></i></span>' + esc(a.name) + ' <small>+' + num(a.price) + '</small></button>';
    }).join('');
  }
  function sizeOptions(sel) {
    return B.sizes.map(function (s) { return '<option value="' + s.id + '"' + (s.id === sel ? ' selected' : '') + '>' + esc(s.name) + ' · ' + vnd(s.price) + '</option>'; }).join('');
  }
  function renderApply() {
    var box = $('applyBox');
    box.hidden = !S.select;
    if (!S.select) return;
    if (!AP.sizeId) AP.sizeId = S.defSize;
    var n = selected().length;
    box.innerHTML = '<div class="panel-head"><h2>' + esc(T('apply_title', { n: n })) + '</h2>' +
      '<button type="button" class="btn ghost sm" data-ap-all>' + esc(T('select_all')) + '</button></div>' +
      '<div class="lrow"><label class="field"><span class="label">' + esc(T('size')) + '</span><select class="input sm" data-ap-size>' + sizeOptions(AP.sizeId) + '</select></label>' +
      '<div class="field"><span class="label">' + esc(T('qty')) + '</span><div class="stepper"><button type="button" data-ap-dec aria-label="' + esc(T('less')) + '">' + ICON.minus + '</button><span data-ap-qty>' + AP.qty + '</span><button type="button" data-ap-inc aria-label="' + esc(T('more')) + '">' + ICON.plus + '</button></div></div></div>' +
      '<div class="seg" role="group"><button type="button" data-ap-fit="fill" aria-pressed="' + (AP.fit === 'fill') + '">' + esc(T('fill')) + '</button><button type="button" data-ap-fit="fit" aria-pressed="' + (AP.fit === 'fit') + '">' + esc(T('fit')) + '</button></div>' +
      '<div class="togs">' + addonToggles(AP.sizeId, AP.addons, 'data-ap-addon') + '</div>' +
      '<button type="button" class="tog" role="switch" data-ap-new aria-checked="' + AP.asNew + '"><span class="track-sw"><i></i></span>' + esc(T('apply_as_new')) + '</button>' +
      '<button type="button" class="btn block" data-ap-go' + (n ? '' : ' disabled') + '>' + esc(T('apply_btn', { n: n })) + '</button>';
  }
  function applySelected() {
    selected().forEach(function (p) {
      var l;
      if (AP.asNew) { l = newLine(AP.sizeId); p.lines.push(l); }
      else { l = p.lines[0]; setSize(p, l, AP.sizeId); }
      l.qty = AP.qty; l.fit = AP.fit;
      var ok = addonsFor(AP.sizeId).map(function (a) { return a.id; });
      l.addons = AP.addons.filter(function (id) { return ok.indexOf(id) !== -1; });
      p.sel = false;
    });
    S.select = false;
    renderPhotos(); renderBar(); save();
  }
  $('applyBox').addEventListener('click', function (e) {
    var t = e.target.closest('button'); if (!t) return;
    if (t.hasAttribute('data-ap-all')) { var all = S.photos.every(function (p) { return p.sel || p.status !== 'done'; }); S.photos.forEach(function (p) { p.sel = !all && p.status === 'done'; }); renderPhotos(); return; }
    if (t.hasAttribute('data-ap-dec')) { AP.qty = Math.max(1, AP.qty - 1); }
    else if (t.hasAttribute('data-ap-inc')) { AP.qty = Math.min(99, AP.qty + 1); }
    else if (t.hasAttribute('data-ap-fit')) { AP.fit = t.getAttribute('data-ap-fit'); }
    else if (t.hasAttribute('data-ap-addon')) { var id = +t.getAttribute('data-ap-addon'), i = AP.addons.indexOf(id); if (i === -1) AP.addons.push(id); else AP.addons.splice(i, 1); }
    else if (t.hasAttribute('data-ap-new')) { AP.asNew = !AP.asNew; }
    else if (t.hasAttribute('data-ap-go')) { applySelected(); return; }
    renderApply();
  });
  $('applyBox').addEventListener('change', function (e) {
    if (e.target.hasAttribute('data-ap-size')) { AP.sizeId = +e.target.value; renderApply(); }
  });

  /* ---------- cửa sổ các dòng của một ảnh ---------- */
  function openLines(p) {
    if (p.status !== 'done') return;
    var m = document.createElement('div');
    m.className = 'modal';
    m.setAttribute('role', 'dialog'); m.setAttribute('aria-modal', 'true'); m.setAttribute('aria-label', T('lines_title'));
    var trigger = document.activeElement;
    function lineHtml(l, i) {
      var s = lineSize(l), warn = lowRes(p, l);
      return '<div class="lline" data-l="' + l.key + '">' +
        '<div class="lrow"><span class="sheetmini">' + sheetHtml(p, l, 64) + '</span>' +
        '<label class="field"><span class="label">' + esc(T('size')) + ' ' + (i + 1) + '</span><select class="input sm" data-l-size aria-label="' + esc(T('size')) + ' ' + (i + 1) + '">' + sizeOptions(s.id) + '</select></label></div>' +
        (warn ? '<p class="badge-warn static">' + ICON.warn + esc(T('low_res')) + '</p>' : '') +
        '<div class="lrow"><div class="stepper"><button type="button" data-l-dec aria-label="' + esc(T('less')) + '">' + ICON.minus + '</button><span data-l-qty>' + l.qty + '</span><button type="button" data-l-inc aria-label="' + esc(T('more')) + '">' + ICON.plus + '</button></div>' +
        '<div class="seg" role="group"><button type="button" data-l-fit="fill" aria-pressed="' + (l.fit === 'fill') + '">' + esc(T('fill')) + '</button><button type="button" data-l-fit="fit" aria-pressed="' + (l.fit === 'fit') + '">' + esc(T('fit')) + '</button></div></div>' +
        '<div class="togs">' + addonToggles(s.id, l.addons, 'data-l-addon') + '</div>' +
        '<div class="lrow end">' + (l.fit === 'fill' ? '<button type="button" class="btn ghost sm" data-l-crop>' + esc(T('crop_title')) + '</button>' : '') +
        (p.lines.length > 1 ? '<button type="button" class="btn ghost sm danger-t" data-l-del>' + esc(T('line_remove')) + '</button>' : '') + '</div></div>';
    }
    function paint() {
      m.querySelector('[data-list]').innerHTML = p.lines.map(lineHtml).join('');
      renderPhoto(p); renderBar(); save();
    }
    m.innerHTML = '<div class="box"><div class="modal-head"><h2>' + esc(T('lines_title')) + '</h2>' +
      '<button type="button" class="icon-btn" data-close aria-label="' + esc(T('done')) + '">' + ICON.x + '</button></div>' +
      '<p class="hint" style="margin:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">' + esc(p.name) + '</p>' +
      '<div class="llist" data-list></div>' +
      '<button type="button" class="btn ghost block" data-l-add>' + ICON.plus + esc(T('line_add')) + '</button>' +
      '<button type="button" class="btn block" data-close>' + esc(T('done')) + '</button></div>';
    document.body.appendChild(m);
    document.body.style.overflow = 'hidden';
    paint();
    function find(t) { var el = t.closest('[data-l]'); return el ? p.lines.find(function (x) { return x.key === +el.getAttribute('data-l'); }) : null; }
    function close() { document.body.style.overflow = ''; m.remove(); document.removeEventListener('keydown', onKey); if (trigger && trigger.focus) trigger.focus(); }
    function onKey(e) { if (e.key === 'Escape' && !document.querySelector('.modal.crop')) close(); }
    document.addEventListener('keydown', onKey);
    m.addEventListener('click', function (e) {
      if (e.target === m || e.target.closest('[data-close]')) { close(); return; }
      var t = e.target.closest('button'); if (!t) return;
      if (t.hasAttribute('data-l-add')) {
        var used = p.lines.map(function (x) { return x.sizeId; });
        var next = B.sizes.find(function (s) { return used.indexOf(s.id) === -1; }) || B.sizes[0];
        p.lines.push(newLine(next.id)); paint();
        var last = m.querySelector('.lline:last-child select'); if (last) last.focus();
        return;
      }
      var l = find(t); if (!l) return;
      if (t.hasAttribute('data-l-dec')) l.qty = Math.max(1, l.qty - 1);
      else if (t.hasAttribute('data-l-inc')) l.qty = Math.min(99, l.qty + 1);
      else if (t.hasAttribute('data-l-fit')) l.fit = t.getAttribute('data-l-fit');
      else if (t.hasAttribute('data-l-addon')) { var id = +t.getAttribute('data-l-addon'), i = l.addons.indexOf(id); if (i === -1) l.addons.push(id); else l.addons.splice(i, 1); }
      else if (t.hasAttribute('data-l-del')) { p.lines = p.lines.filter(function (x) { return x !== l; }); }
      else if (t.hasAttribute('data-l-crop')) { openCrop(p, l, paint); return; }
      paint();
    });
    m.addEventListener('change', function (e) {
      if (!e.target.hasAttribute('data-l-size')) return;
      var l = find(e.target); if (!l) return;
      setSize(p, l, +e.target.value); paint();
    });
    m.querySelector('[data-close]').focus();
  }

  /* ---------- thanh tóm tắt ---------- */
  function pendingUploads() { return S.photos.some(function (p) { return p.status === 'processing' || p.status === 'uploading'; }); }
  function sizeSummary(q) {
    var key = q.order.length > 1 ? 'prints_short' : 'prints';
    return q.order.map(function (sid) { var s = sizeById(sid); return T(key, { n: q.bySize[sid], size: s ? s.name : '' }); }).join(', ');
  }
  function tierHint(q) {
    var best = null;
    q.order.forEach(function (sid) { var s = sizeById(sid), n = s && nextTier(s, q.bySize[sid]); if (n && (!best || n.more < best.more)) best = n; });
    // Chỉ gợi ý khi còn thiếu ít (≤ 10 tấm), tránh thúc khách mua thêm quá nhiều
    return best && best.more <= 10 ? T('tier_hint', { n: best.more, size: best.name, p: vnd(best.price) }) : '';
  }
  function renderBar() {
    var q = quote();
    var lbl = q.qty ? sizeSummary(q) : T('prints', { n: 0, size: (sizeById(S.defSize) || {}).name || '' });
    var anyLam = LAM && q.rows.some(function (r) { return r.l.addons.indexOf(LAM.id) !== -1; });
    if (anyLam && q.order.length === 1) lbl += T('prints_laminated');
    $('barCount').textContent = lbl;
    $('barTotal').textContent = vnd(q.total);
    var hint = S.step === 1 ? tierHint(q) : '';
    $('tierHint').textContent = hint; $('tierHint').hidden = !hint;
    var lines = $('barLines');
    document.querySelector('.bar-bottom').classList.toggle('s2', S.step === 2);
    if (S.step === 2) {
      lines.hidden = false;
      var html = '<div><span>' + esc(T('subtotal')) + '</span><span>' + vnd(q.sub) + '</span></div>';
      if (q.disc) html += '<div><span>' + esc(T('discount_line', { c: S.coupon.code })) + '</span><span>−' + vnd(q.disc) + '</span></div>';
      html += '<div><span>' + esc(S.method === 'ship' ? (q.zone && q.fee === 0 ? T('free_ship') : T('fee')) : T('pickup_line')) + '</span><span>' + vnd(q.fee) + '</span></div>';
      lines.innerHTML = html;
      $('barCount').hidden = true;
      $('nextLabel').textContent = T('pay') + ' · ' + vnd(q.total);
      $('next').disabled = S.busy || q.qty < 1;
      renderCart(q);
    } else {
      lines.hidden = true;
      $('barCount').hidden = false;
      var waiting = pendingUploads();
      $('nextLabel').textContent = waiting ? T('wait_uploads') : T('continue');
      $('next').disabled = waiting || q.qty < 1 || !B.accepting;
    }
    padForBar();
  }
  function padForBar() {
    var bar = document.querySelector('.bar-bottom');
    var fixed = getComputedStyle(bar).position === 'fixed';
    app.style.paddingBottom = fixed ? (bar.offsetHeight + 24) + 'px' : '';
  }
  window.addEventListener('resize', padForBar);

  /* ---------- bước 2: giỏ ---------- */
  function renderCart(q) {
    var box = $('cart');
    if (!q.rows.length) { box.innerHTML = '<p class="hint">' + esc(T('cart_empty')) + '</p>'; return; }
    box.innerHTML = q.rows.map(function (r) {
      var s = lineSize(r.l), adds = r.l.addons.map(function (id) { var a = addonById(id); return a ? a.name : ''; }).filter(Boolean);
      var sub = [T(r.l.fit === 'fit' ? 'fit' : 'fill')].concat(adds).join(' · ');
      return '<div class="crow" data-p="' + r.p.key + '" data-l="' + r.l.key + '">' +
        '<span class="cthumb">' + sheetHtml(r.p, r.l, 48) + '</span>' +
        '<span class="cinfo"><b>' + esc(s.name) + '</b><small>' + esc(sub) + '</small><small class="mono">' + vnd(r.unit + r.addUnit) + ' × ' + r.l.qty + ' = <b>' + vnd(r.total) + '</b></small></span>' +
        '<span class="cact"><span class="stepper sm"><button type="button" data-c-dec aria-label="' + esc(T('less')) + '">' + ICON.minus + '</button><span>' + r.l.qty + '</span><button type="button" data-c-inc aria-label="' + esc(T('more')) + '">' + ICON.plus + '</button></span>' +
        '<button type="button" class="icon-btn sm" data-c-del aria-label="' + esc(T('line_remove') + ' ' + s.name) + '">' + ICON.x + '</button></span></div>';
    }).join('');
  }
  $('cart').addEventListener('click', function (e) {
    var t = e.target.closest('button'), row = e.target.closest('.crow'); if (!t || !row) return;
    var p = S.photos.find(function (x) { return x.key === +row.getAttribute('data-p'); }); if (!p) return;
    var l = p.lines.find(function (x) { return x.key === +row.getAttribute('data-l'); }); if (!l) return;
    if (t.hasAttribute('data-c-dec')) l.qty = Math.max(1, l.qty - 1);
    else if (t.hasAttribute('data-c-inc')) l.qty = Math.min(99, l.qty + 1);
    else if (t.hasAttribute('data-c-del')) {
      if (p.lines.length > 1) p.lines = p.lines.filter(function (x) { return x !== l; });
      else { removePhoto(p); if (!allLines().length) { history.back(); } loadSlotsSoon(); return; }
    }
    renderPhoto(p); renderBar(); save(); loadSlotsSoon();
  });

  /* ---------- mã giảm giá ---------- */
  var COUPON_ERR = { not_found: 'coupon_not_found', not_started: 'coupon_not_started', expired: 'coupon_expired', used_up: 'coupon_used_up',
    not_applicable: 'coupon_not_applicable', min_subtotal: 'coupon_min', phone_limit: 'coupon_phone_limit', first_order: 'coupon_first_order' };
  function couponMsg(text, ok) { var m = $('couponMsg'); m.textContent = text || ''; m.hidden = !text; m.className = 'notice ' + (ok ? 'ok' : 'err'); }
  function couponErrText(err, min) { return T(COUPON_ERR[err] || 'coupon_not_found', { p: min ? vnd(min) : '' }); }
  function applyCoupon(code) {
    code = (code || '').trim();
    if (!code) { S.coupon = null; couponMsg(''); renderBar(); save(); return Promise.resolve(); }
    var body = {
      code: code, zone_id: S.method === 'ship' ? S.zoneId : null, phone: $('phone').value.trim() || null,
      items: allLines().map(function (r) { return { size_id: r.l.sizeId, qty: r.l.qty, addons: r.l.addons }; })
    };
    $('couponBtn').disabled = true;
    return api('POST', '/api/coupon', body).then(function (j) {
      $('couponBtn').disabled = false;
      if (j.status === 429) { couponMsg(T('err_rate')); return; }
      if (!j.ok) { couponMsg(T('err_generic')); return; }
      if (!j.valid) { S.coupon = null; couponMsg(couponErrText(j.error, j.min)); renderBar(); save(); return; }
      S.coupon = { code: j.code, coupon: j.coupon };
      $('coupon').value = j.code;
      couponMsg(j.kind === 'free_ship' ? T('coupon_ok_ship', { c: j.code }) : T('coupon_ok', { c: j.code, p: vnd(j.discount) }), true);
      renderBar(); save();
    }, function () { $('couponBtn').disabled = false; couponMsg(T('err_network')); });
  }
  $('couponForm').addEventListener('submit', function (e) { e.preventDefault(); applyCoupon($('coupon').value); });

  /* ---------- bước 2: nhận ảnh, khung giờ ---------- */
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
  function mix() {
    var q = quote();
    return q.order.map(function (sid) { return sid + ':' + q.bySize[sid]; }).join(',');
  }
  var slotTimer = null;
  function loadSlotsSoon() { clearTimeout(slotTimer); slotTimer = setTimeout(loadSlots, 400); }
  function loadSlots() {
    return api('GET', '/api/slots?mix=' + encodeURIComponent(mix())).then(function (j) {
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
    var first = null;
    function bad(el, fn) { fn(); if (!first) first = el; }
    if (!S.method) bad($('mPickup'), function () { inlineErr('errMethod', T('err_method')); });
    if (S.method === 'ship') {
      if (!S.zoneId) bad($('zones'), function () { inlineErr('errZone', T('err_zone')); });
      if ($('address').value.trim().length < 5) bad($('address'), function () { fieldErr('fAddress', T('err_address')); });
    }
    if (!S.slot) bad($('slots'), function () { inlineErr('errSlot', S.slots.length ? T('err_slot') : T('no_slots')); });
    if ($('name').value.trim().length < 2) bad($('name'), function () { fieldErr('fName', T('err_name')); });
    if (!normPhone($('phone').value)) bad($('phone'), function () { fieldErr('fPhone', T('err_phone')); });
    if (first) { first.scrollIntoView({ behavior: 'smooth', block: 'center' }); if (first.focus) first.focus({ preventScroll: true }); }
    return !first;
  }
  function submit() {
    if (S.busy || !validate()) return;
    S.busy = true; renderBar();
    $('nextLabel').textContent = T('sending');
    var items = [];
    S.photos.forEach(function (p) {
      if (!p.id) return;
      p.lines.forEach(function (l) {
        items.push({ photo_id: p.id, size_id: l.sizeId, qty: l.qty, addons: l.addons, fit_mode: l.fit, crop: l.fit === 'fill' ? cropOf(p, l) : null });
      });
    });
    var body = {
      items: items, coupon: S.coupon ? S.coupon.code : '',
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
        if (f.coupon) { S.coupon = null; couponMsg(couponErrText(f.coupon)); renderBar(); $('coupon').focus(); }
        if (f.size || f.addon) { inlineErr('formErr', T('err_size')); }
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
      if (S.select) { S.select = false; renderPhotos(); }
      renderMethods(); loadSlots();
    }
    inlineErr('formErr', '');
    renderBar();
    window.scrollTo(0, 0);
  }
  window.addEventListener('popstate', function () { if (S.step === 2) goStep(1, true); });

  /* ---------- cửa sổ căn khung (một dòng) ---------- */
  function openCrop(p, l, after) {
    if (!p.url || !p.w || l.fit === 'fit') return;
    var s = lineSize(l), o = orient(p.w, p.h, s.w, s.h);
    var m = document.createElement('div');
    m.className = 'modal crop';
    m.setAttribute('role', 'dialog'); m.setAttribute('aria-modal', 'true'); m.setAttribute('aria-label', T('crop_title'));
    m.innerHTML = '<div class="box"><div class="modal-head"><h2>' + esc(T('crop_title')) + ' · ' + esc(s.name) + '</h2>' +
      '<button type="button" class="icon-btn" data-close aria-label="' + esc(T('cancel')) + '">' + ICON.x + '</button></div>' +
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
    var c = cropOf(p, l);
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

    var trigger = document.activeElement;
    function close() { m.remove(); if (!document.querySelector('.modal')) document.body.style.overflow = ''; document.removeEventListener('keydown', onKey); if (trigger && trigger.focus) trigger.focus(); }
    function onKey(e) { if (e.key === 'Escape') close(); }
    document.addEventListener('keydown', onKey);
    m.addEventListener('click', function (e) {
      if (e.target === m || e.target.closest('[data-close]')) { close(); return; }
      if (e.target.closest('[data-reset]')) { var d = defaultCrop(p.w, p.h, s.w, s.h); z = Math.max(1, (W / (d.w / 100)) / (p.w * base)); dw = p.w * base * z; dh = p.h * base * z; ox = -d.x / 100 * dw; oy = -d.y / 100 * dh; clamp(); paint(); return; }
      if (e.target.closest('[data-done]')) {
        l.crop = { x: Math.max(0, -ox / dw * 100), y: Math.max(0, -oy / dh * 100), w: Math.min(100, W / dw * 100), h: Math.min(100, H / dh * 100) };
        renderPhoto(p); save(); close(); if (after) after();
      }
    });
    m.querySelector('[data-done]').focus();
  }

  /* ---------- sự kiện ---------- */
  // Chọn khổ ở bảng trên = đổi khổ dòng chính của mọi ảnh (và khổ mặc định cho ảnh thêm sau)
  $('sizes').addEventListener('click', function (e) {
    var b = e.target.closest('.size'); if (!b) return;
    var id = +b.getAttribute('data-id');
    S.defSize = id;
    S.photos.forEach(function (p) { setSize(p, p.lines[0], id); });
    renderSizes(); renderPhotos(); renderBar(); save();
  });
  function setFitAll(f) { S.fit = f; S.photos.forEach(function (p) { p.lines.forEach(function (l) { l.fit = f; }); }); renderMode(); renderPhotos(); save(); }
  $('modeFill').addEventListener('click', function () { setFitAll('fill'); });
  $('modeFit').addEventListener('click', function () { setFitAll('fit'); });
  $('lam').addEventListener('click', function () {
    S.laminate = !S.laminate;
    $('lam').setAttribute('aria-checked', S.laminate);
    if (LAM) S.photos.forEach(function (p) {
      p.lines.forEach(function (l) {
        var i = l.addons.indexOf(LAM.id);
        if (S.laminate && i === -1 && addonsFor(l.sizeId).indexOf(LAM) !== -1) l.addons.push(LAM.id);
        if (!S.laminate && i !== -1) l.addons.splice(i, 1);
      });
    });
    renderBar(); save();
  });
  if (LAM) $('lamPrice').textContent = T('laminate_price', { p: num(LAM.price) }); else $('lamRow').hidden = true;
  $('pickBtn').addEventListener('click', function () { $('file').click(); });
  $('file').addEventListener('change', function () { addFiles(this.files); this.value = ''; });
  $('selBtn').addEventListener('click', function () {
    S.select = !S.select;
    if (!S.select) S.photos.forEach(function (p) { p.sel = false; });
    renderPhotos();
  });
  $('photos').addEventListener('click', function (e) {
    if (e.target.closest('#addMore')) { $('file').click(); return; }
    var el = e.target.closest('.ph'); if (!el) return;
    var p = S.photos.find(function (x) { return x.key === +el.getAttribute('data-key'); }); if (!p) return;
    if (e.target.closest('[data-remove]')) { removePhoto(p); return; }
    if (e.target.closest('[data-retry]')) { p.status = 'uploading'; renderPhoto(p); enqueue(p); renderBar(); return; }
    var l = p.lines[0];
    if (e.target.closest('[data-inc]')) { l.qty = Math.min(99, l.qty + 1); el.querySelector('[data-qty]').textContent = l.qty; renderBar(); save(); return; }
    if (e.target.closest('[data-dec]')) { l.qty = Math.max(1, l.qty - 1); el.querySelector('[data-qty]').textContent = l.qty; renderBar(); save(); return; }
    if (e.target.closest('[data-lines]')) { openLines(p); return; }
    if (e.target.closest('[data-crop]')) {
      if (S.select) { if (p.status === 'done') { p.sel = !p.sel; renderPhoto(p); renderApply(); } return; }
      if (l.fit === 'fit') { openLines(p); return; }
      openCrop(p, l);
    }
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
  $('couponWrap').hidden = !B.coupons;
  renderSizes(); renderMode(); renderPhotos(); renderBar();
  if (location.hash === '#nhan-anh') history.replaceState(null, '', location.pathname);

  var saved = null;
  try { saved = JSON.parse(sessionStorage.getItem(STORE) || 'null'); } catch (e) {}
  if (saved && saved.draft) {
    S.draft = saved.draft;
    if (sizeById(saved.defSize)) S.defSize = saved.defSize;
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
        var lines = (m.lines || []).filter(function (l) { return sizeById(l.sizeId); }).map(function (l) {
          var ok = addonsFor(l.sizeId).map(function (a) { return a.id; });
          return { key: ++keySeq, sizeId: l.sizeId, qty: Math.max(1, Math.min(99, l.qty | 0)), fit: l.fit === 'fit' ? 'fit' : 'fill',
            addons: (l.addons || []).filter(function (id) { return ok.indexOf(id) !== -1; }), crop: l.crop || null };
        });
        return { key: ++keySeq, id: p.id, name: p.name, w: p.w, h: p.h, lines: lines.length ? lines : [newLine()], url: p.thumb, status: 'done' };
      });
      renderSizes(); renderMode(); renderPhotos(); renderBar();
      if (saved.coupon && B.coupons) { $('coupon').value = saved.coupon; applyCoupon(saved.coupon); }
    }, function () { /* mạng lỗi: giữ nguyên */ });
  }
  app.setAttribute('data-ready', '1');
  if (!B.accepting) { $('next').disabled = true; inlineErr('formErr', T('err_not_accepting')); $('pickBtn').disabled = true; }
})();
