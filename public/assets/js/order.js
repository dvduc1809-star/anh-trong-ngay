/* Ảnh Trong Ngày — luồng đặt in.
   Bước 1: chọn ảnh, gán khổ / số tấm / tuỳ chọn cho từng ảnh (một ảnh in được nhiều khổ).
   Bước 2: giỏ hàng, mã giảm giá, cách nhận, khung giờ, liên hệ. Máy chủ luôn tính lại giá khi báo giá và khi chốt. */
import { quote as localQuote, MAX_QTY_LINE } from './lib/pricing.js';
import { orient, defaultCrop, adaptCrop, isLowRes } from './lib/geometry.js';
import { dhash, isDuplicate, findExifDate } from './lib/dhash.js';

const app = document.getElementById('app');
const B = JSON.parse(app.getAttribute('data-boot'));
const I = B.i18n || {};
const STORE = 'atn_draft_v2';

function T(k, vars) {
  let s = I[k] != null ? I[k] : k;
  if (vars) Object.keys(vars).forEach((v) => { s = s.split('{' + v + '}').join(vars[v]); });
  return s;
}
const $ = (id) => document.getElementById(id);
const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const VI = B.lang === 'vi';
const num = (n) => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, VI ? '.' : ',');
const vnd = (n) => num(n) + (VI ? 'đ' : '₫');

/* ---------- danh mục ---------- */
const SIZES = B.sizes;
const sizeById = {};
SIZES.forEach((s) => { sizeById[s.id] = s; });
const ADDONS = B.addons.filter((a) => a.products.length === 0 || a.products.indexOf('print') !== -1);
const CATALOG = { sizes: {}, addons: {} };
SIZES.forEach((s) => { CATALOG.sizes[s.id] = { price: s.price, product: s.product, tiers: s.tiers }; });
B.addons.forEach((a) => { CATALOG.addons[a.id] = { price: a.price }; });
const addonApplies = (a, sizeId) => (a.products.length === 0 || a.products.indexOf('print') !== -1) && (a.sizes.length === 0 || a.sizes.indexOf(sizeId) !== -1);

/* ---------- trạng thái ---------- */
const S = {
  step: 1,
  def: { sizeId: B.defaultSize, fit: 'fill', addons: [] },
  photos: [],
  method: null, zoneId: null, slot: null, slots: [], day: null,
  coupon: '', couponInfo: null, server: null, sheets: null,
  draft: null, busy: false
};
let keySeq = 0;
const target = () => { const sel = S.photos.filter((p) => p.sel); return sel.length ? sel : S.photos; };
const newLine = (over) => Object.assign({ sizeId: S.def.sizeId, qty: 1, fit: S.def.fit, addons: S.def.addons.filter((id) => addonApplies(ADDONS.find((a) => a.id === id) || { products: [], sizes: [] }, S.def.sizeId)), crop: null }, over || {});

/* ---------- hình học ---------- */
function cropOf(p, ln) {
  const s = sizeById[ln.sizeId];
  if (ln.fit === 'fit' || !s) return { x: 0, y: 0, w: 100, h: 100 };
  return ln.crop || defaultCrop(p.w, p.h, s.w, s.h);
}
function lowRes(p, ln) {
  const s = sizeById[ln.sizeId];
  return !!(p.w && s && isLowRes(p.w, p.h, cropOf(p, ln), s.w, s.h, B.warnDpi));
}
/** Gộp các dòng cùng khổ của một ảnh (sau khi đổi khổ hàng loạt). */
function mergeLines(p) {
  const out = [];
  p.lines.forEach((ln) => {
    const same = out.find((x) => x.sizeId === ln.sizeId);
    if (same) same.qty = Math.min(MAX_QTY_LINE, same.qty + ln.qty); else out.push(ln);
  });
  p.lines = out;
}
function setLineSize(p, ln, sizeId) {
  const s = sizeById[sizeId];
  if (ln.crop && p.w) ln.crop = adaptCrop(ln.crop, p.w, p.h, s.w, s.h);
  ln.sizeId = sizeId;
  ln.addons = ln.addons.filter((id) => { const a = ADDONS.find((x) => x.id === id); return a && addonApplies(a, sizeId); });
}

/* ---------- lưu tạm trong phiên ---------- */
let saveTimer = null;
function save() {
  clearTimeout(saveTimer);
  saveTimer = setTimeout(() => {
    if (!S.draft) return;
    try {
      sessionStorage.setItem(STORE, JSON.stringify({
        draft: S.draft, def: S.def, method: S.method, zoneId: S.zoneId, coupon: S.coupon,
        photos: S.photos.filter((p) => p.id).map((p) => ({ id: p.id, lines: p.lines })),
        name: $('name').value, phone: $('phone').value, address: $('address').value, note: $('note').value
      }));
    } catch (e) { /* bộ nhớ đầy hoặc chế độ riêng tư */ }
  }, 200);
}
function clearSaved() { try { sessionStorage.removeItem(STORE); } catch (e) { /* bỏ qua */ } }

/* ---------- gọi API ---------- */
function api(method, url, body) {
  const opts = { method, headers: { Accept: 'application/json' }, credentials: 'same-origin' };
  if (S.draft) opts.headers['X-Draft-Token'] = S.draft.token;
  if (body !== undefined) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(body); }
  return fetch(url, opts).then((r) => r.json().catch(() => ({ ok: false, error: 'bad_response' })).then((j) => { j.status = r.status; return j; }));
}
let draftP = null;
function ensureDraft() {
  if (S.draft) return Promise.resolve(S.draft);
  if (draftP) return draftP;
  draftP = api('POST', '/api/drafts', { lang: B.lang }).then((j) => {
    draftP = null;
    if (!j.ok) throw j;
    S.draft = { track: j.track, token: j.token };
    save();
    return S.draft;
  }, (e) => { draftP = null; throw e; });
  return draftP;
}

