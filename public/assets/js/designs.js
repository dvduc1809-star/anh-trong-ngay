/*
 * Polaroid / collage / sticker trên trang đặt in (giai đoạn 7): khối từng loại ở bước 1, dòng trong giỏ ở bước 2,
 * lưu tạm trong phiên, khôi phục sau khi tải lại trang. Công cụ tạo nằm ở designer.js (chỉ nạp khi mở).
 * Ảnh của các sản phẩm này được tải lên với kind=part (không hiện ở lưới ảnh in thường).
 */
import { frame } from './designgeo.js';
import { draw, shape, loadFonts } from './designdraw.js';

export function createDesigns(ctx) {
  const { B, T, esc, vnd, num, ICON } = ctx;
  const TYPES = (B.design || []).filter((d) => d.sizes && d.sizes.length);
  const DEF = {}, SIZE = {}, LAYOUTS = {};
  TYPES.forEach((d) => {
    DEF[d.code] = d;
    d.sizes.forEach((s) => { SIZE[s.id] = Object.assign({ type: d.code, roundK: d.roundK }, s); });
    (d.layouts || []).forEach((l) => { LAYOUTS[l.id] = l.cells; });
  });
  const photos = {};
  const imgs = {};
  let items = [];
  let tool = null;

  const addonsOf = (x) => ((DEF[x.type] && DEF[x.type].addons) || []).filter((a) => a.sizes.indexOf(x.sizeId) !== -1);
  const photoIds = (x) => (x.type === 'collage' ? (x.params.cells || []).map((c) => c.p) : [x.photo]).filter(Boolean);
  const valid = (x) => SIZE[x.sizeId] && SIZE[x.sizeId].type === x.type && photoIds(x).length && photoIds(x).every((id) => photos[id])
    && (x.type !== 'collage' || (LAYOUTS[x.params.layout] && (x.params.cells || []).length === LAYOUTS[x.params.layout].length && x.params.cells.every((c) => c.p)));

  function image(id) {
    if (imgs[id]) return Promise.resolve(imgs[id]);
    const ph = photos[id];
    if (!ph) return Promise.reject(new Error('photo'));
    return new Promise((res, rej) => {
      const im = new Image();
      im.onload = () => { imgs[id] = im; res(im); };
      im.onerror = () => rej(new Error('img'));
      im.src = ph.src || ph.thumb;
    });
  }

  /* ---------- khối ở bước 1 ---------- */
  function panelHtml(d) {
    return '<div class="panel dpanel" data-dtype="' + d.code + '" data-testid="design-panel-' + d.code + '">' +
      '<h2 id="' + d.code + '">' + esc(d.name) + '</h2>' + (d.desc ? '<p class="hint" style="margin:0">' + esc(d.desc) + '</p>' : '') +
      '<div class="idlist" data-dlist></div>' +
      '<button type="button" class="btn ghost" data-dnew data-testid="design-new-' + d.code + '">' + ICON.plus + esc(T('d_new_' + d.code)) + '</button>' +
      '<p class="notice err" data-derr role="alert" hidden></p></div>';
  }
  function mount(container) {
    if (!container || !TYPES.length) return;
    container.innerHTML = TYPES.map(panelHtml).join('');
    container.addEventListener('click', (e) => {
      const panel = e.target.closest('[data-dtype]');
      if (!panel) return;
      if (e.target.closest('[data-dnew]')) { open(panel.getAttribute('data-dtype'), null); return; }
      const card = e.target.closest('[data-dk]');
      const x = card && items.find((i) => i.key === +card.getAttribute('data-dk'));
      if (!x) return;
      if (e.target.closest('[data-dinc]')) x.qty = Math.min(99, x.qty + 1);
      else if (e.target.closest('[data-ddec]')) x.qty = Math.max(1, x.qty - 1);
      else if (e.target.closest('[data-ddel]')) { remove(x); }
      else if (e.target.closest('[data-dedit]')) { open(x.type, x); return; }
      else return;
      changed();
    });
    container.addEventListener('change', (e) => {
      const el = e.target, card = el.closest('[data-dk]');
      const x = card && items.find((i) => i.key === +card.getAttribute('data-dk'));
      if (!x || !el.hasAttribute('data-daddon')) return;
      const aid = +el.value;
      x.addons = x.addons.filter((a) => a !== aid).concat(el.checked ? [aid] : []);
      changed();
    });
    render();
  }
  function label(x) {
    const s = SIZE[x.sizeId], p = x.params, bits = [s.name];
    if (x.type === 'polaroid' && (p.caption || '').trim()) bits.push('“' + p.caption.trim() + '”');
    if (x.type === 'sticker') {
      const sq = Math.abs(s.w - s.h) < 0.01;
      bits.push(T(p.shape === 'circle' ? (sq ? 'd_shape_circle' : 'd_shape_oval') : p.shape === 'rounded' ? 'd_shape_rounded' : (sq ? 'd_shape_square' : 'd_shape_rect')));
    }
    if (x.type === 'collage') bits.push(T('d_cells_n', { n: (p.cells || []).length }));
    return bits.join(' · ');
  }
  function render() {
    TYPES.forEach((d) => {
      const panel = document.querySelector('[data-dtype="' + d.code + '"]');
      if (!panel) return;
      const list = items.filter((x) => x.type === d.code);
      panel.querySelector('[data-dlist]').innerHTML = list.map((x) => {
        const s = SIZE[x.sizeId];
        return '<div class="idcard dcard" data-dk="' + x.key + '" data-testid="design-card">' +
          '<canvas class="dthumb" width="96" height="96" role="img" aria-label="' + esc(d.name + ' · ' + s.name) + '"></canvas>' +
          '<div class="ct"><b>' + esc(label(x)) + '</b><span class="hint">' + vnd(s.price) + ' / ' + esc(T('per_print')) + '</span>' +
          '<div class="acts"><span class="stepper sm" role="group" aria-label="' + esc(T('qty_short')) + '"><button type="button" data-ddec aria-label="' + esc(T('less')) + '">' + ICON.minus + '</button>' +
          '<span data-testid="design-qty">' + x.qty + '</span><button type="button" data-dinc aria-label="' + esc(T('more')) + '">' + ICON.plus + '</button></span>' +
          addonsOf(x).map((a) => '<label class="check"><input type="checkbox" data-daddon value="' + a.id + '"' + (x.addons.indexOf(a.id) !== -1 ? ' checked' : '') + '> ' + esc(a.name) + ' <small class="mono">+' + num(a.price) + '</small></label>').join('') +
          '<button type="button" class="btn ghost sm" data-dedit data-testid="design-edit">' + esc(T('d_edit')) + '</button>' +
          '<button type="button" class="icon-btn" data-ddel aria-label="' + esc(T('d_remove')) + '" data-testid="design-remove">' + ICON.x + '</button></div></div></div>';
      }).join('');
      list.forEach((x) => thumb(x, panel.querySelector('[data-dk="' + x.key + '"] canvas')));
    });
  }
  /** Ảnh nhỏ của sản phẩm: vẽ bằng cùng hàm với khung chỉnh. */
  function thumb(x, cv) {
    if (!cv) return;
    const s = SIZE[x.sizeId], g = shape(x, s, LAYOUTS), box = 96, dpr = Math.min(2, window.devicePixelRatio || 1);
    const w = g.W >= g.H ? box : box * g.W / g.H, h = g.W >= g.H ? box * g.H / g.W : box;
    cv.width = Math.round(w * dpr); cv.height = Math.round(h * dpr);
    cv.style.width = Math.round(w) + 'px'; cv.style.height = Math.round(h) + 'px';
    const paint = () => { if (cv.isConnected) draw(cv.getContext('2d'), cv.width / g.W, x, s, LAYOUTS, imgs, { plus: false }); };
    paint();
    Promise.all(photoIds(x).map((id) => image(id).catch(() => null))).then(paint);
    loadFonts().then(paint);
  }

  /* ---------- công cụ ---------- */
  function open(type, x) {
    if (tool || !B.accepting || !DEF[type]) return;
    const panel = document.querySelector('[data-dtype="' + type + '"]');
    const err = panel && panel.querySelector('[data-derr]');
    if (err) err.hidden = true;
    tool = import('./designer.js');
    tool.then((m) => m.openDesigner({
      T, esc, vnd, num, def: DEF[type], item: x ? { type: x.type, sizeId: x.sizeId, photo: x.photo, crop: x.crop, params: x.params } : null,
      photos, image, smart: !!B.smartCrop, warnDpi: B.warnDpi,
      upload: (files, onProgress) => ctx.ensureDraft().then(() => {
        const out = [];
        let chain = Promise.resolve();
        Array.prototype.forEach.call(files, (f, i) => {
          chain = chain.then(() => ctx.uploadPart(f, (p) => onProgress(i, p)).then((ph) => {
            photos[ph.id] = ph; out[i] = ph; onProgress(i, 100);
          }, (e) => { if (e && e.fatal) throw e; out[i] = null; }));
        });
        return chain.then(() => out);
      }),
      check: (text, font) => ctx.ensureDraft().then(() => ctx.api('POST', '/api/drafts/' + ctx.draft().track + '/caption-check', { text, font }))
        .then((j) => (j.ok ? j.missing : [])),
      preview: (line) => ctx.ensureDraft().then(() => fetch('/api/drafts/' + ctx.draft().track + '/preview', {
        method: 'POST', credentials: 'same-origin', body: JSON.stringify({ line }),
        headers: { 'Content-Type': 'application/json', 'X-Draft-Token': ctx.draft().token },
      })).then((r) => {
        if (r.ok) return r.blob();
        throw new Error(r.status === 429 ? T('err_rate') : T('d_preview_err'));
      }),
      save: (out) => {
        const it = x || { key: ctx.nextKey(), qty: 1, addons: [] };
        Object.assign(it, out);
        it.addons = it.addons.filter((a) => addonsOf(it).some((d) => d.id === a));
        if (!x) items.push(it);
        changed();
      },
      onClose: () => { tool = null; gc(); },
    })).catch(() => { tool = null; if (err) { err.textContent = T('err_generic'); err.hidden = false; } });
  }
  function remove(x) {
    items = items.filter((i) => i !== x);
    gc();
  }
  /** Xoá trên server những ảnh không còn sản phẩm nào dùng (ảnh tải lên rồi bỏ, đổi ảnh…). */
  function gc() {
    const used = new Set();
    items.forEach((x) => photoIds(x).forEach((id) => used.add(id)));
    Object.keys(photos).forEach((id) => {
      if (used.has(+id)) return;
      if (photos[id].src && photos[id].src.indexOf('blob:') === 0) URL.revokeObjectURL(photos[id].src);
      delete photos[id]; delete imgs[id];
      if (ctx.draft()) ctx.api('DELETE', '/api/drafts/' + ctx.draft().track + '/photos/' + id);
    });
  }
  function changed() { render(); ctx.onChange(); }

  /* ---------- giá, gửi đơn, giỏ ---------- */
  const live = () => items.filter(valid);
  const pricingLines = () => live().map((x) => ({ size_id: x.sizeId, qty: x.qty, addon_ids: x.addons }));
  const submitLines = () => live().map((x) => (x.type === 'collage'
    ? { photo_id: x.params.cells[0].p, size_id: x.sizeId, qty: x.qty, addons: x.addons, params: x.params }
    : { photo_id: x.photo, size_id: x.sizeId, qty: x.qty, addons: x.addons, crop: x.crop, params: x.params }));
  function cartRows(priced, offset) {
    return live().map((x, j) => {
      const pr = priced[offset + j] || { unit: 0, addon_unit: 0, total: 0, line_total: 0 };
      const total = pr.total != null ? pr.total : pr.line_total;
      const opts = [DEF[x.type].name].concat(x.addons.map((a) => (addonsOf(x).find((d) => d.id === a) || {}).name)).filter(Boolean).join(' · ');
      return '<div class="crow" data-dk="' + x.key + '" data-testid="design-cart-row">' +
        '<canvas class="dthumb" width="44" height="44" aria-hidden="true"></canvas>' +
        '<span class="ct"><b>' + esc(label(x)) + '</b><small>' + esc(opts) + '</small><small class="mono">' + vnd(pr.unit + pr.addon_unit) + ' / ' + esc(T('per_print')) + '</small></span>' +
        '<span class="cq"><span class="stepper sm"><button type="button" data-cdec aria-label="' + esc(T('less')) + '">' + ICON.minus + '</button><span data-cqty>' + x.qty + '</span>' +
        '<button type="button" data-cinc aria-label="' + esc(T('more')) + '">' + ICON.plus + '</button></span>' +
        '<b class="mono" data-testid="line-total">' + vnd(total) + '</b></span>' +
        '<button type="button" class="icon-btn" data-cdel aria-label="' + esc(T('d_remove')) + '">' + ICON.x + '</button></div>';
    }).join('');
  }
  function paintCart(root) {
    live().forEach((x) => {
      const cv = root.querySelector('[data-dk="' + x.key + '"] canvas');
      if (cv) {
        const s = SIZE[x.sizeId], g = shape(x, s, LAYOUTS), dpr = Math.min(2, window.devicePixelRatio || 1), box = 56;
        const w = g.W >= g.H ? box : box * g.W / g.H, h = g.W >= g.H ? box * g.H / g.W : box;
        cv.width = Math.round(w * dpr); cv.height = Math.round(h * dpr);
        cv.style.width = Math.round(w) + 'px'; cv.style.height = Math.round(h) + 'px';
        const paint = () => { if (cv.isConnected) draw(cv.getContext('2d'), cv.width / g.W, x, s, LAYOUTS, imgs, { plus: false }); };
        paint();
        Promise.all(photoIds(x).map((id) => image(id).catch(() => null))).then(paint);
      }
    });
  }
  /** Nút trong dòng giỏ. true nếu là dòng của khối này. */
  function cartClick(row, e) {
    if (!row.hasAttribute('data-dk')) return false;
    const x = items.find((i) => i.key === +row.getAttribute('data-dk'));
    if (!x) return true;
    if (e.target.closest('[data-cinc]')) x.qty = Math.min(99, x.qty + 1);
    else if (e.target.closest('[data-cdec]')) x.qty = Math.max(1, x.qty - 1);
    else if (e.target.closest('[data-cdel]')) remove(x);
    else return true;
    render();
    return 'changed';
  }
  const qty = () => live().reduce((a, x) => a + x.qty, 0);
  function sizeCounts(qtyBySize) {
    return Object.keys(SIZE).filter((id) => qtyBySize[id]).map((id) => T('size_count', { n: qtyBySize[id], size: SIZE[id].name }));
  }

  /* ---------- lưu tạm / khôi phục ---------- */
  const serialize = () => items.map((x) => ({ type: x.type, sizeId: x.sizeId, qty: x.qty, addons: x.addons, photo: x.photo, crop: x.crop, params: x.params }));
  /** parts: ảnh kind=part của bản nháp (server); saved: danh sách đã lưu trong phiên; lines: dòng server (vd "In lại đơn này"). */
  function restore(parts, saved, lines) {
    (parts || []).forEach((p) => { photos[p.id] = { id: p.id, w: p.w, h: p.h, faces: p.faces || [], taken: p.taken, thumb: p.thumb, src: p.thumb }; });
    let list = saved;
    if (!list || !list.length) {
      list = (lines || []).filter((l) => DEF[l.type] && l.params).map((l) => ({
        type: l.type, sizeId: l.size_id, qty: l.qty, addons: l.addons || [], photo: l.photo_id, crop: l.type === 'collage' ? null : l.crop, params: l.params,
      }));
    }
    items = (list || []).map((x) => Object.assign({}, x, { key: ctx.nextKey(), qty: Math.min(99, Math.max(1, x.qty | 0 || 1)), addons: x.addons || [] }))
      .filter((x) => {
        if (!valid(x)) return false;
        x.addons = x.addons.filter((a) => addonsOf(x).some((d) => d.id === a));
        // khung cắt chưa có / không khớp (vd kiểu đã đổi thông số): server sẽ tự đặt lại, ở đây tính sẵn để xem trước đúng
        const g = shape(x, SIZE[x.sizeId], LAYOUTS);
        g.frames.forEach((f) => {
          const ph = photos[f.photo];
          if (!ph) return;
          const c = frame(ph.w, ph.h, ph.faces, f.w, f.h, f.crop, !!B.smartCrop, B.warnDpi).crop;
          if (x.type === 'collage') x.params.cells[f.i].c = c; else x.crop = c;
        });
        return true;
      });
    gc();
    render();
  }

  return {
    has: TYPES.length > 0, types: TYPES, sizes: SIZE, mount, render, open,
    pricingLines, submitLines, cartRows, paintCart, cartClick, qty, sizeCounts, serialize, restore,
    errorText: (code) => T({ caption_glyphs: 'd_glyphs', caption_long: 'd_caption_long', cells: 'd_need_cells' }[code] || 'd_invalid'),
  };
}
