/*
 * Vẽ polaroid / collage / sticker lên canvas (khung chỉnh và ảnh nhỏ trên trang đặt in) — gần đúng bản in do server dựng
 * (App\DesignRender). Bản in thật xem bằng nút "Xem bản in" (server dựng). Hình học từ designgeo.js (khớp App\Design).
 */
import { cellRects, collageBand, paper, roundRadius } from './designgeo.js';

export const FONT_FAMILY = { sans: 'atn-cap-sans', serif: 'atn-cap-serif', hand: 'atn-cap-hand' };
let fontsP = null;
/** Nạp phông chú thích tự host (cùng phông server dùng khi in). Chữ Trung/Hàn dùng phông hệ thống khi xem trước. */
export function loadFonts() {
  if (!fontsP) {
    fontsP = typeof FontFace === 'undefined' ? Promise.resolve() : Promise.all(Object.keys(FONT_FAMILY).map((k) => {
      const f = new FontFace(FONT_FAMILY[k], 'url(/assets/fonts/caption-' + k + '.woff2)');
      return f.load().then((ff) => { document.fonts.add(ff); }, () => {});
    }));
  }
  return fontsP;
}
const family = (face) => "'" + (FONT_FAMILY[face] || FONT_FAMILY.sans) + "', 'Noto Sans', sans-serif";

/**
 * Hình học một sản phẩm: khổ theo hướng (mm) và các khung ảnh.
 * it: { type, params, crop, photo } ; size: { w, h, spec } ; layouts: id → ô (%) (collage)
 */
export function shape(it, size, layouts) {
  const [W, H] = paper(it.type, size.w, size.h, it.params);
  const out = { W, H, frames: [], band: null };
  if (it.type === 'polaroid') {
    const sp = size.spec, win = sp.window;
    out.frames.push({ x: win[0], y: win[1], w: win[2], h: win[3], photo: it.photo, crop: it.crop, i: 0 });
    out.band = { x: sp.band[0], y: sp.band[1], w: sp.band[2], h: sp.band[3], lines: 2, mm: sp.font_mm, color: sp.text };
  } else if (it.type === 'sticker') {
    out.frames.push({ x: 0, y: 0, w: W, h: H, photo: it.photo, crop: it.crop, i: 0 });
  } else {
    const p = it.params, cells = (layouts && layouts[p.layout]) || [];
    const cap = (p.caption || '').trim() !== '';
    const band = cap ? collageBand(W, H) : 0;
    cellRects(cells, W, H, p.gap || 0, band).forEach((r, i) => {
      const c = (p.cells || [])[i] || {};
      out.frames.push({ x: r[0], y: r[1], w: r[2], h: r[3], photo: c.p || null, crop: c.c || null, i });
    });
    if (cap) out.band = { x: 0, y: H - band, w: W, h: band, lines: 1, mm: band * 0.5, color: null };
  }
  return out;
}

function roundRect(ctx, x, y, w, h, r) {
  r = Math.max(0, Math.min(r, w / 2, h / 2));
  ctx.beginPath();
  ctx.moveTo(x + r, y);
  ctx.arcTo(x + w, y, x + w, y + h, r);
  ctx.arcTo(x + w, y + h, x, y + h, r);
  ctx.arcTo(x, y + h, x, y, r);
  ctx.arcTo(x, y, x + w, y, r);
  ctx.closePath();
}
function shapePath(ctx, kind, x, y, w, h, r) {
  if (kind === 'circle') { ctx.beginPath(); ctx.ellipse(x + w / 2, y + h / 2, w / 2, h / 2, 0, 0, Math.PI * 2); ctx.closePath(); }
  else roundRect(ctx, x, y, w, h, kind === 'rounded' ? r : 0);
}

/** Ngắt chữ như App\TextRender::wrap: ngắt ở khoảng trắng; chữ Hán / kana ngắt được giữa hai chữ. */
function wrap(ctx, text, maxW) {
  const parts = text.match(/[⺀-꓏豈-﫿＀-￯]|[^\s⺀-꓏豈-﫿＀-￯]+\s?|\s/g) || [];
  const lines = [];
  let cur = '';
  parts.forEach((piece) => {
    if (ctx.measureText((cur + piece).trimEnd()).width <= maxW) { cur += piece; return; }
    if (cur.trim()) { lines.push(cur.trimEnd()); cur = ''; }
    piece = piece.trimStart();
    while (ctx.measureText(piece.trimEnd()).width > maxW && piece.length > 1) {
      let cut = piece.length - 1;
      while (cut > 1 && ctx.measureText(piece.slice(0, cut)).width > maxW) cut--;
      lines.push(piece.slice(0, cut)); piece = piece.slice(cut);
    }
    cur = piece;
  });
  if (cur.trim()) lines.push(cur.trimEnd());
  return lines.length ? lines : [''];
}