/* ---------- xử lý ảnh trên máy khách ---------- */
function loadImage(blob) {
  return new Promise((resolve, reject) => {
    const url = URL.createObjectURL(blob), img = new Image();
    img.onload = () => resolve({ img, url });
    img.onerror = () => { URL.revokeObjectURL(url); reject(new Error('decode')); };
    img.src = url;
  });
}
let heicLib = null;
function loadHeicLib() {
  if (window.heic2any) return Promise.resolve(window.heic2any);
  if (heicLib) return heicLib;
  heicLib = new Promise((resolve, reject) => {
    const s = document.createElement('script');
    s.src = '/assets/vendor/heic2any.min.js';
    s.onload = () => resolve(window.heic2any);
    s.onerror = () => { heicLib = null; reject(new Error('heic lib')); };
    document.head.appendChild(s);
  });
  return heicLib;
}
const isHeic = (f) => /hei[cf]/i.test(f.type) || /\.(heic|heif)$/i.test(f.name || '');
const canvasBlob = (c, q) => new Promise((res, rej) => { c.toBlob((b) => (b ? res(b) : rej(new Error('toBlob'))), 'image/jpeg', q); });
function readHead(file) {
  return file.slice(0, 262144).arrayBuffer().then((b) => findExifDate(new Uint8Array(b)), () => '');
}
function prepare(file) {
  return Promise.all([loadImage(file).catch((e) => {
    if (!isHeic(file)) throw e;
    return loadHeicLib().then((lib) => lib({ blob: file, toType: 'image/jpeg', quality: 0.92 }))
      .then((out) => loadImage(Array.isArray(out) ? out[0] : out));
  }), readHead(file)]).then(([r, taken]) => {
    const img = r.img, w = img.naturalWidth, h = img.naturalHeight;
    if (!w || !h) throw new Error('decode');
    const scale = Math.min(1, B.maxEdge / Math.max(w, h));
    const tw = Math.round(w * scale), th = Math.round(h * scale);
    const thumbScale = Math.min(1, 640 / Math.max(w, h));
    const tc = document.createElement('canvas');
    tc.width = Math.max(1, Math.round(w * thumbScale)); tc.height = Math.max(1, Math.round(h * thumbScale));
    tc.getContext('2d').drawImage(img, 0, 0, tc.width, tc.height);
    let hash = null;
    try { hash = dhash(tc); } catch (e) { /* không tính được thì bỏ qua kiểm trùng */ }
    const keepOriginal = scale === 1 && /jpe?g/i.test(file.type) && !isHeic(file) && file.size < 15 * 1024 * 1024;
    let up;
    if (keepOriginal) {
      up = Promise.resolve(file);
    } else {
      const c = document.createElement('canvas');
      c.width = tw; c.height = th;
      const ctx = c.getContext('2d');
      ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, tw, th);
      ctx.imageSmoothingQuality = 'high';
      ctx.drawImage(img, 0, 0, tw, th);
      up = canvasBlob(c, 0.92).then((b) => { c.width = c.height = 0; return b; });
    }
    return Promise.all([up, canvasBlob(tc, 0.8)]).then((res) => {
      URL.revokeObjectURL(r.url);
      tc.width = tc.height = 0;
      return { blob: res[0], thumb: URL.createObjectURL(res[1]), w: tw, h: th, hash, taken };
    });
  });
}

/* ---------- hàng đợi tải lên (2 luồng, tự gửi lại) ---------- */
const queue = [];
let active = 0;
const MAX_PAR = 2;
function enqueue(p) { queue.push(p); pump(); }
function pump() {
  while (active < MAX_PAR && queue.length) {
    const p = queue.shift();
    if (S.photos.indexOf(p) === -1) continue;
    active++;
    run(p).then(done, done);
  }
  function done() { active--; pump(); renderBar(); }
}
function run(p) {
  const job = p.blob ? Promise.resolve() : (p.status = 'processing', renderPhoto(p), prepare(p.file).then((r) => {
    p.blob = r.blob; p.url = r.thumb; p.w = r.w; p.h = r.h; p.hash = r.hash; p.taken = r.taken; p.file = null;
    checkDuplicates();
  }));
  return job.then(ensureDraft).then(() => uploadWithRetry(p, 0)).catch((e) => {
    if (e && e.message === 'decode') p.status = 'unsupported';
    else if (p.status !== 'failed' && p.status !== 'unsupported') p.status = 'failed';
    renderPhoto(p); renderBar();
  });
}
function uploadWithRetry(p, attempt) {
  p.status = 'uploading'; p.progress = 0; renderPhoto(p);
  return upload(p).catch((err) => {
    if (err && err.fatal) {
      p.status = err.unsupported ? 'unsupported' : 'failed';
      if (err.message) showPhotoErr(err.message);
      throw err;
    }
    if (attempt >= 3) { p.status = 'failed'; throw err; }
    return new Promise((r) => { setTimeout(r, [1000, 3000, 6000][attempt]); }).then(() => uploadWithRetry(p, attempt + 1));
  });
}
function upload(p) {
  return new Promise((resolve, reject) => {
    const x = new XMLHttpRequest(), fd = new FormData();
    fd.append('photo', p.blob, (p.name || 'anh').replace(/\.(heic|heif|png|webp)$/i, '') + (/\.jpe?g$/i.test(p.name) ? '' : '.jpg'));
    if (p.taken) fd.append('taken', p.taken);
    x.open('POST', '/api/drafts/' + S.draft.track + '/photos');
    x.setRequestHeader('X-Draft-Token', S.draft.token);
    x.setRequestHeader('Accept', 'application/json');
    x.timeout = 120000;
    x.upload.onprogress = (e) => { if (e.lengthComputable) { p.progress = Math.round(e.loaded / e.total * 100); renderProgress(p); } };
    x.onload = () => {
      let j = {};
      try { j = JSON.parse(x.responseText); } catch (e) { /* trả lời không phải JSON */ }
      if (x.status === 201 && j.ok) {
        p.id = j.photo.id; p.w = j.photo.w; p.h = j.photo.h; p.status = 'done'; p.blob = null;
        renderPhoto(p); renderBar(); save(); resolve();
        return;
      }
      const e = new Error();
      if (x.status === 415 || (x.status === 422 && (j.error === 'image_too_small' || j.error === 'image_too_many_pixels'))) { e.fatal = true; e.unsupported = true; }
      else if (j.error === 'too_many_photos') { e.fatal = true; e.message = T('err_too_many', { n: B.maxPhotos }); }
      else if (x.status === 413) { e.fatal = true; e.unsupported = true; p.reason = 'too_large'; }
      else if (x.status === 404 || x.status === 409) { e.fatal = true; e.message = T('err_generic'); }
      else if (x.status === 429) { e.fatal = true; e.message = T('err_rate'); }
      reject(e);
    };
    x.onerror = x.ontimeout = () => reject(new Error('network'));
    x.send(fd);
  });
}

