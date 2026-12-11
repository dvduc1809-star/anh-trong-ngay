/*
 * Ảnh Trong Ngày — luồng đặt in (bước 1: ảnh & khổ, bước 2: giỏ, nhận ảnh & liên hệ).
 * Mỗi ảnh có một hoặc nhiều DÒNG (khổ, số tấm, chế độ in, tuỳ chọn thêm, khung cắt). Server tính lại mọi thứ khi chốt đơn.
 */
import { lineGeometry, adaptCropTo, rotatedDims, linePaper, ROTATIONS, FILTERS, BORDERS } from './geometry.js';
import { profileOfFile, isSrgb } from './icc.js';
import { detectFaces, warm as warmFaces } from './faces.js';
import { quote as localQuote, nextTier } from './pricing.js';
import { readTakenAt } from './exif.js';
import { signature, sameImage } from './phash.js';
import { createDesigns } from './designs.js';

const app = document.getElementById('app');
if (app) start();

function start() {
  const B = JSON.parse(app.getAttribute('data-boot'));
  const I = B.i18n || {};
  const STORE = 'atn_draft_v2';
  const DUP_BITS = 5;

  const T = (k, vars) => {
    let s = I[k] != null ? I[k] : k;
    if (vars) Object.keys(vars).forEach((v) => { s = s.split('{' + v + '}').join(vars[v]); });
    return s;
  };
  const $ = (id) => document.getElementById(id);
  const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  // Tiền luôn kiểu Việt Nam "1.500.000 ₫" ở mọi ngôn ngữ (SPEC 11, khớp I18n::vnd)
  const num = (n) => String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  const vnd = (n) => (n < 0 ? '−' : '') + num(Math.abs(n)) + '\u00a0₫';
  const WD = (I.fmt_wd || '').split(','), MON = (I.fmt_mon || '').split(',');
  // Ngày theo mẫu từ điển (khớp I18n::date): {wd} {d} {m} {dd} {mm} {mon} {y}
  const fmtDate = (iso, pattern) => {
    const [y, m, d] = iso.split('-').map(Number);
    const wd = new Date(Date.UTC(y, m - 1, d)).getUTCDay();
    return String(I['fmt_' + pattern] || '{d}/{m}').replace(/\{(wd|dd|mm|d|m|mon|y)\}/g, (_, k) => ({
      wd: WD[wd] || '', dd: String(d).padStart(2, '0'), mm: String(m).padStart(2, '0'), d: String(d), m: String(m), mon: MON[m - 1] || '', y: String(y),
    }[k]));
  };
  const ICON = {
    x: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>',
    minus: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14"/></svg>',
    plus: '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M12 5v14"/></svg>',
    warn: '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" aria-hidden="true"><path d="M12 3l10 18H2z"/><path d="M12 10v5"/></svg>',
    tick: '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="3.4" aria-hidden="true"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>',
  };

  /* ---------- danh mục ---------- */
  const SIZE = {};
  B.sizes.forEach((s) => { SIZE[s.id] = s; });
  const ADDON = {};
  B.addons.forEach((a) => { ADDON[a.id] = a; });
  const CAT = { sizes: {}, addons: {} };
  B.sizes.forEach((s) => { CAT.sizes[s.id] = { price: s.price, tiers: s.tiers }; });
  B.addons.forEach((a) => { CAT.addons[a.id] = { price: a.price }; });
  // Ảnh thẻ (SPEC 4): mẫu tính giá như một khổ (giá mỗi bộ); tuỳ chọn thêm (ép plastic) áp dụng cho cả mẫu ảnh thẻ
  const PRESET = {};
  (B.idPresets || []).forEach((p) => { PRESET[p.id] = p; CAT.sizes[p.id] = { price: p.price, tiers: [] }; });
  (B.idAddons || []).forEach((a) => {
    if (ADDON[a.id]) ADDON[a.id].sizes = ADDON[a.id].sizes.concat(a.sizes.filter((x) => ADDON[a.id].sizes.indexOf(x) === -1));
    else { ADDON[a.id] = Object.assign({}, a); CAT.addons[a.id] = { price: a.price }; }
  });
  // Polaroid, collage, sticker (giai đoạn 7): khổ tính giá như khổ in; tuỳ chọn thêm áp dụng cho khổ của loại đó
  (B.design || []).forEach((d) => {
    d.sizes.forEach((s) => { CAT.sizes[s.id] = { price: s.price, tiers: s.tiers }; });
    (d.addons || []).forEach((a) => {
      if (ADDON[a.id]) ADDON[a.id].sizes = ADDON[a.id].sizes.concat(a.sizes.filter((x) => ADDON[a.id].sizes.indexOf(x) === -1));
      else { ADDON[a.id] = Object.assign({}, a); CAT.addons[a.id] = { price: a.price }; }
    });
  });
  const defaultSizeId = SIZE[B.defaultSize] ? B.defaultSize : (B.sizes[0] ? B.sizes[0].id : null);
  const applies = (aid, sid) => !!ADDON[aid] && ADDON[aid].sizes.indexOf(sid) !== -1;

  /* ---------- trạng thái ---------- */
  const S = {
    step: 1, photos: [], selecting: false, selected: new Set(),
    def: { sizeId: defaultSizeId, fit: 'fill', addons: [] },
    method: null, zoneId: null, slot: null, slots: [], day: null, draft: null, busy: false,
    coupon: '', q: null, qv: 0, sheets: 1, pay: B.bank === false && B.cash ? 'cash' : 'bank',
    ids: [],
    notify: null, // kênh thông báo khách chọn; null = mặc định
  };
  let keySeq = 0;

  function newLine(sizeId, from) {
    const sid = SIZE[sizeId] ? sizeId : defaultSizeId;
    const base = from || S.def;
    return { key: ++keySeq, sizeId: sid, qty: 1, fit: base.fit === 'fit' ? 'fit' : 'fill', addons: (base.addons || []).filter((a) => applies(a, sid)), crop: null,
      rotate: 0, landscape: null, filter: FILTERS.includes(base.filter) ? base.filter : 'none', border: 0, date: false };
  }
  const isDone = (p) => p.status === 'done' && p.id;
  /* Hình học một dòng (khớp App\Images::lineGeometry): ảnh đã xoay, giấy theo hướng, khung cắt (cắt thông minh theo khuôn mặt) */
  const geo = (p, l) => {
    const s = SIZE[l.sizeId];
    return lineGeometry(p.w || 1, p.h || 1, p.faces || [], s.w, s.h, l, l.fit, l.crop, !!B.smartCrop, B.warnDpi);
  };
  const lineCrop = (p, l) => geo(p, l).crop;
  const lineLow = (p, l) => p.w > 0 && geo(p, l).low;
  /* Đổi khổ / hướng / xoay: giữ tâm khung khách đã chỉnh */
  function reshape(p, l, change) {
    const before = l.crop && p.w ? geo(p, l) : null;
    change();
    if (before) {
      const g = geo(Object.assign({}, p), Object.assign({}, l, { crop: null }));
      l.crop = (before.rw === g.rw) ? adaptCropTo(l.crop, g.rw, g.rh, g.pw, g.ph) : null;
    }
  }
  /* Ảnh nhỏ đã xoay để xem trước (tạo một lần mỗi góc) */
  function rotUrl(p, rot) {
    if (!rot || !p.url) return p.url;
    p.rot = p.rot || {};
    if (p.rot[rot] !== undefined) return p.rot[rot];
    p.rot[rot] = null;
    const img = new Image();
    img.onload = () => {
      const c = document.createElement('canvas'), w = img.naturalWidth, h = img.naturalHeight;
      c.width = rot % 180 ? h : w; c.height = rot % 180 ? w : h;
      const ctx = c.getContext('2d');
      ctx.translate(c.width / 2, c.height / 2); ctx.rotate(rot * Math.PI / 180); ctx.drawImage(img, -w / 2, -h / 2);
      c.toBlob((b) => { c.width = c.height = 0; if (b) { p.rot[rot] = URL.createObjectURL(b); renderPhoto(p); if (S.step === 2) renderCart(); } }, 'image/jpeg', 0.85);
    };
    img.src = p.url;
    return null;
  }
  const dateText = (taken) => {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(taken || '');
    return m ? "'" + m[1].slice(2) + ' ' + (+m[2]) + ' ' + (+m[3]) : '';
  };
  function allLines() {
    const out = [];
    S.photos.forEach((p) => { if (isDone(p)) p.lines.forEach((l) => out.push({ p, l })); });
    return out;
  }
  const idItems = () => S.ids.filter((x) => x.id && PRESET[x.preset]);
  const pricingLines = () => allLines().map(({ l }) => ({ size_id: l.sizeId, qty: l.qty, addon_ids: l.addons }))
    .concat(idItems().map((x) => ({ size_id: x.preset, qty: x.qty, addon_ids: x.addons })))
    .concat(D ? D.pricingLines() : []);
  function zoneFee() {
    if (S.method !== 'ship') return null;
    const z = B.zones.find((x) => x.id === S.zoneId);
    return z ? z.fee : null;
  }
  const lq = () => localQuote(pricingLines(), CAT, zoneFee(), B.freeShipFrom);
  const targets = () => (S.selecting && S.selected.size ? S.photos.filter((p) => S.selected.has(p.key)) : S.photos);

  /* ---------- lưu tạm trong phiên ---------- */
  let saveTimer = null;
  let savePending = false;
  function save() {
    clearTimeout(saveTimer);
    savePending = true;
    saveTimer = setTimeout(writeSaved, 200);
  }
  // rời trang ngay sau khi sửa (vd tải lại trang): ghi luôn, không chờ hẹn giờ
  window.addEventListener('pagehide', () => { if (savePending) { clearTimeout(saveTimer); writeSaved(); } });
  function writeSaved() {
    savePending = false;
    if (!S.draft) return;
    try {
      sessionStorage.setItem(STORE, JSON.stringify({
        draft: S.draft, def: S.def, method: S.method, zoneId: S.zoneId, coupon: S.coupon,
        photos: S.photos.filter((p) => p.id).map((p) => ({ id: p.id, lines: p.lines.map((l) => ({ sizeId: l.sizeId, qty: l.qty, fit: l.fit, addons: l.addons, crop: l.crop, rotate: l.rotate, landscape: l.landscape, filter: l.filter, border: l.border, date: l.date })) })),
        ids: S.ids.filter((x) => x.id).map((x) => ({ id: x.id, qty: x.qty, addons: x.addons })),
        designs: D ? D.serialize() : [],
        name: $('name').value, phone: $('phone').value, address: $('address').value, note: $('note').value,
        email: $('email').value, app: $('contactApp').value, appId: $('contactId').value, pay: S.pay, notify: S.notify,
      }));
    } catch (e) { /* bộ nhớ đầy hoặc chế độ riêng tư */ }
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

  /* ---------- polaroid / collage / sticker (giai đoạn 7) ---------- */
  let D = null;
  /** Tải một ảnh dùng trong polaroid / collage / sticker (kind=part). Trả về thông tin ảnh để vẽ và tính khung cắt. */
  function uploadPart(file, onProgress) {
    if (!/^image\//.test(file.type) && !isHeic(file)) return Promise.reject(new Error(T('d_upload_err')));
    if (B.smartCrop) warmFaces();
    return Promise.all([prepare(file), readTakenAt(file)]).then(([r, taken]) => ensureDraft().then(() => new Promise((resolve, reject) => {
      const x = new XMLHttpRequest(), fd = new FormData();
      fd.append('photo', r.blob, (file.name || 'anh').replace(/\.(heic|heif|png|webp)$/i, '') + (/\.jpe?g$/i.test(file.name || '') ? '' : '.jpg'));
      fd.append('kind', 'part');
      if (taken) fd.append('taken_at', taken);
      if (r.faces && r.faces.length) fd.append('faces', JSON.stringify(r.faces));
      x.open('POST', '/api/drafts/' + S.draft.track + '/photos');
      x.setRequestHeader('X-Draft-Token', S.draft.token);
      x.setRequestHeader('Accept', 'application/json');
      x.timeout = 120000;
      x.upload.onprogress = (e) => { if (e.lengthComputable && onProgress) onProgress(Math.round(e.loaded / e.total * 100)); };
      x.onload = () => {
        let j = {};
        try { j = JSON.parse(x.responseText); } catch (e) { /* không phải JSON */ }
        if (x.status === 201 && j.ok) {
          resolve({ id: j.photo.id, w: j.photo.w, h: j.photo.h, faces: j.photo.faces || [], taken: j.photo.taken || taken || null,
            thumb: r.thumb, src: URL.createObjectURL(r.blob) });
          return;
        }
        const e = new Error(j.error === 'too_many_photos' ? T('err_too_many', { n: B.maxPhotos }) : x.status === 429 ? T('err_rate') : T('d_upload_err'));
        e.fatal = j.error === 'too_many_photos' || x.status === 429 || x.status === 404 || x.status === 409;
        reject(e);
      };
      x.onerror = x.ontimeout = () => reject(new Error(T('err_network')));
      x.send(fd);
    })));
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
  function prepare(file, noFaces) {
    return profileOfFile(file).then((icc) => prepareWith(file, isSrgb(icc), noFaces));
  }
  function prepareWith(file, srgb, noFaces) {
    return loadImage(file).catch((e) => {
      if (!isHeic(file)) throw e;
      return loadHeicLib().then((lib) => lib({ blob: file, toType: 'image/jpeg', quality: 0.92 }))
        .then((out) => loadImage(Array.isArray(out) ? out[0] : out));
    }).then((r) => {
      const img = r.img, w = img.naturalWidth, h = img.naturalHeight;
      if (!w || !h) throw new Error('decode');
      const scale = Math.min(1, B.maxEdge / Math.max(w, h));
      const tw = Math.round(w * scale), th = Math.round(h * scale);
      const thumbScale = Math.min(1, 640 / Math.max(w, h));
      const tc = document.createElement('canvas');
      tc.width = Math.max(1, Math.round(w * thumbScale)); tc.height = Math.max(1, Math.round(h * thumbScale));
      tc.getContext('2d').drawImage(img, 0, 0, tc.width, tc.height);
      let hash = null, faces = [];
      try { hash = signature(tc, w, h); } catch (e) { hash = null; }
      // Ảnh có hồ sơ màu khác sRGB (vd Display P3) luôn mã hoá lại qua canvas để trình duyệt đổi màu về sRGB (SPEC 9)
      const keepOriginal = srgb && scale === 1 && /jpe?g/i.test(file.type) && !isHeic(file) && file.size < 15 * 1024 * 1024;
      const facesP = B.smartCrop && !noFaces ? detectFaces(tc) : Promise.resolve([]);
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
      return Promise.all([up, facesP.then((f) => (faces = f, canvasBlob(tc, 0.8)))]).then((res) => {
        URL.revokeObjectURL(r.url);
        tc.width = tc.height = 0;
        return { blob: res[0], thumb: URL.createObjectURL(res[1]), w: tw, h: th, hash, faces };
      });
    });
  }

  /* ---------- ảnh trùng ---------- */
  function checkDup(p) {
    if (!p.hash || p.dupIgnored) return;
    // Ảnh xử lý song song nên có thể xong không theo thứ tự: luôn đánh dấu ảnh đứng SAU là bản trùng
    S.photos.forEach((x) => {
      if (x === p || !x.hash || x.dupIgnored || !sameImage(x.hash, p.hash, DUP_BITS)) return;
      const [first, later] = S.photos.indexOf(x) < S.photos.indexOf(p) ? [x, p] : [p, x];
      if (!first.dupOf && !later.dupOf) { later.dupOf = first.key; renderPhoto(later); }
    });
    renderDup();
  }
  function renderDup() {
    const n = S.photos.filter((p) => p.dupOf).length;
    $('dupNote').hidden = n === 0;
    $('dupText').textContent = T('dup_found', { n });
  }

  /* ---------- hàng đợi tải lên ---------- */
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
    const job = p.blob ? Promise.resolve() : (p.status = 'processing', renderPhoto(p), Promise.all([prepare(p.file), readTakenAt(p.file)]).then(([r, taken]) => {
      p.blob = r.blob; p.url = r.thumb; p.w = r.w; p.h = r.h; p.hash = r.hash; p.taken = taken; p.faces = r.faces || []; p.file = null;
      checkDup(p);
    }));
    return job.then(() => ensureDraft()).then(() => uploadWithRetry(p, 0)).catch((e) => {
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
      return new Promise((r) => setTimeout(r, [1000, 3000, 6000][attempt])).then(() => uploadWithRetry(p, attempt + 1));
    });
  }
  function upload(p) {
    return new Promise((resolve, reject) => {
      const x = new XMLHttpRequest(), fd = new FormData();
      fd.append('photo', p.blob, (p.name || 'anh').replace(/\.(heic|heif|png|webp)$/i, '') + (/\.jpe?g$/i.test(p.name) ? '' : '.jpg'));
      if (p.taken) fd.append('taken_at', p.taken);
      if (p.faces && p.faces.length) fd.append('faces', JSON.stringify(p.faces));
      x.open('POST', '/api/drafts/' + S.draft.track + '/photos');
      x.setRequestHeader('X-Draft-Token', S.draft.token);
      x.setRequestHeader('Accept', 'application/json');
      x.timeout = 120000;
      x.upload.onprogress = (e) => { if (e.lengthComputable) { p.progress = Math.round(e.loaded / e.total * 100); renderProgress(p); } };
      x.onload = () => {
        let j = {};
        try { j = JSON.parse(x.responseText); } catch (e) { /* trả về không phải JSON */ }
        if (x.status === 201 && j.ok) {
          p.id = j.photo.id; p.w = j.photo.w; p.h = j.photo.h; p.faces = j.photo.faces || []; p.status = 'done'; p.blob = null;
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
    if (files.length && B.smartCrop) warmFaces();
    files.forEach((f) => {
      const p = { key: ++keySeq, file: f, name: f.name || 'anh.jpg', lines: [newLine(S.def.sizeId)], status: 'processing', progress: 0, w: 0, h: 0 };
      S.photos.push(p);
      enqueue(p);
    });
    if (files.length) { renderPhotos(); renderBar(); }
  }
  function removePhoto(p) {
    S.photos = S.photos.filter((x) => x !== p);
    S.selected.delete(p.key);
    S.photos.forEach((x) => { if (x.dupOf === p.key) x.dupOf = null; });
    if (p.url && p.url.indexOf('blob:') === 0) URL.revokeObjectURL(p.url);
    if (p.id && S.draft) api('DELETE', '/api/drafts/' + S.draft.track + '/photos/' + p.id);
  }
  function showPhotoErr(msg) { const e = $('photoErr'); e.textContent = msg; e.hidden = !msg; }

  /* ---------- áp dụng hàng loạt (khổ, chế độ, tuỳ chọn) ---------- */
  function applySize(sid) {
    S.def.sizeId = sid;
    targets().forEach((p) => {
      const l = p.lines[0];
      if (!l) return;
      reshape(p, l, () => { l.sizeId = sid; });
      l.addons = l.addons.filter((a) => applies(a, sid));
      S.def.addons.forEach((a) => { if (applies(a, sid) && l.addons.indexOf(a) === -1 && addonOn(a)) l.addons.push(a); });
    });
  }
  function applyFit(fit) {
    S.def.fit = fit;
    targets().forEach((p) => p.lines.forEach((l) => { l.fit = fit; }));
  }
  function addonOn(aid) {
    const ls = [];
    targets().forEach((p) => p.lines.forEach((l) => { if (applies(aid, l.sizeId)) ls.push(l); }));
    return ls.length ? ls.every((l) => l.addons.indexOf(aid) !== -1) : S.def.addons.indexOf(aid) !== -1;
  }
  function toggleAddon(aid) {
    const on = !addonOn(aid);
    S.def.addons = S.def.addons.filter((a) => a !== aid).concat(on ? [aid] : []);
    targets().forEach((p) => p.lines.forEach((l) => {
      l.addons = l.addons.filter((a) => a !== aid);
      if (on && applies(aid, l.sizeId)) l.addons.push(aid);
    }));
  }
  function sizePressed(sid) {
    const ts = targets().filter((p) => p.lines.length);
    return ts.length ? ts.every((p) => p.lines[0].sizeId === sid) : S.def.sizeId === sid;
  }
  function fitPressed(fit) {
    const ls = [];
    targets().forEach((p) => p.lines.forEach((l) => ls.push(l)));
    return ls.length ? ls.every((l) => l.fit === fit) : S.def.fit === fit;
  }

  /* ---------- vẽ giao diện bước 1 ---------- */
  function renderSizes() {
    const k = 38 / 29.7;
    $('sizes').innerHTML = B.sizes.map((s) => {
      const gw = Math.max(5, Math.round(s.w / 10 * k)), gh = Math.max(7, Math.round(s.h / 10 * k));
      return '<button type="button" class="size" data-id="' + s.id + '" aria-pressed="' + sizePressed(s.id) + '">' +
        '<span class="tick">' + ICON.tick + '</span>' +
        '<span class="g"><i style="width:' + gw + 'px;height:' + gh + 'px"></i></span><b>' + esc(s.name) + '</b><small>' + vnd(s.price) + '</small></button>';
    }).join('');
    const n = S.selecting ? S.selected.size : 0;
    $('applyTo').textContent = n ? T('apply_selected', { n }) : T('apply_all');
    // khổ không vừa vùng in khi tiệm tắt in không lề: in thu nhỏ có lề trắng (SPEC 8.2) — báo trước khi đặt
    $('shrinkNote').hidden = !S.photos.some((p) => p.lines.some((l) => SIZE[l.sizeId] && SIZE[l.sizeId].shrink)) && !(SIZE[S.def.sizeId] && SIZE[S.def.sizeId].shrink && sizePressed(S.def.sizeId));
  }
  function renderMode() {
    const fill = fitPressed('fill'), fit = fitPressed('fit');
    $('modeFill').setAttribute('aria-pressed', fill);
    $('modeFit').setAttribute('aria-pressed', fit);
    $('modeHint').textContent = T(fit && !fill ? 'fit_hint' : 'fill_hint');
  }
  function renderAddons() {
    $('addonsBox').hidden = B.addons.length === 0;
    $('addons').innerHTML = B.addons.map((a) =>
      '<button type="button" class="switch-row"' + (a.code === 'laminate' ? ' id="lam"' : '') + ' role="switch" data-addon="' + a.id + '" aria-checked="' + addonOn(a.id) + '">' +
      '<span><b>' + esc(a.name) + '</b><small>' + esc(T('addon_price', { p: num(a.price) })) + '</small></span><span class="track-sw"><i></i></span></button>'
    ).join('');
  }
  function sheetHtml(p, l) {
    const s = SIZE[l.sizeId], fit = l.fit === 'fit';
    const g = p.w ? geo(p, l) : { pw: s.w, ph: s.h, crop: { x: 0, y: 0, w: 100, h: 100 } };
    const c = g.crop, url = rotUrl(p, l.rotate);
    const flt = l.filter === 'bw' ? 'grayscale(1)' : (l.filter === 'sepia' ? 'sepia(.85)' : 'none');
    const bx = l.border / g.pw * 100, by = l.border / g.ph * 100;
    let img = '';
    if (url) {
      img = fit ? '<img alt="" src="' + esc(url) + '" style="filter:' + flt + '">' :
        '<img alt="" src="' + esc(url) + '" style="filter:' + flt + ';width:' + (10000 / c.w) + '%;height:' + (10000 / c.h) + '%;left:' + (-c.x / c.w * 100) + '%;top:' + (-c.y / c.h * 100) + '%">';
    }
    const inner = l.border ? 'top:' + by + '%;bottom:' + by + '%;left:' + bx + '%;right:' + bx + '%' : '';
    const date = l.date && p.taken ? '<span class="datestamp">' + esc(dateText(p.taken)) + '</span>' : '';
    return '<span class="sheet' + (fit ? ' fit' : '') + (l.border ? ' bordered' : '') + '" style="aspect-ratio:' + g.pw + '/' + g.ph + '"><span class="in"' + (inner ? ' style="' + inner + '"' : '') + '>' + img + date + '</span>' +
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
    const l0 = p.lines[0], sel = S.selecting, on = S.selected.has(p.key);
    const warn = p.status === 'done' && p.lines.some((l) => lineLow(p, l));
    let h = '<button type="button" class="proofbox' + (on ? ' picked' : '') + '" ' + (sel ? 'data-pick aria-pressed="' + on + '"' : 'data-crop') +
      ' aria-label="' + esc((sel ? T('select_photo') : T('crop_title')) + ' ' + p.name) + '">' +
      '<span class="fname">' + esc(p.name) + '</span>' + (l0 ? sheetHtml(p, l0) : '') +
      (sel ? '<span class="pick" aria-hidden="true">' + (on ? ICON.tick : '') + '</span>' : '') +
      (p.dupOf ? '<span class="badge-dup" data-testid="dup">' + esc(T('dup_badge')) + '</span>' : '') +
      (warn ? '<span class="badge-warn" data-testid="lowres">' + ICON.warn + esc(T('low_res')) + '</span>' : '') +
      overlayHtml(p) + '</button>' +
      '<button type="button" class="x" data-remove aria-label="' + esc(T('remove')) + '">' + ICON.x + '</button>';
    if (l0) {
      h += '<div class="stepper"><button type="button" data-dec aria-label="' + esc(T('less')) + '">' + ICON.minus + '</button>' +
        '<span data-qty>' + l0.qty + '</span><button type="button" data-inc aria-label="' + esc(T('more')) + '">' + ICON.plus + '</button></div>';
    }
    h += '<div class="lns">' + p.lines.map((l) => '<button type="button" class="ln" data-line="' + l.key + '" aria-label="' + esc(SIZE[l.sizeId].name + ' ×' + l.qty + ' · ' + T('edit_lines')) + '">' +
      esc(SIZE[l.sizeId].name) + ' ×' + l.qty + (l.addons.length ? ' +' : '') + '</button>').join('') +
      '<button type="button" class="ln add-ln" data-addline aria-label="' + esc(T('add_size')) + '">' + ICON.plus + '<span>' + esc(T('add_size_short')) + '</span></button></div>';
    return h;
  }
  function renderPhotos() {
    const has = S.photos.length > 0;
    $('picker').hidden = has;
    $('photosWrap').hidden = !has;
    $('photoCount').textContent = T('photos_count', { n: S.photos.length });
    $('selectBtn').setAttribute('aria-pressed', S.selecting);
    $('selectBtn').textContent = S.selecting ? T('select_done') : T('select_many');
    $('selBar').hidden = !S.selecting;
    $('selCount').textContent = T('selected_n', { n: S.selected.size });
    $('photos').innerHTML = S.photos.map((p) => '<div class="ph" data-key="' + p.key + '" style="position:relative">' + photoInner(p) + '</div>').join('') +
      (S.photos.length < B.maxPhotos ? '<button type="button" class="add" id="addMore"><i>' + ICON.plus + '</i>' + esc(T('add_photos')) + '</button>' : '');
    renderSizes(); renderMode(); renderAddons(); renderDup();
  }
  function renderPhoto(p) {
    const el = document.querySelector('.ph[data-key="' + p.key + '"]');
    if (el) el.innerHTML = photoInner(p);
  }
  function renderProgress(p) {
    const el = document.querySelector('.ph[data-key="' + p.key + '"]');
    if (!el) return;
    const t = el.querySelector('[data-pct]'), b = el.querySelector('.overlay .bar i');
    if (t) t.textContent = T('uploading', { p: p.progress });
    if (b) b.style.width = p.progress + '%';
  }
  const pendingUploads = () => S.photos.some((p) => p.status === 'processing' || p.status === 'uploading');

  /* ---------- thanh tóm tắt ---------- */
  function sizeCounts(qtyBySize) {
    return B.sizes.filter((s) => qtyBySize[s.id]).map((s) => T('size_count', { n: qtyBySize[s.id], size: s.name }))
      .concat((B.idPresets || []).filter((p) => qtyBySize[p.id]).map((p) => T('id_set_count', { n: qtyBySize[p.id], name: p.name })))
      .concat(D ? D.sizeCounts(qtyBySize) : []).join(' · ');
  }
  function serverFresh() { return S.q && S.q.v === S.qv && !S.q.stale; }
  function renderBar() {
    const q = lq();
    const counts = sizeCounts(q.qty_by_size);
    document.querySelector('.bar-bottom').classList.toggle('s2', S.step === 2);
    let hint = nextTier(q.qty_by_size, CAT.sizes);
    // Chỉ gợi ý khi đã gần tới bậc (thiếu ≤ 5 tấm, hoặc ≤ 25% số tấm của bậc) để không làm phiền đơn nhỏ
    if (hint && hint.need > Math.max(5, Math.ceil((q.qty_by_size[hint.size_id] + hint.need) * 0.25))) hint = null;
    $('barHint').hidden = !hint;
    if (hint) $('barHint').textContent = T('tier_hint', { n: hint.need, size: SIZE[hint.size_id].name, p: vnd(hint.price) });
    if (S.step === 2) {
      const sq = serverFresh() ? S.q : null;
      const sub = sq ? sq.subtotal : q.subtotal, fee = sq ? sq.ship_fee : q.ship_fee, total = sq ? sq.total : q.total;
      const disc = sq ? sq.discount + sq.ship_discount : 0;
      // số tấm ảnh thường + số bộ ảnh thẻ
      const sets = idItems().reduce((a, x) => a + x.qty, 0), prints = q.qty - sets;
      const what = (prints ? [T('items_line', { n: prints })] : []).concat(sets ? [T('id_sets_line', { n: sets })] : []).join(' · ');
      let rows = '<div><span>' + esc(what) + '</span><span>' + vnd(sub) + '</span></div>';
      if (disc) rows += '<div class="disc"><span>' + esc(T('discount_line', { code: S.q.coupon ? S.q.coupon.code : '' })) + '</span><span>−' + vnd(disc) + '</span></div>';
      rows += '<div><span>' + esc(S.method === 'ship' ? (zoneFee() !== null && fee === 0 ? T('free_ship') : T('fee')) : T('pickup_line')) + '</span><span>' + vnd(fee) + '</span></div>';
      $('barLines').hidden = false;
      $('barLines').innerHTML = rows;
      $('barCount').hidden = true;
      $('barTotal').textContent = vnd(total);
      $('nextLabel').textContent = T(S.pay === 'cash' ? 'place_order' : 'pay') + ' · ' + vnd(total);
      $('next').disabled = S.busy;
      renderPay(total);
    } else {
      $('barLines').hidden = true;
      $('barCount').hidden = false;
      $('barCount').textContent = q.qty ? counts : T('no_prints');
      $('barTotal').textContent = vnd(q.subtotal);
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

  /* ---------- giỏ hàng (bước 2) ---------- */
  function renderCart() {
    const rows = allLines();
    const priced = serverFresh() ? S.q.lines : lq().lines;
    $('cart').innerHTML = rows.map(({ p, l }, i) => {
      const pr = priced[i] || { unit: 0, addon_unit: 0, total: 0, line_total: 0 };
      const total = pr.total != null ? pr.total : pr.line_total;
      const opts = [T(l.fit === 'fit' ? 'fit' : 'fill')].concat(l.addons.map((a) => ADDON[a] ? ADDON[a].name : '')).filter(Boolean).join(' · ');
      return '<div class="crow" data-pk="' + p.key + '" data-lk="' + l.key + '">' +
        '<img alt="" src="' + esc(p.url || '') + '">' +
        '<span class="ct"><b>' + esc(SIZE[l.sizeId].name) + '</b><small>' + esc(opts) + '</small><small class="mono">' + vnd(pr.unit + pr.addon_unit) + ' / ' + esc(T('per_print')) + '</small></span>' +
        '<span class="cq"><span class="stepper sm"><button type="button" data-cdec aria-label="' + esc(T('less')) + '">' + ICON.minus + '</button><span data-cqty>' + l.qty + '</span>' +
        '<button type="button" data-cinc aria-label="' + esc(T('more')) + '">' + ICON.plus + '</button></span>' +
        '<b class="mono" data-testid="line-total">' + vnd(total) + '</b></span>' +
        '<button type="button" class="icon-btn" data-cdel aria-label="' + esc(T('remove_line')) + '">' + ICON.x + '</button></div>';
    }).concat(idItems().map((x, j) => {
      const pr = priced[rows.length + j] || { unit: 0, addon_unit: 0, total: 0, line_total: 0 };
      const total = pr.total != null ? pr.total : pr.line_total, pz = PRESET[x.preset];
      const opts = [T('id_per_set', { n: pz.per_set })].concat(x.addons.map((a) => ADDON[a] ? ADDON[a].name : '')).filter(Boolean).join(' · ');
      return '<div class="crow" data-ik="' + x.key + '" data-testid="id-cart-row">' +
        '<img alt="" src="' + esc(x.thumb || '') + '">' +
        '<span class="ct"><b>' + esc(pz.name) + '</b><small>' + esc(opts) + '</small><small class="mono">' + vnd(pr.unit + pr.addon_unit) + ' / ' + esc(T('id_set')) + '</small></span>' +
        '<span class="cq"><span class="stepper sm"><button type="button" data-cdec aria-label="' + esc(T('less')) + '">' + ICON.minus + '</button><span data-cqty>' + x.qty + '</span>' +
        '<button type="button" data-cinc aria-label="' + esc(T('more')) + '">' + ICON.plus + '</button></span>' +
        '<b class="mono" data-testid="line-total">' + vnd(total) + '</b></span>' +
        '<button type="button" class="icon-btn" data-cdel aria-label="' + esc(T('id_remove')) + '">' + ICON.x + '</button></div>';
    })).join('') + D.cartRows(priced, rows.length + idItems().length);
    if (!$('cart').innerHTML) $('cart').innerHTML = '<p class="hint">' + esc(T('cart_empty')) + '</p>';
    D.paintCart($('cart'));
  }
  function renderCoupon() {
    const c = serverFresh() || (S.q && S.q.coupon && S.q.coupon.code === S.coupon) ? S.q.coupon : null;
    const msg = $('couponMsg');
    $('couponDel').hidden = !S.coupon;
    if (!S.coupon || !c) { msg.hidden = true; msg.className = 'hint'; return; }
    msg.hidden = false;
    if (c.ok) {
      const amount = S.q.discount + S.q.ship_discount;
      msg.className = 'notice ok';
      msg.textContent = amount > 0 ? T('coupon_ok', { code: c.code, p: vnd(amount) }) : T('coupon_ok_ship', { code: c.code });
    } else {
      msg.className = 'notice err';
      msg.textContent = couponReason(c.reason, c.need || 0);
    }
  }
  function couponReason(r, need) {
    switch (r) {
      case 'disabled': return T('coupon_disabled');
      case 'not_started': return T('coupon_not_started');
      case 'expired': return T('coupon_expired');
      case 'used_up': return T('coupon_used_up');
      case 'phone_limit': return T('coupon_phone_limit');
      case 'first_order_only': return T('coupon_first_order_only');
      case 'min_subtotal': return T('coupon_min_subtotal', { need: vnd(need) });
      case 'not_applicable': return T('coupon_not_applicable');
      case 'needs_ship': return T('coupon_needs_ship');
      case 'rate': return T('coupon_rate');
      default: return T('coupon_not_found');
    }
  }
  let quoteTimer = null;
  function scheduleQuote(now) {
    S.qv++;
    clearTimeout(quoteTimer);
    quoteTimer = setTimeout(refreshQuote, now ? 0 : 300);
  }
  function refreshQuote() {
    if (!S.draft || S.step !== 2 || S.busy) return Promise.resolve();
    const v = S.qv;
    return api('POST', '/api/drafts/' + S.draft.track + '/quote', { lines: submitLines(), coupon: S.coupon, method: S.method, zone_id: S.zoneId }).then((j) => {
      if (v !== S.qv) return;
      if (!j.ok) {
        if (j.error === 'rate_limited') { S.q = { coupon: { code: S.coupon, ok: false, reason: 'rate' }, v, stale: true }; renderCoupon(); }
        return;
      }
      j.v = v;
      S.q = j;
      // sản phẩm thiết kế không còn hợp lệ (vd chú thích có ký tự không in được, kiểu đã bị tắt)
      if (j.errors && j.errors.design) inlineErr('formErr', D.errorText(j.errors.design));
      const sheetsChanged = j.sheets !== S.sheets;
      S.sheets = Math.max(1, j.sheets || 1);
      renderCart(); renderBar(); renderCoupon();
      if (sheetsChanged) loadSlots();
    }, () => { /* mạng lỗi: giữ giá tạm tính */ });
  }
  function submitLines() {
    return allLines().map(({ p, l }) => submitLine(p, l))
      .concat(idItems().map((x) => ({ photo_id: x.id, size_id: x.preset, qty: x.qty, addons: x.addons })))
      .concat(D.submitLines());
  }
  function submitLine(p, l) {
    return { photo_id: p.id, size_id: l.sizeId, qty: l.qty, addons: l.addons, fit: l.fit, crop: l.fit === 'fill' ? lineCrop(p, l) : null,
      rotate: l.rotate, landscape: l.landscape, filter: l.filter, border: l.border, date: !!(l.date && p.taken) };
  }
  function cartChanged() { renderCart(); renderBar(); scheduleQuote(); save(); }
  D = createDesigns({
    B, T, esc, vnd, num, ICON, api, ensureDraft, uploadPart, draft: () => S.draft, nextKey: () => ++keySeq,
    onChange: () => { if (S.step === 2) cartChanged(); else { renderBar(); save(); } },
  });

  /* ---------- bước 2: nhận ảnh ---------- */
  function renderMethods() {
    $('mPickup').setAttribute('aria-pressed', S.method === 'pickup');
    $('mShip').setAttribute('aria-pressed', S.method === 'ship');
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
    return fmtDate(slot.date, 'daymonth');
  }
  function loadSlots() {
    $('slots').innerHTML = '';
    return api('GET', '/api/slots?sheets=' + Math.max(1, S.sheets)).then((j) => {
      S.slots = j.slots || [];
      if (S.slot && !S.slots.some((s) => s.value === S.slot)) S.slot = null;
      renderSlots();
    }, () => { $('slotNote').textContent = T('err_network'); });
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
    $('slots').innerHTML = S.slots.filter((s) => s.date === S.day).map((s) =>
      '<button type="button" class="slot" data-slot="' + esc(s.value) + '" aria-pressed="' + (s.value === S.slot) + '" aria-label="' + esc(dayLabel(s) + ' ' + s.time) + '">' + esc(s.time) + '</button>').join('');
    $('slotNote').textContent = S.slots.length ? T('cutoff_note', { t: B.cutoff }) + (B.lang !== 'vi' ? ' (' + T('vn_time') + ')' : '') : T('no_slots');
  }

  /* ---------- trả tiền mặt (SPEC 3.8) ---------- */
  // Lý do không được trả tiền mặt (khớp Cash::check; số điện thoại bị chặn chỉ server biết)
  function cashReason(total) {
    if (!B.cash) return 'disabled';
    if (S.method !== 'pickup') return 'method';
    if (total > B.cash.max) return 'over_max';
    return null;
  }
  function renderPay(total) {
    const box = $('payBox');
    if (!box) return;
    box.hidden = !B.cash;
    if (!B.cash) { S.pay = 'bank'; return; }
    const why = cashReason(total);
    if (why && S.pay === 'cash' && B.bank !== false) S.pay = 'bank';
    $('payBank').hidden = B.bank === false;
    $('payBank').setAttribute('aria-checked', S.pay === 'bank');
    $('payCash').setAttribute('aria-checked', S.pay === 'cash');
    $('payCash').setAttribute('aria-disabled', why ? 'true' : 'false');
    $('payCash').classList.toggle('off', !!why);
    $('payCashSub').textContent = why === 'method' ? T('cash_only_pickup') : why === 'over_max' ? T('cash_over_max', { max: vnd(B.cash.max) }) : T('pay_cash_sub');
  }
  function payReasonText(r) {
    return r === 'blocked' ? T('cash_blocked') : r === 'over_max' ? T('cash_over_max', { max: vnd(B.cash ? B.cash.max : 0) }) : r === 'method' ? T('cash_only_pickup') : T('cash_unavailable');
  }

  /* ---------- liên hệ: ứng dụng liên lạc (SPEC 3.7) ---------- */
  // Thứ tự gợi ý theo ngôn ngữ: ứng dụng phổ biến nhất của nhóm khách đó lên đầu
  const APP_ORDER = { vi: ['zalo', 'whatsapp', 'telegram', 'viber'], zh: ['wechat', 'whatsapp', 'telegram', 'line'], ko: ['kakao', 'line', 'whatsapp', 'telegram'], ru: ['telegram', 'whatsapp', 'viber'], en: ['whatsapp', 'telegram', 'line', 'viber'] };
  function renderApps() {
    const sel = $('contactApp');
    if (!sel || sel.options.length > 1) return;
    const apps = B.apps || {};
    const first = APP_ORDER[B.lang] || [];
    const codes = first.filter((c) => apps[c]).concat(Object.keys(apps).filter((c) => first.indexOf(c) === -1));
    codes.forEach((c) => { const o = document.createElement('option'); o.value = c; o.textContent = apps[c]; sel.appendChild(o); });
  }
  function syncAppId() { $('contactId').disabled = !$('contactApp').value; }

  /* ---------- kênh nhận thông báo (SPEC 3.7, 10.1): chỉ kênh đang bật và hợp với số điện thoại / email ---------- */
  const NOTIFY_ORDER = ['zns', 'sms', 'email'];
  function notifyOffered() {
    const on = B.notify || [];
    const ph = normPhone($('phone').value);
    const vn = !!ph && ph.charAt(0) === '0';
    const em = $('email').value.trim();
    const emOk = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em);
    return NOTIFY_ORDER.filter((c) => on.indexOf(c) !== -1 && ((c === 'email') ? emOk : vn));
  }
  // Mặc định giống máy chủ (Notify::chosen): Zalo nếu có, không thì SMS; cộng email nếu có
  function notifyDefault(offered) {
    const out = [];
    if (offered.indexOf('zns') !== -1) out.push('zns'); else if (offered.indexOf('sms') !== -1) out.push('sms');
    if (offered.indexOf('email') !== -1) out.push('email');
    return out;
  }
  function notifyChosen() {
    const offered = notifyOffered();
    const picked = S.notify === null ? notifyDefault(offered) : S.notify;
    return offered.filter((c) => picked.indexOf(c) !== -1);
  }
  function renderNotify() {
    const box = $('fNotify');
    if (!box) return;
    const offered = notifyOffered();
    box.hidden = !offered.length;
    const chosen = notifyChosen();
    const wrap = $('notifyCh');
    const key = offered.join(',') + '|' + chosen.join(',');
    if (wrap.getAttribute('data-k') === key) return;
    wrap.setAttribute('data-k', key);
    wrap.textContent = '';
    offered.forEach((c) => {
      const l = document.createElement('label');
      const i = document.createElement('input');
      i.type = 'checkbox'; i.value = c; i.checked = chosen.indexOf(c) !== -1; i.setAttribute('data-testid', 'notify-' + c);
      l.appendChild(i); l.appendChild(document.createTextNode(T('notify_' + c)));
      wrap.appendChild(l);
    });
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
    ['fName', 'fPhone', 'fAddress', 'fNote', 'fEmail', 'fApp'].forEach((f) => fieldErr(f, ''));
    ['errMethod', 'errZone', 'errSlot', 'formErr', 'errPay'].forEach((e) => inlineErr(e, ''));
  }
  function validate() {
    clearErrors();
    let first = null, ok = true;
    const bad = (el, fn) => { ok = false; fn(); if (!first) first = el; };
    if (!allLines().length && !idItems().length && !D.qty()) bad($('cart'), () => inlineErr('formErr', T('err_photos')));
    if (!S.method) bad($('mPickup'), () => inlineErr('errMethod', T('err_method')));
    if (S.method === 'ship') {
      if (!S.zoneId) bad($('zones'), () => inlineErr('errZone', T('err_zone')));
      if ($('address').value.trim().length < 5) bad($('address'), () => fieldErr('fAddress', T('err_address')));
    }
    if (!S.slot) bad($('slots'), () => inlineErr('errSlot', S.slots.length ? T('err_slot') : T('no_slots')));
    if ($('name').value.trim().length < 2) bad($('name'), () => fieldErr('fName', T('err_name')));
    if (!normPhone($('phone').value)) bad($('phone'), () => fieldErr('fPhone', T('err_phone')));
    const em = $('email').value.trim();
    if (em && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)) bad($('email'), () => fieldErr('fEmail', T('err_email')));
    if (S.pay === 'cash' && B.cash) {
      const why = cashReason(S.q && serverFresh() ? S.q.total : lq().total);
      if (why) bad($('payCash'), () => inlineErr('errPay', payReasonText(why)));
    }
    if (first) { first.scrollIntoView({ behavior: 'smooth', block: 'center' }); if (first.focus) first.focus({ preventScroll: true }); }
    return ok;
  }
  function submit() {
    if (S.busy || !validate()) return;
    clearTimeout(quoteTimer);
    S.busy = true; renderBar();
    $('nextLabel').textContent = T('sending');
    const body = {
      lines: submitLines(), coupon: S.coupon,
      method: S.method, zone_id: S.zoneId, address: $('address').value.trim(), slot: S.slot,
      name: $('name').value.trim(), phone: $('phone').value.trim(), note: $('note').value.trim(),
      email: $('email').value.trim(), contact_app: $('contactApp').value, contact_id: $('contactApp').value ? $('contactId').value.trim() : '',
      pay: S.pay, lang: B.lang, notify: notifyChosen(),
    };
    api('POST', '/api/drafts/' + S.draft.track + '/submit', body).then((j) => {
      if (j.ok) { clearSaved(); window.location.href = '/don/' + j.track; return; }
      S.busy = false; renderBar();
      if (j.error === 'validation') {
        const f = j.fields || {};
        if (f.slot) { inlineErr('errSlot', T('err_slot_taken')); loadSlots(); }
        if (f.name) fieldErr('fName', T('err_name'));
        if (f.phone) fieldErr('fPhone', T('err_phone'));
        if (f.address) fieldErr('fAddress', T('err_address'));
        if (f.zone) inlineErr('errZone', T('err_zone'));
        if (f.method) inlineErr('errMethod', T('err_method'));
        if (f.note) fieldErr('fNote', T('err_note'));
        if (f.email) fieldErr('fEmail', T('err_email'));
        if (f.contact) fieldErr('fApp', T('err_contact'));
        if (f.pay) { inlineErr('errPay', payReasonText(f.pay)); $('payBox').scrollIntoView({ behavior: 'smooth', block: 'center' }); }
        if (f.size) inlineErr('formErr', T('err_size'));
        if (f.design) inlineErr('formErr', D.errorText(f.design));
        if (f.photos || f.lines) inlineErr('formErr', T('err_photos'));
        if (f.coupon) {
          S.q = Object.assign({}, S.q || {}, { coupon: { code: S.coupon, ok: false, reason: f.coupon, need: 0 }, stale: true });
          renderCoupon();
          $('couponMsg').scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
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
      renderMethods(); renderCart(); renderCoupon(); loadSlots(); scheduleQuote(true);
    } else {
      renderPhotos();
    }
    inlineErr('formErr', '');
    renderBar();
    window.scrollTo(0, 0);
  }
  window.addEventListener('popstate', () => { if (S.step === 2) goStep(1, true); });

  /* ---------- hộp thoại chung ---------- */
  function modal(label, inner) {
    const m = document.createElement('div');
    m.className = 'modal';
    m.setAttribute('role', 'dialog'); m.setAttribute('aria-modal', 'true'); m.setAttribute('aria-label', label);
    m.innerHTML = '<div class="box">' + inner + '</div>';
    const trigger = document.activeElement;
    document.body.appendChild(m);
    document.body.style.overflow = 'hidden';
    const onKey = (e) => {
      if (e.key === 'Escape') close();
      if (e.key === 'Tab') { // giữ tiêu điểm trong hộp thoại
        const f = m.querySelectorAll('button:not([disabled]), select, input');
        if (!f.length) return;
        if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
        else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
      }
    };
    function close() {
      document.body.style.overflow = '';
      m.remove();
      document.removeEventListener('keydown', onKey);
      if (m.onclose) m.onclose();
      if (trigger && trigger.isConnected && trigger.focus) trigger.focus();
    }
    document.addEventListener('keydown', onKey);
    m.close = close;
    m.addEventListener('click', (e) => { if (e.target === m || e.target.closest('[data-close]')) close(); });
    return m;
  }
  const closeBtn = () => '<button type="button" class="icon-btn" data-close aria-label="' + esc(T('cancel')) + '"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg></button>';

  /* ---------- hộp thoại các khổ của một ảnh ---------- */
  function openLines(p, addNew) {
    if (!p.w) return;
    if (addNew) {
      const used = p.lines.map((l) => l.sizeId);
      const sid = (B.sizes.find((s) => used.indexOf(s.id) === -1) || B.sizes[0]).id;
      p.lines.push(newLine(sid, p.lines[0]));
    }
    const m = modal(T('lines_title'), '<div class="modal-head"><h2>' + esc(T('lines_title')) + '</h2>' + closeBtn() + '</div><div data-body></div>' +
      '<div class="actions"><button type="button" class="btn ghost" data-add>' + ICON.plus + esc(T('add_size')) + '</button><button type="button" class="btn" data-close>' + esc(T('done')) + '</button></div>');
    const body = m.querySelector('[data-body]');
    function draw() {
      body.innerHTML = '<p class="hint" style="margin:0">' + esc(p.name) + '</p>' + p.lines.map((l) => {
        const low = lineLow(p, l);
        return '<div class="lrow" data-lk="' + l.key + '">' +
          '<div class="lrow-h"><label class="sr" for="ls' + l.key + '">' + esc(T('size_label')) + '</label>' +
          '<select class="input sm" id="ls' + l.key + '" data-f="size">' + B.sizes.map((s) => '<option value="' + s.id + '"' + (s.id === l.sizeId ? ' selected' : '') + '>' + esc(s.name) + ' · ' + vnd(s.price) + '</option>').join('') + '</select>' +
          '<span class="stepper"><button type="button" data-f="dec" aria-label="' + esc(T('less')) + '">' + ICON.minus + '</button><span>' + l.qty + '</span><button type="button" data-f="inc" aria-label="' + esc(T('more')) + '">' + ICON.plus + '</button></span>' +
          (p.lines.length > 1 ? '<button type="button" class="icon-btn" data-f="del" aria-label="' + esc(T('remove_line')) + '">' + ICON.x + '</button>' : '') + '</div>' +
          '<div class="seg" role="group"><button type="button" data-f="fill" aria-pressed="' + (l.fit === 'fill') + '">' + esc(T('fill')) + '</button><button type="button" data-f="fit" aria-pressed="' + (l.fit === 'fit') + '">' + esc(T('fit')) + '</button></div>' +
          B.addons.filter((a) => applies(a.id, l.sizeId)).map((a) => '<label class="check"><input type="checkbox" data-f="addon" value="' + a.id + '"' + (l.addons.indexOf(a.id) !== -1 ? ' checked' : '') + '> ' + esc(a.name) + ' <small class="mono">+' + num(a.price) + '</small></label>').join('') +
          '<div class="edit-row"><span class="proof-mini">' + sheetHtml(p, l) + '</span><div class="lc-tools">' +
            (l.fit === 'fill' ? '<button type="button" class="btn ghost sm" data-f="crop">' + esc(T('crop_title')) + '</button>' : '') +
            '<button type="button" class="btn ghost sm" data-f="orient">' + esc(T(geo(p, l).pw > geo(p, l).ph ? 'orient_land' : 'orient_port')) + '</button>' +
            '<button type="button" class="btn ghost sm" data-f="rotate" aria-label="' + esc(T('rotate')) + '">' + esc(T('rotate')) + '</button>' +
            '<button type="button" class="btn ghost sm" data-f="preview" data-testid="preview">' + esc(T('preview')) + '</button></div></div>' +
          '<div class="seg" role="group" aria-label="' + esc(T('filter_label')) + '">' + FILTERS.map((f) => '<button type="button" data-f="filter" data-v="' + f + '" aria-pressed="' + (l.filter === f) + '">' + esc(T('filter_' + f)) + '</button>').join('') + '</div>' +
          '<div class="seg" role="group" aria-label="' + esc(T('border_label')) + '">' + BORDERS.map((b) => '<button type="button" data-f="border" data-v="' + b + '" aria-pressed="' + (l.border === b) + '">' + esc(b ? T('border_mm', { n: b }) : T('border_none')) + '</button>').join('') + '</div>' +
          (p.taken ? '<label class="check"><input type="checkbox" data-f="date"' + (l.date ? ' checked' : '') + '> ' + esc(T('date_stamp')) + ' <small class="mono">' + esc(dateText(p.taken)) + '</small></label>' : '') +
          (low ? '<p class="notice" style="margin:0">' + esc(T('low_res_long')) + '</p>' : '') +
          (SIZE[l.sizeId].shrink ? '<p class="notice info" style="margin:0">' + esc(T('a4_shrink')) + '</p>' : '') + '</div>';
      }).join('');
    }
    draw();
    const line = (el) => { const r = el.closest('[data-lk]'); return r ? p.lines.find((l) => l.key === +r.getAttribute('data-lk')) : null; };
    m.addEventListener('click', (e) => {
      const b = e.target.closest('[data-f], [data-add]');
      if (!b) return;
      if (b.hasAttribute('data-add')) {
        const used = p.lines.map((l) => l.sizeId);
        p.lines.push(newLine((B.sizes.find((s) => used.indexOf(s.id) === -1) || B.sizes[0]).id, p.lines[0]));
        draw(); changed(); return;
      }
      const l = line(b), f = b.getAttribute('data-f');
      if (!l) return;
      if (f === 'inc') l.qty = Math.min(99, l.qty + 1);
      else if (f === 'dec') l.qty = Math.max(1, l.qty - 1);
      else if (f === 'fill' || f === 'fit') l.fit = f;
      else if (f === 'del') p.lines = p.lines.filter((x) => x !== l);
      else if (f === 'crop') { openCrop(p, l, () => { draw(); changed(); }); return; }
      else if (f === 'orient') { const g = geo(p, l); reshape(p, l, () => { l.landscape = !(g.pw > g.ph); }); }
      else if (f === 'rotate') { l.rotate = ROTATIONS[(ROTATIONS.indexOf(l.rotate) + 1) % 4]; l.crop = null; l.landscape = null; }
      else if (f === 'filter') l.filter = b.getAttribute('data-v');
      else if (f === 'border') l.border = +b.getAttribute('data-v');
      else if (f === 'preview') { openPreview(p, l); return; }
      else return;
      draw(); changed();
    });
    m.addEventListener('change', (e) => {
      const el = e.target, l = line(el);
      if (!l) return;
      if (el.getAttribute('data-f') === 'size') {
        const sid = +el.value;
        reshape(p, l, () => { l.sizeId = sid; });
        l.addons = l.addons.filter((a) => applies(a, sid));
      } else if (el.getAttribute('data-f') === 'date') {
        l.date = el.checked;
      } else if (el.getAttribute('data-f') === 'addon') {
        const aid = +el.value;
        l.addons = l.addons.filter((a) => a !== aid).concat(el.checked ? [aid] : []);
      }
      draw(); changed();
    });
    function changed() { renderPhoto(p); renderSizes(); renderMode(); renderAddons(); if (S.step === 2) cartChanged(); else { renderBar(); save(); } }
    const first = m.querySelector('select, button');
    if (first) first.focus();
  }

  /* ---------- xem bản in (SPEC 3.4): server dựng ảnh độ phân giải thấp bằng chính code dựng file in ---------- */
  function openPreview(p, l) {
    const m = modal(T('preview'), '<div class="modal-head"><h2>' + esc(T('preview')) + ' · ' + esc(SIZE[l.sizeId].name) + '</h2>' + closeBtn() + '</div>' +
      '<div class="preview-box" data-box role="status"><span class="hint">' + esc(T('preview_loading')) + '</span></div>' +
      '<p class="hint" style="margin:0">' + esc(T('preview_note')) + '</p>' +
      '<div class="actions"><button type="button" class="btn" data-close>' + esc(T('done')) + '</button></div>');
    const box = m.querySelector('[data-box]');
    const line = submitLine(p, l);
    fetch('/api/drafts/' + S.draft.track + '/preview', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-Draft-Token': S.draft.token, Accept: 'image/jpeg' },
      body: JSON.stringify({ line }),
    }).then((r) => {
      if (!r.ok) throw new Error(String(r.status));
      return r.blob();
    }).then((b) => {
      const url = URL.createObjectURL(b);
      box.innerHTML = '<img alt="' + esc(T('preview')) + '" data-testid="preview-img" src="' + url + '">';
    }).catch((e) => {
      box.innerHTML = '<p class="notice err" role="alert">' + esc(e.message === '429' ? T('err_rate') : T('preview_error')) + '</p>';
    });
  }

  /* ---------- hộp thoại căn khung ---------- */
  function openCrop(p, l, after) {
    if (!p.url || !p.w || l.fit === 'fit') return;
    const src = rotUrl(p, l.rotate);
    if (!src) { setTimeout(() => openCrop(p, l, after), 150); return; }
    const s = SIZE[l.sizeId], g0 = geo(p, l), o = [g0.pw, g0.ph], RW = g0.rw, RH = g0.rh;
    const m = modal(T('crop_title'), '<div class="modal-head"><h2>' + esc(T('crop_title')) + ' · ' + esc(s.name) + '</h2>' + closeBtn() + '</div>' +
      '<div class="stage" data-stage><img alt="" src="' + esc(src) + '"><span class="grid3"></span><span class="frame"></span></div>' +
      '<p class="hint" style="margin:0;text-align:center">' + esc(T('crop_hint')) + '</p>' +
      '<label class="zoom"><span class="label">' + esc(T('zoom')) + '</span><input type="range" min="1" max="4" step="0.01" value="1" data-zoom></label>' +
      '<div class="actions"><button type="button" class="btn ghost" data-reset>' + esc(T('reset')) + '</button><button type="button" class="btn" data-done>' + esc(T('done')) + '</button></div>');
    const stage = m.querySelector('[data-stage]'), img = stage.querySelector('img'), zoomEl = m.querySelector('[data-zoom]');
    const maxW = Math.min(m.querySelector('.box').clientWidth - 40, 440), maxH = Math.min(window.innerHeight * 0.55, 440);
    const ratio = o[0] / o[1];
    let W = maxW, H = W / ratio;
    if (H > maxH) { H = maxH; W = H * ratio; }
    W = Math.round(W); H = Math.round(H);
    stage.style.width = W + 'px'; stage.style.height = H + 'px';
    const base = Math.max(W / RW, H / RH);
    const c = lineCrop(p, l);
    let z = Math.max(1, Math.min(4, (W / (c.w / 100)) / (RW * base)));
    let dw, dh, ox, oy;
    function setZoom(nz, fx, fy) {
      fx = fx == null ? W / 2 : fx; fy = fy == null ? H / 2 : fy;
      const px = dw ? (fx - ox) / dw : null, py = dh ? (fy - oy) / dh : null;
      z = Math.max(1, Math.min(4, nz));
      dw = RW * base * z; dh = RH * base * z;
      if (px !== null) { ox = fx - px * dw; oy = fy - py * dh; }
      clamp(); paint();
    }
    function clamp() { ox = Math.min(0, Math.max(W - dw, ox)); oy = Math.min(0, Math.max(H - dh, oy)); }
    function paint() {
      img.style.width = dw + 'px'; img.style.height = dh + 'px';
      img.style.left = ox + 'px'; img.style.top = oy + 'px';
      zoomEl.value = z;
    }
    dw = RW * base * z; dh = RH * base * z;
    ox = -c.x / 100 * dw; oy = -c.y / 100 * dh;
    clamp(); paint();

    const pts = {};
    let startPt = null;
    function snapshot() {
      const ids = Object.keys(pts), a = pts[ids[0]], b = pts[ids[1]];
      return ids.length === 2 ? { n: 2, z, d: Math.hypot(a.x - b.x, a.y - b.y) || 1 } : { n: 1, x: a.x, y: a.y, ox, oy };
    }
    stage.addEventListener('pointerdown', (e) => {
      stage.setPointerCapture(e.pointerId);
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      startPt = snapshot();
    });
    stage.addEventListener('pointermove', (e) => {
      if (!pts[e.pointerId]) return;
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      const ids = Object.keys(pts);
      if (ids.length === 1 && startPt && startPt.n === 1) {
        ox = startPt.ox + (e.clientX - startPt.x); oy = startPt.oy + (e.clientY - startPt.y); clamp(); paint();
      } else if (ids.length === 2 && startPt && startPt.n === 2) {
        const a = pts[ids[0]], b = pts[ids[1]], d = Math.hypot(a.x - b.x, a.y - b.y);
        const r = stage.getBoundingClientRect();
        setZoom(startPt.z * d / startPt.d, (a.x + b.x) / 2 - r.left, (a.y + b.y) / 2 - r.top);
      }
    });
    const up = (e) => { delete pts[e.pointerId]; startPt = Object.keys(pts).length ? snapshot() : null; };
    stage.addEventListener('pointerup', up); stage.addEventListener('pointercancel', up);
    stage.addEventListener('wheel', (e) => {
      e.preventDefault();
      const r = stage.getBoundingClientRect();
      setZoom(z * (e.deltaY < 0 ? 1.08 : 1 / 1.08), e.clientX - r.left, e.clientY - r.top);
    }, { passive: false });
    zoomEl.addEventListener('input', () => setZoom(parseFloat(zoomEl.value)));
    m.addEventListener('click', (e) => {
      if (e.target.closest('[data-reset]')) {
        const d = geo(p, Object.assign({}, l, { crop: null })).crop;
        z = Math.max(1, (W / (d.w / 100)) / (RW * base)); dw = RW * base * z; dh = RH * base * z;
        ox = -d.x / 100 * dw; oy = -d.y / 100 * dh; clamp(); paint();
        return;
      }
      if (e.target.closest('[data-done]')) {
        l.crop = { x: Math.max(0, -ox / dw * 100), y: Math.max(0, -oy / dh * 100), w: Math.min(100, W / dw * 100), h: Math.min(100, H / dh * 100) };
        renderPhoto(p); save();
        m.close();
        if (after) after();
      }
    });
    m.querySelector('[data-done]').focus();
  }

  /* ---------- sự kiện bước 1 ---------- */
  $('sizes').addEventListener('click', (e) => {
    const b = e.target.closest('.size');
    if (!b) return;
    applySize(+b.getAttribute('data-id'));
    renderPhotos(); renderBar(); save();
  });
  $('modeFill').addEventListener('click', () => { applyFit('fill'); renderPhotos(); renderBar(); save(); });
  $('modeFit').addEventListener('click', () => { applyFit('fit'); renderPhotos(); renderBar(); save(); });
  $('addons').addEventListener('click', (e) => {
    const b = e.target.closest('[data-addon]');
    if (!b) return;
    toggleAddon(+b.getAttribute('data-addon'));
    renderAddons(); renderPhotos(); renderBar(); save();
  });
  $('pickBtn').addEventListener('click', () => $('file').click());
  $('file').addEventListener('change', function () { addFiles(this.files); this.value = ''; });
  $('selectBtn').addEventListener('click', () => {
    S.selecting = !S.selecting;
    S.selected.clear();
    renderPhotos();
  });
  $('selAll').addEventListener('click', () => { S.photos.forEach((p) => S.selected.add(p.key)); renderPhotos(); });
  $('selNone').addEventListener('click', () => { S.selected.clear(); renderPhotos(); });
  $('selDel').addEventListener('click', () => {
    if (!S.selected.size || !window.confirm(T('confirm_delete', { n: S.selected.size }))) return;
    S.photos.filter((p) => S.selected.has(p.key)).forEach(removePhoto);
    S.selected.clear();
    renderPhotos(); renderBar(); save();
  });
  ['selDec', 'selInc'].forEach((id) => $(id).addEventListener('click', () => {
    const d = id === 'selInc' ? 1 : -1;
    targets().forEach((p) => { if (p.lines[0]) p.lines[0].qty = Math.max(1, Math.min(99, p.lines[0].qty + d)); });
    renderPhotos(); renderBar(); save();
  }));
  $('dupRemove').addEventListener('click', () => {
    S.photos.filter((p) => p.dupOf).forEach(removePhoto);
    renderPhotos(); renderBar(); save();
  });
  $('dupKeep').addEventListener('click', () => {
    S.photos.forEach((p) => { if (p.dupOf) { p.dupOf = null; p.dupIgnored = true; } });
    renderPhotos();
  });
  $('photos').addEventListener('click', (e) => {
    if (e.target.closest('#addMore')) { $('file').click(); return; }
    const el = e.target.closest('.ph');
    if (!el) return;
    const p = S.photos.find((x) => x.key === +el.getAttribute('data-key'));
    if (!p) return;
    const l0 = p.lines[0];
    if (e.target.closest('[data-remove]')) { removePhoto(p); renderPhotos(); renderBar(); save(); return; }
    if (e.target.closest('[data-retry]')) { p.status = 'uploading'; renderPhoto(p); enqueue(p); renderBar(); return; }
    if (e.target.closest('[data-pick]')) {
      if (S.selected.has(p.key)) S.selected.delete(p.key); else S.selected.add(p.key);
      renderPhotos(); return;
    }
    if (e.target.closest('[data-inc]') && l0) { l0.qty = Math.min(99, l0.qty + 1); renderPhoto(p); renderBar(); save(); return; }
    if (e.target.closest('[data-dec]') && l0) { l0.qty = Math.max(1, l0.qty - 1); renderPhoto(p); renderBar(); save(); return; }
    if (e.target.closest('[data-addline]')) { openLines(p, true); return; }
    if (e.target.closest('[data-line]')) { openLines(p, false); return; }
    if (e.target.closest('[data-crop]') && l0) {
      if (l0.fit === 'fit') openLines(p, false); else openCrop(p, l0);
    }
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
      if (lq().qty < 1 || pendingUploads()) return;
      showPhotoErr('');
      S.selecting = false; S.selected.clear();
      goStep(2);
    } else submit();
  });
  $('back').addEventListener('click', (e) => { if (S.step === 2) { e.preventDefault(); history.back(); } });

  /* ---------- sự kiện bước 2 ---------- */
  $('cart').addEventListener('click', (e) => {
    const row = e.target.closest('.crow');
    if (!row) return;
    const dr = D.cartClick(row, e);
    if (dr) { if (dr === 'changed') cartChanged(); return; }
    if (row.hasAttribute('data-ik')) {
      const x = S.ids.find((i) => i.key === +row.getAttribute('data-ik'));
      if (!x) return;
      if (e.target.closest('[data-cinc]')) x.qty = Math.min(99, x.qty + 1);
      else if (e.target.closest('[data-cdec]')) x.qty = Math.max(1, x.qty - 1);
      else if (e.target.closest('[data-cdel]')) removeId(x);
      else return;
      renderIds();
      cartChanged();
      return;
    }
    const p = S.photos.find((x) => x.key === +row.getAttribute('data-pk'));
    const l = p && p.lines.find((x) => x.key === +row.getAttribute('data-lk'));
    if (!l) return;
    if (e.target.closest('[data-cinc]')) l.qty = Math.min(99, l.qty + 1);
    else if (e.target.closest('[data-cdec]')) l.qty = Math.max(1, l.qty - 1);
    else if (e.target.closest('[data-cdel]')) {
      p.lines = p.lines.filter((x) => x !== l);
      if (!p.lines.length) removePhoto(p);
    } else return;
    cartChanged();
  });
  function applyCoupon() {
    S.coupon = $('coupon').value.trim().toUpperCase().replace(/[^A-Z0-9_-]/g, '');
    $('coupon').value = S.coupon;
    save();
    renderCoupon();
    scheduleQuote(true);
  }
  $('couponBtn').addEventListener('click', applyCoupon);
  $('coupon').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); applyCoupon(); } });
  $('couponDel').addEventListener('click', () => { $('coupon').value = ''; applyCoupon(); });
  $('mPickup').addEventListener('click', () => { S.method = 'pickup'; inlineErr('errMethod', ''); renderMethods(); renderBar(); scheduleQuote(); save(); });
  $('mShip').addEventListener('click', () => { S.method = 'ship'; inlineErr('errMethod', ''); renderMethods(); renderBar(); scheduleQuote(); save(); });
  $('payBank').addEventListener('click', () => { S.pay = 'bank'; inlineErr('errPay', ''); renderBar(); save(); });
  $('payCash').addEventListener('click', () => {
    const why = cashReason(S.q && serverFresh() ? S.q.total : lq().total);
    if (why) { inlineErr('errPay', payReasonText(why)); return; }
    S.pay = 'cash'; inlineErr('errPay', ''); renderBar(); save();
  });
  $('contactApp').addEventListener('change', () => { syncAppId(); if ($('contactApp').value) $('contactId').focus(); save(); });
  ['email', 'contactId'].forEach((id) => $(id).addEventListener('input', save));
  ['email', 'phone'].forEach((id) => $(id).addEventListener('input', renderNotify));
  $('notifyCh').addEventListener('change', () => {
    const all = Array.prototype.map.call($('notifyCh').querySelectorAll('input'), (i) => i);
    // giữ lựa chọn cũ của kênh đang ẩn (vd khách sửa email), cập nhật kênh đang hiện
    const prev = S.notify === null ? notifyDefault(notifyOffered()) : S.notify.slice();
    all.forEach((i) => { const k = prev.indexOf(i.value); if (i.checked && k === -1) prev.push(i.value); if (!i.checked && k !== -1) prev.splice(k, 1); });
    S.notify = prev;
    save();
  });
  renderApps();
  renderNotify();
  $('zones').addEventListener('click', (e) => {
    const b = e.target.closest('[data-zone]');
    if (!b) return;
    S.zoneId = +b.getAttribute('data-zone'); inlineErr('errZone', ''); renderMethods(); renderBar(); scheduleQuote(); save();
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
  $('phone').addEventListener('blur', function () { if (this.value && !normPhone(this.value)) fieldErr('fPhone', T('err_phone')); });
  window.addEventListener('beforeunload', (e) => { if (pendingUploads()) { e.preventDefault(); e.returnValue = ''; } });

  /* ---------- ảnh thẻ (SPEC 4) ---------- */
  const idChecksText = (list) => (list || []).map((c) => T('id_chk_' + c)).join(' · ');
  function renderIds() {
    const panel = $('idPanel');
    if (!panel || !B.idPresets || !B.idPresets.length) return;
    $('idList').innerHTML = S.ids.filter((x) => PRESET[x.preset]).map((x) => {
      const pz = PRESET[x.preset];
      const adds = (B.idAddons || []).filter((a) => a.sizes.indexOf(x.preset) !== -1);
      return '<div class="idcard" data-ik="' + x.key + '" data-testid="id-card">' +
        '<img alt="' + esc(T('id_title') + ' · ' + pz.name) + '" src="' + esc(x.thumb || '') + '">' +
        '<div class="ct"><b>' + esc(pz.name) + '</b><span class="hint">' + esc(T('id_per_set', { n: pz.per_set })) + ' · ' + vnd(pz.price) + ' / ' + esc(T('id_set')) + '</span>' +
          (x.checks && x.checks.length ? '<span class="warn">' + ICON.warn + ' ' + esc(idChecksText(x.checks)) + '</span>' : '') +
          '<div class="acts"><span class="stepper sm" role="group" aria-label="' + esc(T('id_sets_label')) + '"><button type="button" data-idec aria-label="' + esc(T('less')) + '">' + ICON.minus + '</button>' +
          '<span data-testid="id-qty">' + x.qty + ' ' + esc(T('id_set')) + '</span><button type="button" data-iinc aria-label="' + esc(T('more')) + '">' + ICON.plus + '</button></span>' +
          adds.map((a) => '<label class="check"><input type="checkbox" data-iaddon value="' + a.id + '"' + (x.addons.indexOf(a.id) !== -1 ? ' checked' : '') + '> ' + esc(a.name) + ' <small class="mono">+' + num(a.price) + '</small></label>').join('') +
          '<button type="button" class="btn ghost sm" data-iedit data-testid="id-edit">' + esc(T('id_edit')) + '</button>' +
          '<button type="button" class="icon-btn" data-idel aria-label="' + esc(T('id_remove')) + '">' + ICON.x + '</button></div></div></div>';
    }).join('');
  }
  function removeId(x) {
    S.ids = S.ids.filter((i) => i !== x);
    if (x.id && S.draft) api('DELETE', '/api/drafts/' + S.draft.track + '/photos/' + x.id);
  }
  function idChanged() { renderIds(); if (S.step === 2) cartChanged(); else { renderBar(); save(); } }
  /* Gửi ảnh gốc + ảnh đã xử lý + tham số; lỗi trả về câu cho khách */
  function uploadId(r, replace) {
    return ensureDraft().then(() => {
      const fd = new FormData();
      fd.append('original', r.original, (r.name || 'anh-the').replace(/\.(heic|heif|png|webp)$/i, '') + (/\.jpe?g$/i.test(r.name || '') ? '' : '.jpg'));
      fd.append('processed', r.processed, 'anh-the.jpg');
      fd.append('preset', String(r.presetId));
      fd.append('params', JSON.stringify(r.params));
      if (replace) fd.append('replace', String(replace));
      return fetch('/api/drafts/' + S.draft.track + '/id-photos', {
        method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Draft-Token': S.draft.token, Accept: 'application/json' },
      }).then((res) => res.json().catch(() => ({})).then((j) => {
        if (res.status === 201 && j.ok) return j.id;
        throw new Error(res.status === 429 ? T('err_rate') : j.error === 'too_many_photos' ? T('err_too_many', { n: B.maxPhotos })
          : res.status === 413 || res.status === 415 ? T('id_photo_err') : T('id_save_error'));
      }), (e) => { throw new Error(e && e.message ? e.message : T('err_network')); });
    });
  }
  function sourceOf(x) {
    if (x.srcBlob) return Promise.resolve(x.srcBlob);
    return fetch('/api/drafts/' + S.draft.track + '/photos/' + x.src + '/file', { credentials: 'same-origin', headers: { 'X-Draft-Token': S.draft.token } })
      .then((r) => { if (!r.ok) throw new Error(String(r.status)); return r.blob(); });
  }
  let idTool = null;
  function openId(x) {
    if (idTool || !B.accepting) return;
    idTool = import('./idphoto.js');
    const go = (source) => idTool.then((m) => m.openIdTool({
      T, presets: B.idPresets, ai: B.idAi, presetId: x ? x.preset : null,
      decode: (f) => prepare(f, true).then((r) => { if (r.thumb) URL.revokeObjectURL(r.thumb); return r; }),
      source: source ? { blob: source, name: x.name } : null,
      state: x ? { preset: x.preset, bg: x.bg, mode: x.mode, t: x.t, pts: x.pts, feather: x.feather } : null,
      saveLabel: x ? T('id_save') : null,
      save: (r) => uploadId(r, x ? x.id : null).then((j) => {
        const item = x || { key: ++keySeq, qty: 1, addons: [] };
        Object.assign(item, { id: j.id, src: j.src, preset: j.preset, bg: j.bg, mode: j.mode, t: j.t, pts: j.pts, feather: j.feather,
          checks: j.checks, thumb: j.thumb + '?v=' + j.id, name: r.name, srcBlob: r.original });
        item.addons = item.addons.filter((a) => ADDON[a] && ADDON[a].sizes.indexOf(item.preset) !== -1);
        if (!x) S.ids.push(item);
        idChanged();
      }),
      onClose: () => { idTool = null; },
    })).catch(() => { idTool = null; inlineErr('idErr', T('err_generic')); });
    inlineErr('idErr', '');
    if (x) {
      sourceOf(x).then(go, () => { idTool = null; inlineErr('idErr', T('id_photo_err')); });
    } else go(null);
  }
  if (B.idPresets && B.idPresets.length) {
    $('idPanel').hidden = false;
    $('idDesc').textContent = B.idDesc || '';
    $('idOpen').addEventListener('click', () => openId(null));
    $('idList').addEventListener('click', (e) => {
      const card = e.target.closest('[data-ik]');
      const x = card && S.ids.find((i) => i.key === +card.getAttribute('data-ik'));
      if (!x) return;
      if (e.target.closest('[data-iinc]')) x.qty = Math.min(99, x.qty + 1);
      else if (e.target.closest('[data-idec]')) x.qty = Math.max(1, x.qty - 1);
      else if (e.target.closest('[data-idel]')) removeId(x);
      else if (e.target.closest('[data-iedit]')) { openId(x); return; }
      else return;
      idChanged();
    });
    $('idList').addEventListener('change', (e) => {
      const el = e.target, card = el.closest('[data-ik]');
      const x = card && S.ids.find((i) => i.key === +card.getAttribute('data-ik'));
      if (!x || !el.hasAttribute('data-iaddon')) return;
      const aid = +el.value;
      x.addons = x.addons.filter((a) => a !== aid).concat(el.checked ? [aid] : []);
      idChanged();
    });
  }
  if (!B.sizes.length) { $('printOpts').hidden = true; $('printPhotos').hidden = true; }

  /* ---------- khôi phục bản nháp ---------- */
  function linesFrom(list) {
    return (list || []).filter((l) => SIZE[l.sizeId] && l.qty > 0).map((l) => ({
      key: ++keySeq, sizeId: l.sizeId, qty: Math.min(99, l.qty | 0), fit: l.fit === 'fit' ? 'fit' : 'fill',
      addons: (l.addons || []).filter((a) => applies(a, l.sizeId)), crop: l.crop || null,
      rotate: ROTATIONS.includes(l.rotate) ? l.rotate : 0, landscape: typeof l.landscape === 'boolean' ? l.landscape : null,
      filter: FILTERS.includes(l.filter) ? l.filter : 'none', border: BORDERS.includes(l.border) ? l.border : 0, date: !!l.date,
    }));
  }
  function loadDraft(saved) {
    return api('GET', '/api/drafts/' + S.draft.track).then((j) => {
      if (!j.ok) { S.draft = null; clearSaved(); return; }
      if (j.submitted) { clearSaved(); window.location.href = '/don/' + S.draft.track; return; }
      const meta = {}, order = {};
      ((saved && saved.photos) || []).forEach((p, i) => { meta[p.id] = p; order[p.id] = i; });
      const fromServer = {};
      (j.lines || []).forEach((l) => {
        (fromServer[l.photo_id] = fromServer[l.photo_id] || []).push({ sizeId: l.size_id, qty: l.qty, fit: l.fit, addons: l.addons, crop: l.crop, rotate: l.rotate, landscape: l.landscape, filter: l.filter, border: l.border, date: l.date });
      });
      j.photos.sort((a, b) => (order[a.id] != null ? order[a.id] : 1e6 + a.id) - (order[b.id] != null ? order[b.id] : 1e6 + b.id));
      S.photos = j.photos.map((p) => {
        let lines = linesFrom(meta[p.id] ? meta[p.id].lines : fromServer[p.id]);
        if (!lines.length) lines = [newLine(S.def.sizeId)];
        return { key: ++keySeq, id: p.id, name: p.name, w: p.w, h: p.h, taken: p.taken, faces: p.faces || [], lines, url: p.thumb, status: 'done' };
      });
      const idMeta = {};
      ((saved && saved.ids) || []).forEach((x) => { idMeta[x.id] = x; });
      S.ids = (j.ids || []).filter((x) => PRESET[x.preset]).map((x) => {
        const m = idMeta[x.id] || (fromServer[x.id] && fromServer[x.id][0]) || {};
        return { key: ++keySeq, id: x.id, src: x.src, preset: x.preset, bg: x.bg, mode: x.mode, t: x.t, pts: x.pts, feather: x.feather, checks: x.checks,
          thumb: x.thumb, name: x.name, qty: Math.min(99, Math.max(1, m.qty | 0 || 1)), addons: (m.addons || []).filter((a) => ADDON[a] && ADDON[a].sizes.indexOf(x.preset) !== -1) };
      });
      D.restore(j.parts || [], saved && saved.designs, j.lines);
      renderPhotos(); renderIds(); renderBar(); save();
    }, () => { /* mạng lỗi: giữ nguyên */ });
  }

  /* ---------- khởi động ---------- */
  $('shopAddr').textContent = B.shopAddress;
  $('shopHours').textContent = T('hours', { open: B.open, close: B.close });
  if (B.mapUrl) { $('mapLink').href = B.mapUrl; $('mapLink').hidden = false; }
  renderPhotos(); renderBar();
  if (location.hash === '#nhan-anh') history.replaceState(null, '', location.pathname);

  const link = location.hash.match(/^#nhap=([0-9a-f]{32})\.([0-9a-f]{32})$/);
  let saved = null;
  try { saved = JSON.parse(sessionStorage.getItem(STORE) || 'null'); } catch (e) { saved = null; }
  if (link) {
    // Mở từ "In lại đơn này" hoặc chia sẻ ảnh từ thư viện (Android): bản nháp mới do server tạo sẵn
    history.replaceState(null, '', location.pathname);
    clearSaved();
    S.draft = { track: link[1], token: link[2] };
    loadDraft(null);
  } else if (saved && saved.draft) {
    S.draft = saved.draft;
    if (saved.def && SIZE[saved.def.sizeId]) S.def = { sizeId: saved.def.sizeId, fit: saved.def.fit === 'fit' ? 'fit' : 'fill', addons: (saved.def.addons || []).filter((a) => ADDON[a]) };
    S.method = saved.method || null;
    S.zoneId = saved.zoneId || null;
    S.coupon = saved.coupon || '';
    $('coupon').value = S.coupon;
    $('name').value = saved.name || ''; $('phone').value = saved.phone || '';
    $('email').value = saved.email || '';
    renderApps();
    if (saved.app && B.apps && B.apps[saved.app]) { $('contactApp').value = saved.app; $('contactId').value = saved.appId || ''; }
    syncAppId();
    if (saved.pay === 'cash' && B.cash) S.pay = 'cash';
    if (Array.isArray(saved.notify)) S.notify = saved.notify.filter((c) => NOTIFY_ORDER.indexOf(c) !== -1);
    renderNotify();
    $('address').value = saved.address || ''; $('note').value = saved.note || '';
    loadDraft(saved);
  }
  D.mount($('designPanels'));
  const dHash = location.hash.slice(1);
  if (D.types.some((d) => d.code === dHash)) {
    history.replaceState(null, '', location.pathname);
    setTimeout(() => D.open(dHash, null), 0);
  }
  if (location.hash === '#anh-the' && B.idPresets && B.idPresets.length) {
    history.replaceState(null, '', location.pathname);
    setTimeout(() => openId(null), 0);
  }
  app.setAttribute('data-ready', '1');
  if (!B.accepting) { $('next').disabled = true; inlineErr('formErr', T('err_not_accepting')); $('pickBtn').disabled = true; }
}