function caption(ctx, k, text, face, b, color) {
  const maxW = Math.max(1, (b.w - 2) * k);
  const px0 = b.mm * k;
  let px = px0, lines;
  const fit = () => { ctx.font = px + 'px ' + family(face); lines = wrap(ctx, text, maxW); };
  fit();
  while ((lines.length > b.lines || px * 1.25 * lines.length > b.h * k) && px > 0.55 * px0) { px *= 0.92; fit(); }
  if (lines.length > b.lines) {
    lines = lines.slice(0, b.lines);
    let last = lines[b.lines - 1];
    while (last.length > 1 && ctx.measureText(last + '…').width > maxW) last = last.slice(0, -1);
    lines[b.lines - 1] = last.trimEnd() + '…';
  }
  ctx.fillStyle = color;
  ctx.textAlign = 'center';
  ctx.textBaseline = 'alphabetic';
  const lh = 1.25 * px, top = b.y * k + (b.h * k - lh * lines.length) / 2;
  lines.forEach((ln, i) => ctx.fillText(ln, (b.x + b.w / 2) * k, top + i * lh + 0.125 * px + 0.92 * px));
}

/**
 * Vẽ sản phẩm vào ctx ở tỉ lệ k (điểm ảnh / mm). imgs: id ảnh → ảnh đã nạp (Image / ImageBitmap).
 * opts.active: số ô đang chọn (viền nổi bật); opts.emptyColor: màu ô chưa có ảnh; opts.marks: vẽ đường cắt sticker.
 */
export function draw(ctx, k, it, size, layouts, imgs, opts = {}) {
  const g = shape(it, size, layouts);
  const W = g.W * k, H = g.H * k;
  ctx.save();
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  ctx.clearRect(0, 0, ctx.canvas.width, ctx.canvas.height);
  const bg = it.type === 'polaroid' ? size.spec.color : it.type === 'collage' ? (it.params.bg || '#ffffff') : '#ffffff';
  ctx.fillStyle = bg;
  ctx.fillRect(0, 0, W, H);
  ctx.imageSmoothingEnabled = true;
  ctx.imageSmoothingQuality = 'high';
  const sh = it.type === 'sticker' ? (it.params.shape || 'rect') : null;
  const rr = it.type === 'sticker' ? roundRadius(g.W, g.H, size.roundK || 0.12) * k : (it.type === 'collage' ? (it.params.radius || 0) * k : 0);
  g.frames.forEach((f) => {
    const x = f.x * k, y = f.y * k, w = f.w * k, h = f.h * k;
    ctx.save();
    if (sh) { shapePath(ctx, sh, x, y, w, h, rr); ctx.clip(); } else if (rr > 0) { roundRect(ctx, x, y, w, h, rr); ctx.clip(); }
    const img = f.photo && imgs[f.photo];
    if (img && f.crop) {
      const iw = img.naturalWidth || img.width, ih = img.naturalHeight || img.height;
      ctx.drawImage(img, f.crop.x / 100 * iw, f.crop.y / 100 * ih, f.crop.w / 100 * iw, f.crop.h / 100 * ih, x, y, w, h);
    } else {
      ctx.fillStyle = opts.emptyColor || '#e6e2da';
      ctx.fillRect(x, y, w, h);
      if (opts.plus !== false && w > 24 && h > 24) {
        ctx.strokeStyle = '#8a8578'; ctx.lineWidth = Math.max(1.5, k * 0.6);
        const s = Math.min(w, h) * 0.12, cx = x + w / 2, cy = y + h / 2;
        ctx.beginPath(); ctx.moveTo(cx - s, cy); ctx.lineTo(cx + s, cy); ctx.moveTo(cx, cy - s); ctx.lineTo(cx, cy + s); ctx.stroke();
      }
    }
    ctx.restore();
    if (opts.active === f.i && g.frames.length > 1) {
      ctx.save(); ctx.strokeStyle = '#2563eb'; ctx.lineWidth = Math.max(2, k * 0.5); ctx.setLineDash([]);
      ctx.strokeRect(x + 1, y + 1, w - 2, h - 2); ctx.restore();
    }
  });
  if (sh && opts.marks !== false) {
    ctx.save(); ctx.strokeStyle = '#b0b0b0'; ctx.lineWidth = Math.max(1, 0.2 * k);
    shapePath(ctx, sh, 0, 0, W, H, rr); ctx.stroke(); ctx.restore();
  }
  const text = (it.params.caption || '').trim();
  if (g.band && text) {
    const dark = it.type === 'collage' && isDark(bg);
    caption(ctx, k, text, it.params.font || (size.spec && size.spec.font) || 'sans', g.band, g.band.color || (dark ? '#f2f2f2' : '#333333'));
  }
  ctx.restore();
  return g;
}
function isDark(hex) {
  const m = /^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i.exec(hex || '');
  return !!m && parseInt(m[1], 16) + parseInt(m[2], 16) + parseInt(m[3], 16) < 330;
}