/* ---------- thêm / xoá ảnh ---------- */
function addFiles(list) {
  let files = Array.prototype.filter.call(list || [], (f) => /^image\//.test(f.type) || isHeic(f));
  const room = B.maxPhotos - S.photos.length;
  if (files.length > room) { showPhotoErr(T('err_too_many', { n: B.maxPhotos })); files = files.slice(0, Math.max(0, room)); }
  files.forEach((f) => {
    const p = { key: ++keySeq, file: f, name: f.name || 'anh.jpg', lines: [newLine()], sel: false, status: 'processing', progress: 0, w: 0, h: 0 };
    S.photos.push(p);
    enqueue(p);
  });
  if (files.length) { renderPhotos(); renderBulk(); renderBar(); }
}
function removePhoto(p) {
  S.photos = S.photos.filter((x) => x !== p);
  if (p.url && p.url.indexOf('blob:') === 0) URL.revokeObjectURL(p.url);
  if (p.id && S.draft) api('DELETE', '/api/drafts/' + S.draft.track + '/photos/' + p.id);
  checkDuplicates(); renderPhotos(); renderBulk(); renderBar(); save();
}
function showPhotoErr(msg) { const e = $('photoErr'); e.textContent = msg; e.hidden = !msg; }

/* ---------- ảnh trùng ---------- */
let dupIgnored = false;
function checkDuplicates() {
  const seen = [];
  S.photos.forEach((p) => {
    p.dupOf = null;
    if (!p.hash) return;
    const twin = seen.find((q) => isDuplicate(q.hash, p.hash));
    if (twin) p.dupOf = twin.key; else seen.push(p);
  });
  const n = S.photos.filter((p) => p.dupOf).length;
  $('dupBox').hidden = n === 0 || dupIgnored;
  $('dupText').textContent = T('dup_found', { n });
}

/* ---------- vẽ giao diện bước 1 ---------- */
const tick = '<span class="tick"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3.4" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></span>';
function renderSizes() {
  const k = 38 / 29.7, tg = target();
  $('sizes').innerHTML = SIZES.map((s) => {
    const gw = Math.max(5, Math.round(s.w / 10 * k)), gh = Math.max(7, Math.round(s.h / 10 * k));
    const on = tg.length ? tg.every((p) => p.lines.every((ln) => ln.sizeId === s.id)) : S.def.sizeId === s.id;
    return '<button type="button" class="size" data-id="' + s.id + '" aria-pressed="' + on + '">' + tick +
      '<span class="g"><i style="width:' + gw + 'px;height:' + gh + 'px"></i></span><b>' + esc(s.name) + '</b><small>' + vnd(s.price) + '</small></button>';
  }).join('');
}
/** Giá trị chung của các dòng mục tiêu, hoặc null nếu khác nhau. */
function common(get) {
  const vals = [];
  target().forEach((p) => p.lines.forEach((ln) => vals.push(get(ln))));
  if (!vals.length) return undefined;
  return vals.every((v) => v === vals[0]) ? vals[0] : null;
}
function renderBulk() {
  const sel = S.photos.filter((p) => p.sel).length;
  $('targetLabel').textContent = sel ? T('apply_selected', { n: sel }) : (S.photos.length ? T('apply_all') : T('apply_new'));
  const fit = S.photos.length ? common((ln) => ln.fit) : S.def.fit;
  $('modeFill').setAttribute('aria-pressed', String(fit === 'fill'));
  $('modeFit').setAttribute('aria-pressed', String(fit === 'fit'));
  $('modeHint').textContent = T(fit === 'fit' ? 'fit_hint' : 'fill_hint');
  $('addons').innerHTML = ADDONS.map((a) => {
    const v = S.photos.length ? common((ln) => ln.addons.indexOf(a.id) !== -1) : S.def.addons.indexOf(a.id) !== -1;
    return '<button type="button" class="switch-row" role="switch" data-addon="' + a.id + '" aria-checked="' + (v === null ? 'mixed' : String(!!v)) + '">' +
      '<span><b>' + esc(a.name) + '</b><small>' + esc(T('addon_price', { p: num(a.price) })) + '</small></span><span class="track-sw"><i></i></span></button>';
  }).join('');
  $('bulkQtyRow').hidden = !sel;
  const q = sel ? common((ln) => ln.qty) : null;
  $('bulkQty').textContent = q == null ? '–' : String(q);
  $('selAll').textContent = S.photos.length && S.photos.every((p) => p.sel) ? T('select_none') : T('select_all');
  $('selAll').hidden = S.photos.length < 2;
  $('selClear').hidden = !sel;
  renderSizes();
}
function sheetHtml(p, ln) {
  const s = sizeById[ln.sizeId] || SIZES[0], o = p.w ? orient(p.w, p.h, s.w, s.h) : [s.w, s.h], c = cropOf(p, ln), fit = ln.fit === 'fit';
  let img = '';
  if (p.url) {
    img = fit ? '<img alt="" src="' + esc(p.url) + '">'
      : '<img alt="" src="' + esc(p.url) + '" style="width:' + (10000 / c.w) + '%;height:' + (10000 / c.h) + '%;left:' + (-c.x / c.w * 100) + '%;top:' + (-c.y / c.h * 100) + '%">';
  }
  return '<span class="sheet' + (fit ? ' fit' : '') + '" style="aspect-ratio:' + o[0] + '/' + o[1] + '"><span class="in">' + img + '</span>' +
    '<i class="cm tl"></i><i class="cm tr"></i><i class="cm bl"></i><i class="cm br"></i></span>';
}
function overlayHtml(p) {
  if (p.status === 'processing') return '<span class="overlay">' + esc(T('processing')) + '</span>';
  if (p.status === 'uploading') return '<span class="overlay"><span data-pct>' + esc(T('uploading', { p: p.progress || 0 })) + '</span><span class="bar"><i style="width:' + (p.progress || 0) + '%"></i></span></span>';
  if (p.status === 'failed') return '<span class="overlay fail" data-retry>' + esc(T('upload_failed')) + '</span>';
  if (p.status === 'unsupported') return '<span class="overlay fail">' + esc(T(p.reason === 'too_large' ? 'too_large' : 'unsupported')) + '</span>';
  return '';
}
const icon = {
  minus: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14"/></svg>',
  plus: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M12 5v14"/></svg>',
  x: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>',
  caret: '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>'
};
function photoInner(p) {
  const ln0 = p.lines[0], warn = p.status === 'done' && p.lines.some((ln) => lowRes(p, ln));
  const lines = p.lines.map((ln, i) => {
    const s = sizeById[ln.sizeId];
    const extras = (ln.fit === 'fit' ? ' · ' + T('fit_short') : '') + ln.addons.map((id) => { const a = ADDONS.find((x) => x.id === id); return a ? ' · ' + a.name : ''; }).join('');
    return '<div class="ln" data-line="' + i + '"><button type="button" class="lsize" data-lsize aria-label="' + esc(T('change_size')) + ' ' + esc(s ? s.name : '') + '">' + esc(s ? s.name : '?') + icon.caret + '</button>' +
      '<div class="stepper"><button type="button" data-dec aria-label="' + esc(T('less')) + '">' + icon.minus + '</button><span data-qty>' + ln.qty + '</span>' +
      '<button type="button" data-inc aria-label="' + esc(T('more')) + '">' + icon.plus + '</button></div>' +
      (extras ? '<small class="lx">' + esc(extras.slice(3)) + '</small>' : '') + '</div>';
  }).join('');
  const canAdd = p.lines.length < Math.min(B.maxLines, SIZES.length);
  return '<button type="button" class="sel" data-sel role="checkbox" aria-checked="' + !!p.sel + '" aria-label="' + esc(T('select_photo')) + ' ' + esc(p.name) + '"><i></i></button>' +
    '<button type="button" class="proofbox" data-crop aria-label="' + esc(T('crop_title')) + ' ' + esc(p.name) + '">' +
    '<span class="fname">' + esc(p.name) + '</span>' + sheetHtml(p, ln0) +
    (warn ? '<span class="badge-warn" data-testid="lowres"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M12 3l10 18H2z"/><path d="M12 10v5"/></svg>' + esc(T('low_res')) + '</span>' : '') +
    (p.dupOf ? '<span class="badge-dup">' + esc(T('dup_badge')) + '</span>' : '') +
    overlayHtml(p) + '</button>' +
    '<button type="button" class="x" data-remove aria-label="' + esc(T('remove')) + '">' + icon.x + '</button>' +
    '<div class="lines">' + lines + (canAdd ? '<button type="button" class="addline" data-addline>' + icon.plus + esc(T('add_size')) + '</button>' : '') + '</div>';
}
function renderPhotos() {
  const has = S.photos.length > 0;
  $('picker').hidden = has;
  $('photosWrap').hidden = !has;
  $('photoCount').textContent = T('photos_count', { n: S.photos.length });
  $('photos').innerHTML = S.photos.map((p) => '<div class="ph' + (p.sel ? ' on' : '') + '" data-key="' + p.key + '">' + photoInner(p) + '</div>').join('') +
    (S.photos.length < B.maxPhotos ? '<button type="button" class="add" id="addMore"><i>' + icon.plus.replace(/14/g, '18') + '</i>' + esc(T('add_photos')) + '</button>' : '');
}
function renderPhoto(p) {
  const el = document.querySelector('.ph[data-key="' + p.key + '"]');
  if (el) { el.innerHTML = photoInner(p); el.classList.toggle('on', !!p.sel); }
}
function renderProgress(p) {
  const el = document.querySelector('.ph[data-key="' + p.key + '"]');
  if (!el) return;
  const t = el.querySelector('[data-pct]'), b = el.querySelector('.overlay .bar i');
  if (t) t.textContent = T('uploading', { p: p.progress });
  if (b) b.style.width = p.progress + '%';
}

/* ---------- tính tiền ---------- */
/** Các dòng gửi lên máy chủ (chỉ ảnh đã tải xong). */
function items() {
  const out = [];
  S.photos.forEach((p) => {
    if (p.status !== 'done' || !p.id) return;
    p.lines.forEach((ln) => out.push({ photo_id: p.id, size_id: ln.sizeId, qty: ln.qty, addons: ln.addons, fit: ln.fit, crop: ln.fit === 'fill' ? cropOf(p, ln) : null }));
  });
  return out;
}
function zone() { return S.method === 'ship' ? (B.zones.find((z) => z.id === S.zoneId) || null) : null; }
function quoteNow() {
  const lines = items().map((i) => ({ size_id: i.size_id, qty: i.qty, addons: i.addons }));
  const z = zone();
  try { return localQuote(lines, CATALOG, null, z ? z.fee : null, B.freeShipFrom); } catch (e) { return null; }
}
const pendingUploads = () => S.photos.some((p) => p.status === 'processing' || p.status === 'uploading');
function sizeSummary(byQty) {
  return Object.keys(byQty).map((sid) => byQty[sid] + ' × ' + (sizeById[sid] ? sizeById[sid].name : '?')).join(' · ');
}
function hintText(q) {
  const sid = Object.keys(q.hints || {})[0];
  if (!sid || !sizeById[sid]) return '';
  const h = q.hints[sid];
  return T('tier_hint', { n: h.need, size: sizeById[sid].name, p: vnd(h.unit) });
}
function renderBar() {
  const local = quoteNow();
  const q = S.step === 2 && S.server ? S.server : local;
  const bar = document.querySelector('.bar-bottom');
  bar.classList.toggle('s2', S.step === 2);
  if (!q) return;
  $('barCount').textContent = q.qty ? T('pieces', { n: q.qty }) + ' · ' + sizeSummary(q.by_size) : T('pieces', { n: 0 });
  $('barTotal').textContent = vnd(q.total);
  const hint = hintText(q);
  $('barHint').textContent = hint;
  $('barHint').hidden = !hint;
  const lines = $('barLines');
  if (S.step === 2) {
    let html = '<div><span>' + esc(T('subtotal')) + '</span><span>' + vnd(q.subtotal) + '</span></div>';
    if (q.discount > 0) html += '<div class="disc"><span>' + esc(T('discount') + ' · ' + S.coupon) + '</span><span>−' + vnd(q.discount) + '</span></div>';
    html += '<div><span>' + esc(S.method === 'ship' ? (zone() && q.ship_fee === 0 ? T('free_ship') : T('fee')) : T('pickup_line')) + '</span><span>' + vnd(q.ship_fee) + '</span></div>';
    lines.innerHTML = html;
    lines.hidden = false;
    $('barCount').hidden = true;
    $('nextLabel').textContent = T('pay') + ' · ' + vnd(q.total);
    $('next').disabled = S.busy || q.qty < 1;
  } else {
    lines.hidden = true;
    $('barCount').hidden = false;
    const waiting = pendingUploads();
    $('nextLabel').textContent = waiting ? T('wait_uploads') : T('continue');
    $('next').disabled = waiting || q.qty < 1;
  }
  padForBar();
}
function padForBar() {
  const bar = document.querySelector('.bar-bottom');
  const fixed = getComputedStyle(bar).position === 'fixed';
  app.style.paddingBottom = fixed ? (bar.offsetHeight + 24) + 'px' : '';
}
window.addEventListener('resize', padForBar);

/* ---------- bước 2: giỏ hàng ---------- */
function renderCart() {
  const q = S.server || quoteNow();
  let k = 0;
  const rows = [];
  S.photos.forEach((p) => {
    if (p.status !== 'done') return;
    p.lines.forEach((ln, i) => {
      const s = sizeById[ln.sizeId], ql = q && q.lines[k] ? q.lines[k] : null;
      k++;
      const extras = [ln.fit === 'fit' ? T('fit_short') : T('fill_short')].concat(ln.addons.map((id) => { const a = ADDONS.find((x) => x.id === id); return a ? a.name : ''; }));
      rows.push('<tr data-key="' + p.key + '" data-line="' + i + '"><td class="th"><img alt="" src="' + esc(p.url || '') + '"></td>' +
        '<td><b>' + esc(s ? s.name : '?') + '</b><small>' + esc(extras.join(' · ')) + '</small>' + (ql ? '<small class="mono">' + vnd(ql.unit + ql.addon_unit) + ' / ' + esc(T('piece')) + '</small>' : '') + '</td>' +
        '<td><div class="stepper"><button type="button" data-dec aria-label="' + esc(T('less')) + '">' + icon.minus + '</button><span data-qty>' + ln.qty + '</span><button type="button" data-inc aria-label="' + esc(T('more')) + '">' + icon.plus + '</button></div></td>' +
        '<td class="num">' + (ql ? vnd(ql.total) : '') + '</td>' +
        '<td><button type="button" class="icon-btn" data-del aria-label="' + esc(T('remove_line')) + '">' + icon.x + '</button></td></tr>');
    });
  });
  $('cartBody').innerHTML = rows.join('');
  $('cartEmpty').hidden = rows.length > 0;
}
let quoteTimer = null, quoteSeq = 0;
function requestQuote(now) {
  clearTimeout(quoteTimer);
  quoteTimer = setTimeout(() => {
    if (!S.draft || S.step !== 2 || S.busy) return;
    const seq = ++quoteSeq;
    $('slots').setAttribute('aria-busy', 'true');
    api('POST', '/api/drafts/' + S.draft.track + '/quote', {
      items: items(), coupon: S.coupon, method: S.method, zone_id: S.zoneId, phone: $('phone').value.trim()
    }).then((j) => {
      if (seq !== quoteSeq) return;
      $('slots').removeAttribute('aria-busy');
      if (!j.ok) {
        S.server = null;
        if (j.error === 'rate_limited') couponMsg(T('err_rate'), 'err');
        else if (j.fields && j.fields.items) inlineErr('formErr', T('err_items_changed'));
        renderCart(); renderBar();
        return;
      }
      S.server = j.quote; S.sheets = j.sheets; S.couponInfo = j.coupon;
      S.slots = j.slots || [];
      if (S.slot && !S.slots.some((s) => s.value === S.slot)) S.slot = null;
      renderCoupon(); renderSlots(); renderCart(); renderBar();
    }, () => {
      if (seq !== quoteSeq) return;
      $('slots').removeAttribute('aria-busy');
      $('slotNote').textContent = T('err_network');
    });
  }, now ? 0 : 350);
}
function couponMsg(msg, kind) {
  const m = $('couponMsg');
  m.textContent = msg || '';
  m.hidden = !msg;
  m.className = 'notice ' + (kind || 'info');
}
function renderCoupon() {
  const c = S.couponInfo;
  $('couponRemove').hidden = !S.coupon;
  if (!S.coupon || !c) { couponMsg(''); return; }
  if (c.status === 'ok') {
    const q = S.server;
    couponMsg(q && q.discount > 0 ? T('coupon_ok', { code: c.code, p: vnd(q.discount) }) : (q && q.ship_waived ? T('coupon_ok_ship', { code: c.code }) : T('coupon_ok_plain', { code: c.code })), 'ok');
  } else {
    couponMsg(T('coupon_' + c.status), 'err');
  }
}

/* ---------- bước 2: nhận ảnh, khung giờ ---------- */
function renderMethods() {
  $('mPickup').setAttribute('aria-pressed', String(S.method === 'pickup'));
  $('mShip').setAttribute('aria-pressed', String(S.method === 'ship'));
  $('pickupBox').hidden = S.method !== 'pickup';
  $('shipBox').hidden = S.method !== 'ship';
  $('slotTitle').textContent = T(S.method === 'ship' ? 'slot_ship' : 'slot_pickup');
  const fees = B.zones.map((z) => z.fee);
  $('shipFrom').textContent = fees.length ? T('ship_from', { p: vnd(Math.min.apply(null, fees)) }) : '';
  $('mShip').hidden = !B.zones.length;
  $('zones').innerHTML = B.zones.map((z) => '<button type="button" role="radio" data-zone="' + z.id + '" aria-checked="' + (z.id === S.zoneId) + '"><span class="rd"></span><span class="nm">' + esc(z.name) + '</span><span class="fee">' + vnd(z.fee) + '</span></button>').join('');
}
function dayLabel(slot) {
  if (slot.day === 0) return T('today');
  if (slot.day === 1) return T('tomorrow');
  const d = slot.date.split('-');
  return d[2] + '/' + d[1];
}
function renderSlots() {
  const days = [];
  S.slots.forEach((s) => { if (days.indexOf(s.date) === -1) days.push(s.date); });
  if (S.slot) S.day = S.slot.slice(0, 10);
  if (!S.day || days.indexOf(S.day) === -1) S.day = days[0] || null;
  $('days').hidden = days.length < 1;
  $('days').innerHTML = days.map((d) => {
    const first = S.slots.find((s) => s.date === d);
    return '<button type="button" data-day="' + d + '" aria-pressed="' + (d === S.day) + '">' + esc(dayLabel(first)) + '<small>' + esc(first.time) + '+</small></button>';
  }).join('');
  $('slots').innerHTML = S.slots.filter((s) => s.date === S.day).map((s) => '<button type="button" class="slot" data-slot="' + esc(s.value) + '" aria-pressed="' + (s.value === S.slot) + '" aria-label="' + esc(dayLabel(s) + ' ' + s.time) + '">' + esc(s.time) + '</button>').join('');
  $('slotNote').textContent = S.slots.length ? T('cutoff_note', { t: B.cutoff }) + (S.sheets ? ' ' + T('sheets_note', { n: S.sheets }) : '') : T('no_slots');
}

/* ---------- kiểm tra & gửi đơn ---------- */
const PHONE_VN = /^0[2-9]\d{8}$/, PHONE_INT = /^\+[1-9]\d{6,14}$/;
function normPhone(v) {
  let s = v.replace(/[\s.\-()]/g, '');
  if (s.indexOf('00') === 0) s = '+' + s.slice(2);
  const m = s.match(/^\+84(\d{9})$/) || s.match(/^84([35789]\d{8})$/);
  if (m) s = '0' + m[1];
  return PHONE_VN.test(s) || PHONE_INT.test(s) ? s : null;
}
function fieldErr(id, msg) {
  const f = $(id);
  if (!f) return;
  const m = f.querySelector('.msg');
  f.classList.toggle('err', !!msg);
  if (m) { m.textContent = msg || ''; m.hidden = !msg; }
}
function inlineErr(id, msg) { const e = $(id); e.textContent = msg || ''; e.hidden = !msg; }
function clearErrors() {
  ['fName', 'fPhone', 'fAddress', 'fNote'].forEach((f) => fieldErr(f, ''));
  ['errMethod', 'errZone', 'errSlot', 'formErr'].forEach((e) => inlineErr(e, ''));
}
function validate() {
  clearErrors();
  let first = null;
  const bad = (el, fn) => { fn(); if (!first) first = el; };
  if (!S.method) bad($('mPickup'), () => inlineErr('errMethod', T('err_method')));
  if (S.method === 'ship') {
    if (!S.zoneId) bad($('zones'), () => inlineErr('errZone', T('err_zone')));
    if ($('address').value.trim().length < 5) bad($('address'), () => fieldErr('fAddress', T('err_address')));
  }
  if (!S.slot) bad($('slots'), () => inlineErr('errSlot', S.slots.length ? T('err_slot') : T('no_slots')));
  if ($('name').value.trim().length < 2) bad($('name'), () => fieldErr('fName', T('err_name')));
  if (!normPhone($('phone').value)) bad($('phone'), () => fieldErr('fPhone', T('err_phone')));
  if (first) { first.scrollIntoView({ behavior: 'smooth', block: 'center' }); if (first.focus) first.focus({ preventScroll: true }); }
  return !first;
}
function submit() {
  if (S.busy || !validate()) return;
  S.busy = true; renderBar();
  clearTimeout(quoteTimer); quoteSeq++; // không báo giá nữa khi đang chốt đơn
  $('nextLabel').textContent = T('sending');
  const body = {
    items: items(), coupon: S.coupon, method: S.method, zone_id: S.zoneId, address: $('address').value.trim(), slot: S.slot,
    name: $('name').value.trim(), phone: $('phone').value.trim(), note: $('note').value.trim()
  };
  api('POST', '/api/drafts/' + S.draft.track + '/submit', body).then((j) => {
    if (j.ok) { clearSaved(); window.location.href = '/don/' + j.track; return; }
    S.busy = false; renderBar();
    if (j.error === 'validation') {
      const f = j.fields || {};
      if (f.slot) { inlineErr('errSlot', T('err_slot_taken')); requestQuote(true); }
      if (f.name) fieldErr('fName', T('err_name'));
      if (f.phone) fieldErr('fPhone', T('err_phone'));
      if (f.address) fieldErr('fAddress', T('err_address'));
      if (f.zone) inlineErr('errZone', T('err_zone'));
      if (f.method) inlineErr('errMethod', T('err_method'));
      if (f.note) fieldErr('fNote', T('err_note'));
      if (f.coupon) { S.couponInfo = { code: S.coupon, status: f.coupon }; renderCoupon(); $('coupon').scrollIntoView({ block: 'center' }); }
      if (f.items) inlineErr('formErr', f.items === 'empty' ? T('err_photos') : T('err_items_changed'));
      return;
    }
    if (j.error === 'already_submitted' || j.status === 409) { clearSaved(); window.location.href = '/don/' + S.draft.track; return; }
    inlineErr('formErr', j.error === 'not_accepting' ? T('err_not_accepting') : j.error === 'payment_not_configured' ? T('err_payment') : j.error === 'rate_limited' ? T('err_rate') : T('err_generic'));
  }, () => { S.busy = false; renderBar(); inlineErr('formErr', T('err_network')); });
}

/* ---------- chuyển bước ---------- */
function goStep(n, fromPop) {
  S.step = n;
  $('step1').hidden = n !== 1;
  $('step2').hidden = n !== 2;
  $('stepTitle').textContent = T(n === 1 ? 'size_title' : 'receive_title');
  $('stepNo').textContent = '0' + n + ' / 03';
  document.querySelectorAll('.steps [data-s]').forEach((el) => el.classList.toggle('on', +el.getAttribute('data-s') <= n));
  if (n === 2) {
    if (!fromPop) history.pushState({ step: 2 }, '', '#nhan-anh');
    S.server = null;
    renderMethods(); renderCart(); renderCoupon(); requestQuote(true);
  }
  inlineErr('formErr', '');
  renderBar();
  window.scrollTo(0, 0);
}
window.addEventListener('popstate', () => { if (S.step === 2) goStep(1, true); });

/* ---------- hộp thoại ---------- */
function modal(label, html, onReady) {
  const m = document.createElement('div');
  m.className = 'modal';
  m.setAttribute('role', 'dialog'); m.setAttribute('aria-modal', 'true'); m.setAttribute('aria-label', label);
  m.innerHTML = '<div class="box"><div class="modal-head"><h2>' + esc(label) + '</h2><button type="button" class="icon-btn" data-close aria-label="' + esc(T('cancel')) + '">' + icon.x.replace(/14/g, '18') + '</button></div>' + html + '</div>';
  document.body.appendChild(m);
  document.body.style.overflow = 'hidden';
  const trigger = document.activeElement;
  function close() { document.body.style.overflow = ''; m.remove(); document.removeEventListener('keydown', onKey); if (trigger && trigger.focus) trigger.focus(); }
  function onKey(e) { if (e.key === 'Escape') close(); }
  document.addEventListener('keydown', onKey);
  m.addEventListener('click', (e) => { if (e.target === m || e.target.closest('[data-close]')) close(); });
  onReady(m, close);
  return m;
}
/** Chọn khổ cho một dòng (đổi khổ, hoặc thêm dòng khổ khác). */
function sizeMenu(p, lineIdx) {
  const used = p.lines.map((ln) => ln.sizeId);
  const cur = lineIdx == null ? null : p.lines[lineIdx].sizeId;
  const opts = SIZES.filter((s) => s.id === cur || used.indexOf(s.id) === -1);
  modal(lineIdx == null ? T('add_size_title') : T('change_size'), '<div class="menu" role="listbox">' + opts.map((s) =>
    '<button type="button" role="option" data-pick="' + s.id + '" aria-selected="' + (s.id === cur) + '"><b>' + esc(s.name) + '</b><span class="mono">' + vnd(s.price) + '</span></button>').join('') + '</div>',
  (m, close) => {
    m.querySelector('.menu').addEventListener('click', (e) => {
      const b = e.target.closest('[data-pick]');
      if (!b) return;
      const sid = +b.getAttribute('data-pick');
      if (lineIdx == null) p.lines.push(newLine({ sizeId: sid, fit: p.lines[0].fit }));
      else { setLineSize(p, p.lines[lineIdx], sid); mergeLines(p); }
      close(); renderPhoto(p); renderBulk(); renderBar(); save();
    });
    const first = m.querySelector('[aria-selected="true"]') || m.querySelector('[data-pick]');
    if (first) first.focus();
  });
}
/** Căn khung: mỗi dòng in tràn có khung riêng (khổ khác nhau thì tỉ lệ khác nhau). */
function openCrop(p, startLine) {
  const fills = p.lines.map((ln, i) => i).filter((i) => p.lines[i].fit === 'fill');
  if (!p.url || !p.w || !fills.length) return;
  let li = fills.indexOf(startLine) !== -1 ? startLine : fills[0];
  const tabs = fills.length > 1 ? '<div class="seg" role="tablist">' + fills.map((i) => '<button type="button" role="tab" data-tab="' + i + '" aria-selected="' + (i === li) + '">' + esc(sizeById[p.lines[i].sizeId].name) + '</button>').join('') + '</div>' : '';
  modal(T('crop_title'), tabs + '<div class="stage" data-stage><img alt="" src="' + esc(p.url) + '"><span class="grid3"></span><span class="frame"></span></div>' +
    '<p class="hint" style="margin:0;text-align:center">' + esc(T('crop_hint')) + '</p>' +
    '<label class="zoom"><span class="label">' + esc(T('zoom')) + '</span><input type="range" min="1" max="4" step="0.01" value="1" data-zoom></label>' +
    '<div class="actions"><button type="button" class="btn ghost" data-reset>' + esc(T('reset')) + '</button><button type="button" class="btn" data-done>' + esc(T('done')) + '</button></div>',
  (m, close) => {
    const stage = m.querySelector('[data-stage]'), img = stage.querySelector('img'), zoomEl = m.querySelector('[data-zoom]');
    let W, H, base, z, dw, dh, ox, oy;
    const pending = {};
    function clamp() { ox = Math.min(0, Math.max(W - dw, ox)); oy = Math.min(0, Math.max(H - dh, oy)); }
    function paint() { img.style.width = dw + 'px'; img.style.height = dh + 'px'; img.style.left = ox + 'px'; img.style.top = oy + 'px'; zoomEl.value = z; }
    function current() { return { x: Math.max(0, -ox / dw * 100), y: Math.max(0, -oy / dh * 100), w: Math.min(100, W / dw * 100), h: Math.min(100, H / dh * 100) }; }
    function load(i, crop) {
      const s = sizeById[p.lines[i].sizeId], o = orient(p.w, p.h, s.w, s.h);
      const maxW = Math.min(m.querySelector('.box').clientWidth - 40, 440), maxH = Math.min(window.innerHeight * 0.5, 440);
      const ratio = o[0] / o[1];
      W = maxW; H = W / ratio;
      if (H > maxH) { H = maxH; W = H * ratio; }
      W = Math.round(W); H = Math.round(H);
      stage.style.width = W + 'px'; stage.style.height = H + 'px';
      base = Math.max(W / p.w, H / p.h);
      const c = crop || cropOf(p, p.lines[i]);
      z = Math.max(1, Math.min(4, (W / (c.w / 100)) / (p.w * base)));
      dw = p.w * base * z; dh = p.h * base * z;
      ox = -c.x / 100 * dw; oy = -c.y / 100 * dh;
      clamp(); paint();
    }
    function setZoom(nz, fx, fy) {
      fx = fx == null ? W / 2 : fx; fy = fy == null ? H / 2 : fy;
      const px = (fx - ox) / dw, py = (fy - oy) / dh;
      z = Math.max(1, Math.min(4, nz));
      dw = p.w * base * z; dh = p.h * base * z;
      ox = fx - px * dw; oy = fy - py * dh;
      clamp(); paint();
    }
    load(li);
    const pts = {};
    let start = null;
    function snapshot() {
      const ids = Object.keys(pts), a = pts[ids[0]], b = pts[ids[1]];
      return ids.length === 2 ? { n: 2, z, d: Math.hypot(a.x - b.x, a.y - b.y) || 1 } : { n: 1, x: a.x, y: a.y, ox, oy };
    }
    stage.addEventListener('pointerdown', (e) => { stage.setPointerCapture(e.pointerId); pts[e.pointerId] = { x: e.clientX, y: e.clientY }; start = snapshot(); });
    stage.addEventListener('pointermove', (e) => {
      if (!pts[e.pointerId]) return;
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      const ids = Object.keys(pts);
      if (ids.length === 1 && start && start.n === 1) { ox = start.ox + (e.clientX - start.x); oy = start.oy + (e.clientY - start.y); clamp(); paint(); }
      else if (ids.length === 2 && start && start.n === 2) {
        const a = pts[ids[0]], b = pts[ids[1]], d = Math.hypot(a.x - b.x, a.y - b.y), r = stage.getBoundingClientRect();
        setZoom(start.z * d / start.d, (a.x + b.x) / 2 - r.left, (a.y + b.y) / 2 - r.top);
      }
    });
    const up = (e) => { delete pts[e.pointerId]; start = Object.keys(pts).length ? snapshot() : null; };
    stage.addEventListener('pointerup', up); stage.addEventListener('pointercancel', up);
    stage.addEventListener('wheel', (e) => { e.preventDefault(); const r = stage.getBoundingClientRect(); setZoom(z * (e.deltaY < 0 ? 1.08 : 1 / 1.08), e.clientX - r.left, e.clientY - r.top); }, { passive: false });
    stage.tabIndex = 0;
    stage.addEventListener('keydown', (e) => {
      const step = 10, k = { ArrowLeft: [step, 0], ArrowRight: [-step, 0], ArrowUp: [0, step], ArrowDown: [0, -step] }[e.key];
      if (k) { e.preventDefault(); ox += k[0]; oy += k[1]; clamp(); paint(); }
      if (e.key === '+' || e.key === '=') setZoom(z * 1.1);
      if (e.key === '-') setZoom(z / 1.1);
    });
    zoomEl.addEventListener('input', () => setZoom(parseFloat(zoomEl.value)));
    m.addEventListener('click', (e) => {
      const tab = e.target.closest('[data-tab]');
      if (tab) {
        pending[li] = current();
        li = +tab.getAttribute('data-tab');
        m.querySelectorAll('[data-tab]').forEach((b) => b.setAttribute('aria-selected', String(+b.getAttribute('data-tab') === li)));
        load(li, pending[li]);
        return;
      }
      if (e.target.closest('[data-reset]')) { const s = sizeById[p.lines[li].sizeId]; load(li, defaultCrop(p.w, p.h, s.w, s.h)); return; }
      if (e.target.closest('[data-done]')) {
        pending[li] = current();
        Object.keys(pending).forEach((i) => { p.lines[i].crop = pending[i]; });
        renderPhoto(p); save(); close();
      }
    });
    m.querySelector('[data-done]').focus();
  });
}

/* ---------- sự kiện bước 1 ---------- */
$('sizes').addEventListener('click', (e) => {
  const b = e.target.closest('.size');
  if (!b) return;
  const id = +b.getAttribute('data-id');
  S.def.sizeId = id;
  target().forEach((p) => { p.lines.forEach((ln) => setLineSize(p, ln, id)); mergeLines(p); });
  S.def.addons = S.def.addons.filter((aid) => { const a = ADDONS.find((x) => x.id === aid); return a && addonApplies(a, id); });
  renderPhotos(); renderBulk(); renderBar(); save();
});
function setFit(fit) {
  S.def.fit = fit;
  target().forEach((p) => p.lines.forEach((ln) => { ln.fit = fit; }));
  renderPhotos(); renderBulk(); save();
}
$('modeFill').addEventListener('click', () => setFit('fill'));
$('modeFit').addEventListener('click', () => setFit('fit'));
$('addons').addEventListener('click', (e) => {
  const b = e.target.closest('[data-addon]');
  if (!b) return;
  const id = +b.getAttribute('data-addon'), a = ADDONS.find((x) => x.id === id);
  const on = b.getAttribute('aria-checked') !== 'true';
  target().forEach((p) => p.lines.forEach((ln) => {
    const i = ln.addons.indexOf(id);
    if (on && i === -1 && addonApplies(a, ln.sizeId)) ln.addons.push(id);
    if (!on && i !== -1) ln.addons.splice(i, 1);
  }));
  const di = S.def.addons.indexOf(id);
  if (on && di === -1) S.def.addons.push(id);
  if (!on && di !== -1) S.def.addons.splice(di, 1);
  renderPhotos(); renderBulk(); renderBar(); save();
});
$('bulkQtyRow').addEventListener('click', (e) => {
  const d = e.target.closest('[data-binc]') ? 1 : e.target.closest('[data-bdec]') ? -1 : 0;
  if (!d) return;
  const q = common((ln) => ln.qty);
  const next = Math.max(1, Math.min(MAX_QTY_LINE, (q == null ? 1 : q) + d));
  S.photos.filter((p) => p.sel).forEach((p) => p.lines.forEach((ln) => { ln.qty = next; }));
  renderPhotos(); renderBulk(); renderBar(); save();
});
$('selAll').addEventListener('click', () => {
  const all = S.photos.every((p) => p.sel);
  S.photos.forEach((p) => { p.sel = !all; });
  renderPhotos(); renderBulk();
});
$('selClear').addEventListener('click', () => { S.photos.forEach((p) => { p.sel = false; }); renderPhotos(); renderBulk(); });
$('dupRemove').addEventListener('click', () => { S.photos.filter((p) => p.dupOf).forEach(removePhoto); });
$('dupKeep').addEventListener('click', () => { dupIgnored = true; $('dupBox').hidden = true; });
$('pickBtn').addEventListener('click', () => $('file').click());
$('file').addEventListener('change', function () { addFiles(this.files); this.value = ''; });
$('photos').addEventListener('click', (e) => {
  if (e.target.closest('#addMore')) { $('file').click(); return; }
  const el = e.target.closest('.ph');
  if (!el) return;
  const p = S.photos.find((x) => x.key === +el.getAttribute('data-key'));
  if (!p) return;
  const lnEl = e.target.closest('[data-line]'), li = lnEl ? +lnEl.getAttribute('data-line') : 0, ln = p.lines[li];
  if (e.target.closest('[data-remove]')) { removePhoto(p); return; }
  if (e.target.closest('[data-sel]')) { p.sel = !p.sel; renderPhoto(p); renderBulk(); return; }
  if (e.target.closest('[data-retry]')) { p.status = 'uploading'; renderPhoto(p); enqueue(p); renderBar(); return; }
  if (e.target.closest('[data-inc]')) { ln.qty = Math.min(MAX_QTY_LINE, ln.qty + 1); el.querySelectorAll('[data-qty]')[li].textContent = ln.qty; renderBar(); save(); return; }
  if (e.target.closest('[data-dec]')) {
    if (ln.qty > 1) { ln.qty--; el.querySelectorAll('[data-qty]')[li].textContent = ln.qty; }
    else if (p.lines.length > 1) { p.lines.splice(li, 1); renderPhoto(p); renderBulk(); }
    renderBar(); save(); return;
  }
  if (e.target.closest('[data-lsize]')) { sizeMenu(p, li); return; }
  if (e.target.closest('[data-addline]')) { sizeMenu(p, null); return; }
  if (e.target.closest('[data-crop]')) openCrop(p, 0);
});
['dragenter', 'dragover'].forEach((ev) => app.addEventListener(ev, (e) => { if (S.step !== 1) return; e.preventDefault(); $('picker').classList.add('drag'); }));
['dragleave', 'drop'].forEach((ev) => app.addEventListener(ev, (e) => {
  if (S.step !== 1) return;
  e.preventDefault(); $('picker').classList.remove('drag');
  if (ev === 'drop' && e.dataTransfer) addFiles(e.dataTransfer.files);
}));
$('next').addEventListener('click', () => {
  if (S.step === 1) {
    if (S.photos.some((p) => p.status === 'failed')) { showPhotoErr(T('upload_failed')); return; }
    const q = quoteNow();
    if (!q || q.qty < 1 || pendingUploads()) return;
    showPhotoErr('');
    goStep(2);
  } else submit();
});
$('back').addEventListener('click', (e) => { if (S.step === 2) { e.preventDefault(); history.back(); } });

/* ---------- sự kiện bước 2 ---------- */
$('cartBody').addEventListener('click', (e) => {
  const tr = e.target.closest('tr[data-key]');
  if (!tr) return;
  const p = S.photos.find((x) => x.key === +tr.getAttribute('data-key')), li = +tr.getAttribute('data-line');
  if (!p || !p.lines[li]) return;
  const ln = p.lines[li];
  if (e.target.closest('[data-inc]')) ln.qty = Math.min(MAX_QTY_LINE, ln.qty + 1);
  else if (e.target.closest('[data-dec]')) ln.qty = Math.max(1, ln.qty - 1);
  else if (e.target.closest('[data-del]')) {
    if (p.lines.length > 1) p.lines.splice(li, 1); else { removePhoto(p); }
  } else return;
  S.server = null;
  renderPhoto(p); renderCart(); renderBar(); save(); requestQuote();
});
function applyCoupon() {
  S.coupon = $('coupon').value.trim().toUpperCase().replace(/[^A-Z0-9_-]/g, '');
  $('coupon').value = S.coupon;
  S.couponInfo = null;
  if (!S.coupon) couponMsg('');
  save(); requestQuote(true);
}
$('couponApply').addEventListener('click', applyCoupon);
$('coupon').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); applyCoupon(); } });
$('couponRemove').addEventListener('click', () => { $('coupon').value = ''; applyCoupon(); });
$('mPickup').addEventListener('click', () => { S.method = 'pickup'; inlineErr('errMethod', ''); renderMethods(); renderBar(); save(); requestQuote(true); });
$('mShip').addEventListener('click', () => { S.method = 'ship'; inlineErr('errMethod', ''); renderMethods(); renderBar(); save(); requestQuote(true); });
$('zones').addEventListener('click', (e) => {
  const b = e.target.closest('[data-zone]');
  if (!b) return;
  S.zoneId = +b.getAttribute('data-zone'); inlineErr('errZone', ''); renderMethods(); renderBar(); save(); requestQuote(true);
});
$('days').addEventListener('click', (e) => {
  const b = e.target.closest('[data-day]');
  if (!b) return;
  S.day = b.getAttribute('data-day');
  if (S.slot && S.slot.slice(0, 10) !== S.day) S.slot = null;
  renderSlots();
});
$('slots').addEventListener('click', (e) => {
  const b = e.target.closest('[data-slot]');
  if (!b) return;
  S.slot = b.getAttribute('data-slot'); inlineErr('errSlot', ''); renderSlots();
});
['name', 'phone', 'address', 'note'].forEach((id) => {
  $(id).addEventListener('input', () => { fieldErr('f' + id.charAt(0).toUpperCase() + id.slice(1), ''); save(); });
});
$('phone').addEventListener('blur', function () {
  const n = normPhone(this.value);
  if (this.value && !n) fieldErr('fPhone', T('err_phone'));
  if (n && S.coupon) requestQuote(true); // mã giới hạn theo số điện thoại
});
window.addEventListener('beforeunload', (e) => { if (pendingUploads()) { e.preventDefault(); e.returnValue = ''; } });

