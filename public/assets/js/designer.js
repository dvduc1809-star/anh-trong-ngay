/*
 * Công cụ tạo polaroid (SPEC 5), collage (SPEC 6), sticker (SPEC 7) trên trang đặt in.
 * Khách chọn kiểu / khổ, chọn ảnh, kéo / phóng ảnh trong khung (chuột, ngón tay, bàn phím), gõ chú thích, chọn bố cục…
 * Kết quả là tham số (ảnh + khung cắt + tuỳ chọn); server kiểm lại và tự dựng bản in (App\Design, App\DesignRender).
 * Khung ở đây chỉ là xem trước gần đúng; "Xem bản in" lấy ảnh do server dựng.
 */
import { frame, adaptFrame, zoomCrop, panCrop } from './designgeo.js';
import { draw, shape, loadFonts, FONT_FAMILY } from './designdraw.js';

const X = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
const ICON = {
  minus: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14"/></svg>',
  plus: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M5 12h14M12 5v14"/></svg>',
  img: '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M21 17l-5-5-9 8"/></svg>',
  swap: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M7 7h11l-3-3M17 17H6l3 3"/></svg>',
};
const FONTS = ['hand', 'sans', 'serif'];

export function openDesigner(o) {
  const { T, esc, vnd } = o;
  const def = o.def, type = def.code;
  const LAYOUTS = {};
  (def.layouts || []).forEach((l) => { LAYOUTS[l.id] = l.cells; });
  const sizeOf = (id) => def.sizes.find((s) => s.id === id) || def.sizes[0];
  const it0 = o.item;
  const S = {
    sizeId: it0 ? it0.sizeId : def.sizes[0].id,
    photo: it0 ? it0.photo : null,
    crop: it0 && it0.crop ? Object.assign({}, it0.crop) : null,
    params: it0 ? JSON.parse(JSON.stringify(it0.params)) : initialParams(),
    active: 0, busy: false, up: null, error: '', missing: [], preview: null, previewBusy: false, note: '',
  };
  if (!sizeOf(S.sizeId)) S.sizeId = def.sizes[0].id;
  function initialParams() {
    if (type === 'polaroid') return { caption: '', font: def.sizes[0].spec.font };
    if (type === 'sticker') return { shape: (def.shapes || ['rect'])[0], land: false };
    return { layout: def.layouts[0].id, land: false, gap: 2, radius: 0, bg: def.bgs[0], caption: '', font: 'sans', cells: [] };
  }
  if (type === 'collage' && !LAYOUTS[S.params.layout]) { S.params.layout = def.layouts[0].id; S.params.cells = []; }
  if (type === 'sticker' && (def.shapes || []).indexOf(S.params.shape) === -1) S.params.shape = (def.shapes || ['rect'])[0];
  const imgs = {};
  const loadImg = (id) => (imgs[id] ? Promise.resolve(imgs[id]) : o.image(id).then((im) => { imgs[id] = im; return im; }));

  /* ---------- hộp thoại ---------- */
  const root = document.createElement('div');
  root.className = 'modal';
  root.setAttribute('role', 'dialog'); root.setAttribute('aria-modal', 'true'); root.setAttribute('aria-label', def.name);
  root.innerHTML = '<div class="box dtool" data-testid="design-tool"></div>';
  const box = root.firstChild;
  const trigger = document.activeElement;
  document.body.appendChild(root);
  document.body.style.overflow = 'hidden';
  const onKey = (e) => {
    if (e.key === 'Escape' && !S.busy) close();
    if (e.key === 'Tab') {
      const f = box.querySelectorAll('button:not([disabled]), select, input:not([type=file]):not([disabled]), textarea, [tabindex="0"]');
      if (!f.length) return;
      if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
      else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
    }
  };
  document.addEventListener('keydown', onKey);
  root.addEventListener('click', (e) => { if (e.target === root && !S.busy) close(); });
  let closed = false;
  function close(saved) {
    if (closed) return;
    closed = true;
    document.removeEventListener('keydown', onKey);
    window.removeEventListener('resize', fit);
    document.body.style.overflow = '';
    if (S.preview) URL.revokeObjectURL(S.preview);
    root.remove();
    if (o.onClose) o.onClose(!!saved);
    if (trigger && trigger.isConnected && trigger.focus) trigger.focus();
  }

  /* ---------- trạng thái → hình học ---------- */
  const size = () => sizeOf(S.sizeId);
  const item = () => ({ type, sizeId: S.sizeId, photo: S.photo, crop: S.crop, params: S.params });
  const geom = () => shape(item(), size(), LAYOUTS);
  /** Giữ khung cắt hợp lệ khi khung đổi tỉ lệ (đổi kiểu, khổ, hướng, bố cục, khoảng cách, chú thích). */
  function fixCrops() {
    const g = geom();
    if (type === 'collage') {
      const n = g.frames.length;
      S.params.cells = (S.params.cells || []).slice(0, n);
      while (S.params.cells.length < n) S.params.cells.push({ p: null, c: null });
      if (S.active >= n) S.active = 0;
    }
    g.frames.forEach((f) => {
      const ph = f.photo && o.photos[f.photo];
      if (!ph) return;
      let c = f.crop;
      const ok = c && Math.abs((c.w * ph.w) / (c.h * ph.h) / (f.w / f.h) - 1) < 0.01;
      if (!ok) c = c ? adaptFrame(c, ph.w, ph.h, f.w, f.h) : null;
      c = frame(ph.w, ph.h, ph.faces, f.w, f.h, c, o.smart, o.warnDpi).crop;
      if (type === 'collage') S.params.cells[f.i].c = c; else S.crop = c;
    });
  }
  function lowFrames() {
    return geom().frames.filter((f) => {
      const ph = f.photo && o.photos[f.photo];
      return ph && f.crop && frame(ph.w, ph.h, ph.faces, f.w, f.h, f.crop, false, o.warnDpi).low;
    }).map((f) => f.i + 1);
  }
  const emptyCount = () => (type === 'collage' ? S.params.cells.filter((c) => !c.p).length : (S.photo ? 0 : 1));

  /* ---------- giao diện ---------- */
  const head = () => '<div class="modal-head"><h2>' + esc(def.name) + '</h2><button type="button" class="icon-btn" data-x aria-label="' + esc(T('cancel')) + '">' + X + '</button></div>';
  const radio = (group, value, on, label, extra) => '<button type="button" role="radio" class="opt" data-' + group + '="' + esc(value) + '" aria-checked="' + on + '"' + (extra || '') + '>' + label + '</button>';
  function sizeField() {
    const label = T(type === 'polaroid' ? 'd_style' : 'd_size');
    return '<label class="field"><span class="label">' + esc(label) + '</span><select class="input" data-size data-testid="design-size">' +
      def.sizes.map((s) => '<option value="' + s.id + '"' + (s.id === S.sizeId ? ' selected' : '') + '>' + esc(s.name) + ' · ' + vnd(s.price) + '</option>').join('') + '</select></label>';
  }
  function pickBtn(label, multiple, testid) {
    return '<label class="btn ghost sm dpick" data-testid="' + testid + '">' + ICON.img + '<span>' + esc(label) + '</span>' +
      '<input type="file" accept="image/*,.heic,.heif" class="sr" data-file' + (multiple ? ' multiple' : '') + (S.busy ? ' disabled' : '') + '></label>';
  }
  function orientField() {
    const s = size();
    if (Math.abs(s.w - s.h) < 0.01) return '';
    return '<div class="field"><span class="label" id="dOrL">' + esc(T('d_orient')) + '</span><div class="opts" role="radiogroup" aria-labelledby="dOrL">' +
      radio('land', '0', !S.params.land, esc(T('d_portrait'))) + radio('land', '1', !!S.params.land, esc(T('d_landscape'))) + '</div></div>';
  }
  function captionField(max) {
    const v = S.params.caption || '';
    const fonts = type === 'polaroid' ? size().spec.fonts : FONTS;
    return '<label class="field"><span class="label">' + esc(T('d_caption')) + ' <span class="hint" data-count>' + esc(T('d_chars', { n: [...v].length, max })) + '</span></span>' +
      '<input class="input" data-caption maxlength="' + max + '" value="' + esc(v) + '" placeholder="' + esc(T('d_caption_ph')) + '" autocomplete="off" data-testid="design-caption"></label>' +
      '<div class="field"><span class="label" id="dFontL">' + esc(T('d_font')) + '</span><div class="opts" role="radiogroup" aria-labelledby="dFontL">' +
      fonts.map((f) => radio('font', f, (S.params.font || fonts[0]) === f, '<span style="font-family:\'' + FONT_FAMILY[f] + '\',sans-serif">Aa</span> ' + esc(T('d_font_' + f)), ' data-testid="design-font-' + f + '"')).join('') + '</div></div>' +
      '<p class="notice err" data-missing role="alert" data-testid="design-missing"' + (S.missing.length ? '' : ' hidden') + '>' + esc(S.missing.length ? T('d_missing', { chars: S.missing.join(' ') }) : '') + '</p>';
  }
  function typeControls() {
    if (type === 'polaroid') {
      const ph = S.photo && o.photos[S.photo];
      return captionField(size().spec.max_chars) +
        (ph && ph.taken ? '<button type="button" class="btn ghost sm" data-act="date" data-testid="design-date">' + esc(T('d_date')) + '</button>' : '');
    }
    if (type === 'sticker') {
      const sq = Math.abs(size().w - size().h) < 0.01;
      const name = (sh) => T(sh === 'rect' ? (sq ? 'd_shape_square' : 'd_shape_rect') : sh === 'circle' ? (sq ? 'd_shape_circle' : 'd_shape_oval') : 'd_shape_rounded');
      return '<div class="field"><span class="label" id="dShL">' + esc(T('d_shape')) + '</span><div class="opts" role="radiogroup" aria-labelledby="dShL">' +
        def.shapes.map((sh) => radio('shape', sh, S.params.shape === sh, '<i class="shp shp-' + sh + '" aria-hidden="true"></i>' + esc(name(sh)), ' data-testid="design-shape-' + sh + '"')).join('') + '</div></div>' +
        orientField() + '<p class="hint" style="margin:0">' + esc(T('d_cut_note')) + '</p>';
    }
    // collage
    const cells = S.params.cells;
    return '<div class="field"><span class="label" id="dLayL">' + esc(T('d_layout')) + '</span><div class="layouts" role="radiogroup" aria-labelledby="dLayL">' +
      def.layouts.map((l) => '<button type="button" role="radio" class="lay" data-layout="' + l.id + '" aria-checked="' + (l.id === S.params.layout) + '" aria-label="' + esc(l.name) + '" title="' + esc(l.name) + '" data-testid="design-layout">' +
        '<svg viewBox="0 0 40 52" width="40" height="52" aria-hidden="true">' + l.cells.map((c) => '<rect x="' + (c[0] * 0.4 + 0.8) + '" y="' + (c[1] * 0.52 + 0.8) + '" width="' + Math.max(1, c[2] * 0.4 - 1.6) + '" height="' + Math.max(1, c[3] * 0.52 - 1.6) + '" rx="1"/>').join('') + '</svg></button>').join('') +
      '</div></div>' + orientField() +
      '<div class="field"><span class="label">' + esc(T('d_cells')) + '</span><div class="cells" role="group" aria-label="' + esc(T('d_cells')) + '">' +
      cells.map((c, i) => '<button type="button" class="cellchip" data-cell="' + i + '" aria-pressed="' + (i === S.active) + '" draggable="' + (c.p ? 'true' : 'false') + '" data-testid="design-cell">' +
        (c.p && o.photos[c.p] ? '<img alt="" src="' + esc(o.photos[c.p].thumb || '') + '">' : '<span class="plus" aria-hidden="true">+</span>') + '<span>' + esc(T('d_cell', { n: i + 1 })) + '</span></button>').join('') + '</div>' +
      '<div class="cellacts">' + cellActs() + '</div>' +
      '<p class="hint" style="margin:0">' + esc(T('d_cells_hint')) + '</p></div>' +
      '<label class="zoom"><span class="label">' + esc(T('d_gap')) + ' <b class="mono" data-gapv>' + S.params.gap + ' mm</b></span><input type="range" min="0" max="' + def.gapMax + '" step="0.5" value="' + S.params.gap + '" data-gap data-testid="design-gap"></label>' +
      '<label class="zoom"><span class="label">' + esc(T('d_radius')) + ' <b class="mono" data-radv>' + S.params.radius + ' mm</b></span><input type="range" min="0" max="' + def.radiusMax + '" step="0.5" value="' + S.params.radius + '" data-radius data-testid="design-radius"></label>' +
      '<div class="field"><span class="label" id="dBgL">' + esc(T('d_bg')) + '</span><div class="id-bgs" role="radiogroup" aria-labelledby="dBgL">' +
      def.bgs.map((c) => '<button type="button" role="radio" class="id-bg" data-bg="' + c + '" aria-checked="' + (S.params.bg === c) + '" aria-label="' + esc(T('d_bg') + ' ' + c) + '" style="background:' + c + '"></button>').join('') + '</div></div>' +
      captionField(def.captionMax);
  }
  function cellActs() {
    const cells = S.params.cells, c = cells[S.active];
    return pickBtn(c && c.p ? T('d_change_cell', { n: S.active + 1 }) : T('d_pick_cell', { n: S.active + 1 }), false, 'design-pick-cell') +
      (cells.length > 1 && c && c.p ? '<button type="button" class="btn ghost sm" data-act="swap" data-testid="design-swap">' + ICON.swap + esc(T('d_swap')) + '</button>' : '');
  }
  function render() {
    fixCrops();
    const empty = emptyCount();
    const low = lowFrames();
    const sz = size();
    const photoBtn = type === 'collage' ? pickBtn(T('d_pick_many'), true, 'design-pick')
      : pickBtn(S.photo ? T('d_change') : T('d_pick'), false, 'design-pick');
    box.innerHTML = head() + (def.desc ? '<p class="hint" style="margin:0">' + esc(def.desc) + '</p>' : '') + sizeField() +
      '<div class="dstage" data-stage tabindex="0" role="img" aria-label="' + esc(T('d_stage')) + '" data-testid="design-stage"><canvas></canvas></div>' +
      '<div class="id-ctl">' + photoBtn +
        '<button type="button" class="btn ghost sm" data-act="out" aria-label="' + esc(T('d_zoom_out')) + '">' + ICON.minus + '</button>' +
        '<button type="button" class="btn ghost sm" data-act="in" aria-label="' + esc(T('d_zoom_in')) + '">' + ICON.plus + '</button>' +
        '<button type="button" class="btn ghost sm" data-act="reset">' + esc(T('d_reset')) + '</button></div>' +
      '<p class="id-status" role="status" aria-live="polite" data-status data-testid="design-status">' + esc(S.up ? T('d_uploading', { p: S.up }) : S.note) + '</p>' +
      typeControls() +
      (low.length ? '<p class="notice" role="status" data-testid="design-low">' + esc(type === 'collage' ? T('d_low', { cells: low.join(', ') }) : T('d_low_one')) + '</p>' : '') +
      '<div class="dprev">' + '<button type="button" class="btn ghost sm" data-act="preview" data-testid="design-preview"' + (empty || S.previewBusy ? ' disabled' : '') + '>' +
        esc(S.previewBusy ? T('d_preview_loading') : T('d_preview')) + '</button>' +
        (S.preview ? '<figure><img src="' + S.preview + '" alt="' + esc(T('d_preview_alt')) + '" data-testid="design-preview-img"><figcaption class="hint">' + esc(T('d_preview_note')) + '</figcaption></figure>' : '') + '</div>' +
      (S.error ? '<p class="notice err" role="alert" data-testid="design-error">' + esc(S.error) + '</p>' : '') +
      '<div class="actions"><span class="mono dprice">' + vnd(sz.price) + ' / ' + esc(T('per_print')) + '</span>' +
      '<button type="button" class="btn" data-act="save" data-testid="design-save"' + (S.busy ? ' disabled' : '') + '>' + esc(S.busy && !S.up ? T('d_saving') : (it0 ? T('d_save') : T('d_add'))) + '</button></div>';
    stage = box.querySelector('[data-stage]');
    cv = stage.querySelector('canvas');
    bindStage();
    fit();
    loadVisible();
  }

  /* ---------- khung vẽ ---------- */
  let stage = null, cv = null, k = 1;
  function fit() {
    if (!stage || !stage.isConnected) return;
    const g = geom();
    const maxW = Math.min(box.clientWidth - 40, 340), maxH = Math.min(window.innerHeight * 0.45, 380);
    let w = maxW, h = w * g.H / g.W;
    if (h > maxH) { h = maxH; w = h * g.W / g.H; }
    stage.style.width = Math.round(w) + 'px'; stage.style.height = Math.round(h) + 'px';
    const dpr = Math.min(2, window.devicePixelRatio || 1);
    cv.width = Math.round(w * dpr); cv.height = Math.round(h * dpr);
    cv.style.width = '100%'; cv.style.height = '100%';
    k = cv.width / g.W;
    paint();
  }
  window.addEventListener('resize', fit);
  let raf = 0;
  function paint() {
    if (raf || !cv) return;
    raf = requestAnimationFrame(() => {
      raf = 0;
      if (!cv || !cv.isConnected) return;
      draw(cv.getContext('2d'), k, item(), size(), LAYOUTS, imgs, { active: S.active });
    });
  }
  function loadVisible() {
    geom().frames.forEach((f) => { if (f.photo && !imgs[f.photo]) loadImg(f.photo).then(paint, () => {}); });
  }
  loadFonts().then(paint);

  /* ---------- kéo / phóng ---------- */
  function frameAt(clientX, clientY) {
    const r = stage.getBoundingClientRect();
    const mm = [(clientX - r.left) / r.width * geom().W, (clientY - r.top) / r.height * geom().H];
    return geom().frames.find((f) => mm[0] >= f.x && mm[0] <= f.x + f.w && mm[1] >= f.y && mm[1] <= f.y + f.h) || null;
  }
  const cropOf = (i) => (type === 'collage' ? (S.params.cells[i] || {}).c : S.crop);
  const photoOf = (i) => (type === 'collage' ? (S.params.cells[i] || {}).p : S.photo);
  function setCrop(i, c) {
    if (type === 'collage') S.params.cells[i].c = c; else S.crop = c;
    clearPreview();
    paint();
  }
  function pan(i, dxMm, dyMm) {
    const f = geom().frames[i], c = cropOf(i);
    if (!f || !c) return;
    setCrop(i, panCrop(c, -dxMm / f.w * c.w, -dyMm / f.h * c.h));
  }
  function zoom(i, factor, at) {
    const c = cropOf(i), ph = o.photos[photoOf(i)];
    if (!c || !ph) return;
    setCrop(i, zoomCrop(c, factor, ph.w, ph.h, at));
    updateLow();
  }
  let lowTimer = 0;
  function updateLow() {
    clearTimeout(lowTimer);
    lowTimer = setTimeout(() => {
      const el = box.querySelector('[data-testid=design-low]'), low = lowFrames();
      if (!!el !== !!low.length) render();
    }, 250);
  }
  function bindStage() {
    const pts = {};
    let start = null, moved = false, target = null;
    stage.addEventListener('pointerdown', (e) => {
      const f = frameAt(e.clientX, e.clientY);
      if (!f) return;
      if (type === 'collage' && f.i !== S.active) { S.active = f.i; refreshCells(); paint(); }
      target = f.i;
      stage.setPointerCapture(e.pointerId);
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      const ids = Object.keys(pts);
      start = ids.length >= 2 ? { n: 2, d: Math.hypot(pts[ids[0]].x - pts[ids[1]].x, pts[ids[0]].y - pts[ids[1]].y) || 1 } : { n: 1 };
      moved = false;
    });
    stage.addEventListener('pointermove', (e) => {
      if (!pts[e.pointerId] || target === null) return;
      const prev = pts[e.pointerId];
      pts[e.pointerId] = { x: e.clientX, y: e.clientY };
      const ids = Object.keys(pts), mmPerPx = geom().W / stage.clientWidth;
      if (Math.abs(e.clientX - prev.x) + Math.abs(e.clientY - prev.y) > 0) moved = true;
      if (ids.length === 1 && start.n === 1) pan(target, (e.clientX - prev.x) * mmPerPx, (e.clientY - prev.y) * mmPerPx);
      else if (ids.length >= 2) {
        const a = pts[ids[0]], b = pts[ids[1]], d = Math.hypot(a.x - b.x, a.y - b.y) || 1;
        zoom(target, d / start.d);
        start.d = d;
      }
    });
    const up = (e) => {
      const was = pts[e.pointerId];
      delete pts[e.pointerId];
      if (was && !moved && target !== null && !photoOf(target) && !S.busy) box.querySelector('[data-file]').click();
      if (!Object.keys(pts).length) target = null;
    };
    stage.addEventListener('pointerup', up); stage.addEventListener('pointercancel', up);
    stage.addEventListener('wheel', (e) => {
      const f = frameAt(e.clientX, e.clientY);
      if (!f || !photoOf(f.i)) return;
      e.preventDefault();
      const r = stage.getBoundingClientRect(), mm = [(e.clientX - r.left) / r.width * geom().W, (e.clientY - r.top) / r.height * geom().H];
      zoom(f.i, e.deltaY < 0 ? 1.05 : 1 / 1.05, [(mm[0] - f.x) / f.w, (mm[1] - f.y) / f.h]);
    }, { passive: false });
    stage.addEventListener('keydown', (e) => {
      const step = e.shiftKey ? 3 : 1;
      const d = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] }[e.key];
      if (d) { e.preventDefault(); pan(S.active, d[0], d[1]); return; }
      if (e.key === '+' || e.key === '=') { e.preventDefault(); zoom(S.active, 1.04); }
      else if (e.key === '-' || e.key === '_') { e.preventDefault(); zoom(S.active, 1 / 1.04); }
      else if (e.key === 'Enter' && !photoOf(S.active)) { e.preventDefault(); box.querySelector('[data-file]').click(); }
    });
  }
  /** Đổi ô đang chọn: chỉ cập nhật nút ô và các nút thao tác ô (không dựng lại khung vẽ đang được kéo). */
  function refreshCells() {
    box.querySelectorAll('[data-cell]').forEach((b) => b.setAttribute('aria-pressed', String(+b.getAttribute('data-cell') === S.active)));
    const acts = box.querySelector('.cellacts');
    if (acts) acts.innerHTML = cellActs();
  }

  /* ---------- ảnh ---------- */
  function setStatus(text) { S.note = text; const el = box.querySelector('[data-status]'); if (el) el.textContent = text; }
  function addFiles(files) {
    files = Array.prototype.slice.call(files || []);
    if (!files.length || S.busy) return;
    if (type !== 'collage') files = files.slice(0, 1);
    let targets = [];
    if (type === 'collage') {
      const cells = S.params.cells;
      if (files.length === 1) targets = [S.active];
      else {
        for (let i = 0; i < cells.length; i++) { const j = (S.active + i) % cells.length; if (!cells[j].p) targets.push(j); }
        if (!targets.length) targets = [S.active];
      }
      if (files.length > targets.length) { setStatus(T('d_extra', { n: targets.length })); files = files.slice(0, targets.length); }
    }
    S.busy = true; S.error = ''; S.up = 0;
    render();
    const prog = files.map(() => 0);
    o.upload(files, (i, p) => { prog[i] = p; S.up = Math.round(prog.reduce((a, b) => a + b, 0) / files.length); setStatus(T('d_uploading', { p: S.up })); })
      .then((list) => {
        list.forEach((ph, i) => {
          if (!ph) return;
          if (type === 'collage') { S.params.cells[targets[i]] = { p: ph.id, c: null }; } else { S.photo = ph.id; S.crop = null; }
        });
        if (list.some((x) => !x)) S.error = T('d_upload_err');
        S.busy = false; S.up = null; S.note = '';
        clearPreview(true);
        if (type === 'polaroid') checkCaption();
        render();
      }, (e) => { S.busy = false; S.up = null; S.note = ''; S.error = (e && e.message) || T('d_upload_err'); render(); });
  }
  function clearPreview(silent) {
    if (!S.preview) return;
    URL.revokeObjectURL(S.preview);
    S.preview = null;
    if (!silent) { const fig = box.querySelector('.dprev figure'); if (fig) fig.remove(); }
  }

  /* ---------- chú thích: báo ký tự phông không có ---------- */
  let capTimer = 0, capSeq = 0;
  function checkCaption() {
    clearTimeout(capTimer);
    const text = (S.params.caption || '').trim(), font = S.params.font || 'sans';
    if (!text) { S.missing = []; showMissing(); return; }
    capTimer = setTimeout(() => {
      const seq = ++capSeq;
      o.check(text, font).then((m) => { if (seq === capSeq) { S.missing = m || []; showMissing(); } }, () => {});
    }, 350);
  }
  function showMissing() {
    const el = box.querySelector('[data-missing]');
    if (!el) return;
    el.hidden = !S.missing.length;
    el.textContent = S.missing.length ? T('d_missing', { chars: S.missing.join(' ') }) : '';
  }

  /* ---------- lưu ---------- */
  function line() {
    if (type === 'collage') {
      return { photo_id: S.params.cells[0].p, size_id: S.sizeId, qty: 1, addons: [], params: S.params };
    }
    return { photo_id: S.photo, size_id: S.sizeId, qty: 1, addons: [], crop: S.crop, params: S.params };
  }
  function save() {
    if (S.busy) return;
    if (emptyCount()) { S.error = T(type === 'collage' ? 'd_need_cells' : 'd_need_photo'); render(); return; }
    if (S.missing.length) { S.error = T('d_glyphs'); render(); return; }
    S.busy = true; S.error = ''; render();
    const out = { type, sizeId: S.sizeId, photo: type === 'collage' ? S.params.cells[0].p : S.photo, crop: type === 'collage' ? null : S.crop, params: JSON.parse(JSON.stringify(S.params)) };
    Promise.resolve(o.save(out)).then(() => { S.busy = false; close(true); }, (e) => { S.busy = false; S.error = (e && e.message) || T('err_generic'); render(); });
  }

  /* ---------- sự kiện ---------- */
  box.addEventListener('click', (e) => {
    if (e.target.closest('[data-x]')) { if (!S.busy) close(); return; }
    const t = e.target.closest('button');
    if (!t || t.disabled) return;
    if (t.hasAttribute('data-land')) { S.params.land = t.getAttribute('data-land') === '1'; clearPreview(true); render(); return; }
    if (t.hasAttribute('data-font')) { S.params.font = t.getAttribute('data-font'); box.querySelectorAll('[data-font]').forEach((b) => b.setAttribute('aria-checked', String(b === t))); clearPreview(); checkCaption(); paint(); return; }
    if (t.hasAttribute('data-shape')) { S.params.shape = t.getAttribute('data-shape'); box.querySelectorAll('[data-shape]').forEach((b) => b.setAttribute('aria-checked', String(b === t))); clearPreview(); paint(); return; }
    if (t.hasAttribute('data-layout')) { S.params.layout = +t.getAttribute('data-layout'); clearPreview(true); render(); const b = box.querySelector('[data-layout="' + S.params.layout + '"]'); if (b) b.focus(); return; }
    if (t.hasAttribute('data-bg')) { S.params.bg = t.getAttribute('data-bg'); box.querySelectorAll('[data-bg]').forEach((b) => b.setAttribute('aria-checked', String(b === t))); clearPreview(); paint(); return; }
    if (t.hasAttribute('data-cell')) { S.active = +t.getAttribute('data-cell'); refreshCells(); paint(); return; }
    const act = t.getAttribute('data-act');
    if (act === 'in') zoom(S.active, 1.08);
    else if (act === 'out') zoom(S.active, 1 / 1.08);
    else if (act === 'reset') { const f = geom().frames[S.active], ph = f && o.photos[photoOf(S.active)]; if (ph) setCrop(S.active, frame(ph.w, ph.h, ph.faces, f.w, f.h, null, o.smart, o.warnDpi).crop); updateLow(); }
    else if (act === 'swap') {
      const c = S.params.cells, j = (S.active + 1) % c.length;
      const a = c[S.active]; c[S.active] = c[j]; c[j] = a;
      c[S.active].c = null; c[j].c = null; S.active = j; clearPreview(true); render();
    } else if (act === 'date') {
      const ph = o.photos[S.photo], m = ph && /^(\d{4})-(\d{2})-(\d{2})/.exec(ph.taken || '');
      if (!m) return;
      const d = m[3] + '.' + m[2] + '.' + m[1], cur = (S.params.caption || '').trim(), max = size().spec.max_chars;
      if (cur.indexOf(d) === -1) S.params.caption = [...(cur ? cur + ' · ' + d : d)].slice(0, max).join('');
      const inp = box.querySelector('[data-caption]');
      if (inp) inp.value = S.params.caption;
      onCaption();
    } else if (act === 'preview') {
      S.previewBusy = true; render();
      o.preview(line()).then((blob) => {
        S.previewBusy = false; clearPreview(true); S.preview = URL.createObjectURL(blob); render();
        const img = box.querySelector('[data-testid=design-preview-img]'); if (img) img.scrollIntoView({ block: 'nearest' });
      }, (e) => { S.previewBusy = false; S.error = (e && e.message) || T('err_generic'); render(); });
    } else if (act === 'save') save();
  });
  function onCaption() {
    const el = box.querySelector('[data-count]'), max = type === 'polaroid' ? size().spec.max_chars : def.captionMax;
    if (el) el.textContent = T('d_chars', { n: [...(S.params.caption || '')].length, max });
    clearPreview();
    checkCaption();
    if (type === 'collage') { fixCrops(); fit(); } else paint();
  }
  box.addEventListener('input', (e) => {
    const el = e.target;
    if (el.hasAttribute('data-caption')) {
      const had = (S.params.caption || '').trim() !== '';
      S.params.caption = el.value;
      onCaption();
      // collage: có / không chú thích làm đổi tỉ lệ ô (dải chú thích) → cập nhật cảnh báo ảnh nhỏ
      if (type === 'collage' && had !== (el.value.trim() !== '')) updateLow();
    } else if (el.hasAttribute('data-gap')) {
      S.params.gap = +el.value; box.querySelector('[data-gapv]').textContent = S.params.gap + ' mm'; clearPreview(); fixCrops(); paint(); updateLow();
    } else if (el.hasAttribute('data-radius')) {
      S.params.radius = +el.value; box.querySelector('[data-radv]').textContent = S.params.radius + ' mm'; clearPreview(); paint();
    }
  });
  box.addEventListener('change', (e) => {
    const el = e.target;
    if (el.hasAttribute('data-size')) {
      S.sizeId = +el.value;
      if (type === 'polaroid') {
        const fonts = size().spec.fonts;
        if (fonts.indexOf(S.params.font) === -1) S.params.font = size().spec.font;
        const max = size().spec.max_chars;
        if ([...(S.params.caption || '')].length > max) S.params.caption = [...S.params.caption].slice(0, max).join('');
      }
      if (type !== 'polaroid' && Math.abs(size().w - size().h) < 0.01) S.params.land = false;
      clearPreview(true); render();
      const sel = box.querySelector('[data-size]'); if (sel) sel.focus();
      return;
    }
    if (el.hasAttribute('data-file') && el.files) { const f = el.files; addFiles(f); el.value = ''; }
  });
  // collage: kéo ô ảnh này thả lên ô khác để đổi chỗ (máy tính)
  let dragFrom = null;
  box.addEventListener('dragstart', (e) => { const b = e.target.closest('[data-cell]'); if (b) { dragFrom = +b.getAttribute('data-cell'); e.dataTransfer.effectAllowed = 'move'; } });
  box.addEventListener('dragover', (e) => { if (dragFrom !== null && e.target.closest('[data-cell]')) e.preventDefault(); });
  box.addEventListener('drop', (e) => {
    const b = e.target.closest('[data-cell]');
    if (dragFrom === null || !b) return;
    e.preventDefault();
    const to = +b.getAttribute('data-cell'), c = S.params.cells;
    if (to !== dragFrom) { const a = c[dragFrom]; c[dragFrom] = c[to]; c[to] = a; c[to].c = null; c[dragFrom].c = null; S.active = to; clearPreview(true); render(); }
    dragFrom = null;
  });

  render();
  if (S.params.caption) checkCaption();
  const first = box.querySelector('[data-size]');
  if (first) first.focus();
  return { close };
}