/* ---------- khởi động ---------- */
$('shopAddr').textContent = B.shopAddress;
$('shopHours').textContent = T('hours', { open: B.open, close: B.close });
if (B.mapUrl) { $('mapLink').href = B.mapUrl; $('mapLink').hidden = false; }
renderBulk(); renderPhotos(); renderBar();
if (location.hash === '#nhan-anh') history.replaceState(null, '', location.pathname + location.search);

function restore(saved) {
  S.draft = saved.draft;
  if (saved.def && sizeById[saved.def.sizeId]) S.def = { sizeId: saved.def.sizeId, fit: saved.def.fit === 'fit' ? 'fit' : 'fill', addons: (saved.def.addons || []).filter((id) => ADDONS.some((a) => a.id === id)) };
  S.method = saved.method || null;
  S.zoneId = saved.zoneId || null;
  S.coupon = saved.coupon || '';
  $('coupon').value = S.coupon;
  $('name').value = saved.name || ''; $('phone').value = saved.phone || '';
  $('address').value = saved.address || ''; $('note').value = saved.note || '';
  return api('GET', '/api/drafts/' + S.draft.track).then((j) => {
    if (!j.ok) { S.draft = null; clearSaved(); return; }
    if (j.submitted) { clearSaved(); window.location.href = '/don/' + S.draft.track; return; }
    const meta = {}, order = {};
    (saved.photos || []).forEach((p, i) => { meta[p.id] = p; order[p.id] = i; });
    j.photos.sort((a, b) => (order[a.id] != null ? order[a.id] : 1e6 + a.id) - (order[b.id] != null ? order[b.id] : 1e6 + b.id));
    S.photos = j.photos.map((p) => {
      const m = meta[p.id] || {};
      const lines = (m.lines || []).filter((ln) => sizeById[ln.sizeId]).map((ln) => ({
        sizeId: ln.sizeId, qty: Math.max(1, Math.min(MAX_QTY_LINE, ln.qty | 0)), fit: ln.fit === 'fit' ? 'fit' : 'fill',
        addons: (ln.addons || []).filter((id) => { const a = ADDONS.find((x) => x.id === id); return a && addonApplies(a, ln.sizeId); }), crop: ln.crop || null
      }));
      return { key: ++keySeq, id: p.id, name: p.name, w: p.w, h: p.h, lines: lines.length ? lines : [newLine()], url: p.thumb, status: 'done', sel: false };
    });
    renderBulk(); renderPhotos(); renderBar();
  }, () => { /* mạng lỗi: giữ nguyên */ });
}

/** Ảnh chia sẻ từ thư viện ảnh (Android: Chia sẻ → Ảnh Trong Ngày), được service worker cất tạm. */
function takeShared() {
  if (!/[?&]share=1/.test(location.search) || !('caches' in window)) return Promise.resolve();
  history.replaceState(null, '', location.pathname);
  return caches.open('share-inbox').then((c) => c.keys().then((keys) => Promise.all(keys.map((k) => c.match(k).then((r) => r.blob().then((b) => {
    const name = decodeURIComponent(r.headers.get('X-Name') || 'anh.jpg');
    c.delete(k);
    return new File([b], name, { type: b.type || r.headers.get('Content-Type') || 'image/jpeg' });
  })))))).then((files) => { if (files.length) addFiles(files); }).catch(() => { /* không đọc được thì bỏ qua */ });
}

let saved = null;
try { saved = JSON.parse(sessionStorage.getItem(STORE) || 'null'); } catch (e) { /* bỏ qua */ }
(saved && saved.draft ? restore(saved) : Promise.resolve()).then(takeShared).then(() => {
  app.setAttribute('data-ready', '1');
});
if (!B.accepting) { $('next').disabled = true; inlineErr('formErr', T('err_not_accepting')); $('pickBtn').disabled = true; }
