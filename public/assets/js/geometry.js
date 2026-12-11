/*
 * Hình học ảnh — PHẢI khớp với App\Images (PHP là nguồn chuẩn).
 * Test đối chiếu chung bộ ca mẫu: tests/fixtures/geometry.json (PHP: tests/Unit/GeometryTest.php, JS: e2e/unit.spec.js).
 * Khung cắt tính theo % kích thước ảnh: {x, y, w, h}.
 */

/** Khổ giấy xoay theo chiều ảnh: ảnh ngang in trên giấy nằm ngang. */
export function orient(iw, ih, pw, ph) {
  const a = Math.min(pw, ph), b = Math.max(pw, ph);
  return iw > ih ? [b, a] : [a, b];
}

/** Khung mặc định phủ kín giấy, đặt giữa ảnh. */
export function defaultCrop(iw, ih, pw, ph) {
  const p = orient(iw, ih, pw, ph), pr = p[0] / p[1], ir = iw / ih;
  if (ir > pr) { const w = pr / ir * 100; return { x: (100 - w) / 2, y: 0, w, h: 100 }; }
  const h = ir / pr * 100;
  return { x: 0, y: (100 - h) / 2, w: 100, h };
}

/** Giữ tâm khung khi đổi khổ giấy. */
export function adaptCrop(c, iw, ih, pw, ph) {
  if (!c) return null;
  const p = orient(iw, ih, pw, ph), ratio = p[0] / p[1];
  const cx = (c.x + c.w / 2) / 100 * iw, cy = (c.y + c.h / 2) / 100 * ih;
  let wpx = c.w / 100 * iw, hpx = wpx / ratio;
  if (hpx > ih) { hpx = ih; wpx = hpx * ratio; }
  if (wpx > iw) { wpx = iw; hpx = wpx / ratio; }
  const x = Math.min(Math.max(cx - wpx / 2, 0), iw - wpx), y = Math.min(Math.max(cy - hpx / 2, 0), ih - hpx);
  return { x: x / iw * 100, y: y / ih * 100, w: wpx / iw * 100, h: hpx / ih * 100 };
}

/** DPI thực tế khi in khung cắt lên khổ giấy. */
export function dpiOf(iw, ih, crop, pw, ph) {
  const o = orient(iw, ih, pw, ph);
  return Math.min((iw * crop.w / 100) / (o[0] / 25.4), (ih * crop.h / 100) / (o[1] / 25.4));
}

/** Ảnh có bị mờ khi in không (dưới ngưỡng, mặc định 150 DPI). */
export function isLowRes(iw, ih, crop, pw, ph, warnDpi = 150) {
  return dpiOf(iw, ih, crop, pw, ph) < warnDpi;
}

/* ---------- Giai đoạn 4: chỉnh ảnh từng dòng (khớp App\Images::lineGeometry, smartCrop…) ---------- */
export const ROTATIONS = [0, 90, 180, 270];
export const FILTERS = ['none', 'bw', 'sepia'];
export const BORDERS = [0, 3, 5];

/** Kích thước ảnh sau khi xoay theo chiều kim đồng hồ. */
export function rotatedDims(iw, ih, rotate) {
  return rotate % 180 === 0 ? [iw, ih] : [ih, iw];
}

/** Giấy theo hướng: landscape null = theo chiều ảnh đã xoay. */
export function linePaper(rw, rh, w, h, landscape) {
  const s = Math.min(w, h), l = Math.max(w, h);
  const land = landscape == null ? rw > rh : landscape;
  return land ? [l, s] : [s, l];
}

/** Khung phủ kín giấy pw×ph (đã theo hướng), đặt giữa. */
export function cropIn(rw, rh, pw, ph) {
  const pr = pw / ph, ir = rw / rh;
  if (ir > pr) { const w = pr / ir * 100; return { x: (100 - w) / 2, y: 0, w, h: 100 }; }
  const h = ir / pr * 100;
  return { x: 0, y: (100 - h) / 2, w: 100, h };
}

/** Cắt thông minh: giữ trọn khuôn mặt (hộp [x,y,w,h] tỉ lệ 0…1 trên ảnh đã xoay). */
export function smartCrop(rw, rh, pw, ph, faces) {
  const c = cropIn(rw, rh, pw, ph);
  if (!faces || !faces.length) return c;
  let x0 = 100, y0 = 100, x1 = 0, y1 = 0;
  for (const [fx, fy, fw, fh] of faces) {
    x0 = Math.min(x0, (fx - 0.15 * fw) * 100);
    x1 = Math.max(x1, (fx + 1.15 * fw) * 100);
    y0 = Math.min(y0, (fy - 0.45 * fh) * 100);
    y1 = Math.max(y1, (fy + 1.10 * fh) * 100);
  }
  x0 = Math.max(0, x0); y0 = Math.max(0, y0); x1 = Math.min(100, x1); y1 = Math.min(100, y1);
  const clamp = (v, lo, hi) => Math.max(lo, Math.min(hi, v));
  if (c.w < 100) {
    let x = (x0 + x1) / 2 - c.w / 2;
    if (x1 - x0 <= c.w) x = clamp(x, x1 - c.w, x0);
    c.x = clamp(x, 0, 100 - c.w);
  }
  if (c.h < 100) {
    let y = (y0 + y1) / 2 - 0.45 * c.h;
    if (y1 - y0 <= c.h) y = clamp(y, y1 - c.h, y0);
    c.y = clamp(y, 0, 100 - c.h);
  }
  return c;
}

/** Hộp khuôn mặt trên ảnh đã lưu → trên ảnh đã xoay. */
export function rotateFaces(faces, rotate) {
  return (faces || []).map((f) => {
    if (rotate === 90) return [1 - (f[1] + f[3]), f[0], f[3], f[2]];
    if (rotate === 180) return [1 - (f[0] + f[2]), 1 - (f[1] + f[3]), f[2], f[3]];
    if (rotate === 270) return [f[1], 1 - (f[0] + f[2]), f[3], f[2]];
    return f.slice();
  });
}

function checkCrop(c, rw, rh, pw, ph) {
  if (!c) return null;
  for (const k of ['x', 'y', 'w', 'h']) if (typeof c[k] !== 'number' || !isFinite(c[k])) return null;
  if (c.w < 5 || c.h < 5 || c.x < -0.01 || c.y < -0.01 || c.x + c.w > 100.01 || c.y + c.h > 100.01) return null;
  if (Math.abs((c.w * rw) / (c.h * rh) / (pw / ph) - 1) > 0.02) return null;
  return { x: Math.max(0, c.x), y: Math.max(0, c.y), w: Math.min(100, c.w), h: Math.min(100, c.h) };
}

/** Hình học đầy đủ một dòng: ảnh đã xoay, giấy, khung cắt, DPI, cảnh báo ảnh nhỏ. */
export function lineGeometry(iw, ih, faces, w, h, params, fit, crop, smart, warnDpi = 150) {
  const rot = ROTATIONS.includes(params.rotate) ? params.rotate : 0;
  const [rw, rh] = rotatedDims(iw, ih, rot);
  const [pw, ph] = linePaper(rw, rh, w, h, params.landscape == null ? null : !!params.landscape);
  let c, dpi;
  if (fit === 'fit') {
    c = { x: 0, y: 0, w: 100, h: 100 };
    dpi = 25.4 / Math.min(pw / rw, ph / rh);
  } else {
    const def = smart ? smartCrop(rw, rh, pw, ph, rotateFaces(faces, rot)) : cropIn(rw, rh, pw, ph);
    c = checkCrop(crop, rw, rh, pw, ph) || def;
    dpi = Math.min(rw * c.w / 100 / (pw / 25.4), rh * c.h / 100 / (ph / 25.4));
  }
  return { rw, rh, pw, ph, crop: c, dpi, low: dpi < warnDpi };
}

/** Giữ tâm khung khi đổi khổ / hướng giấy (ảnh đã xoay rw×rh, giấy mới pw×ph đã theo hướng). */
export function adaptCropTo(c, rw, rh, pw, ph) {
  if (!c) return null;
  const ratio = pw / ph;
  const cx = (c.x + c.w / 2) / 100 * rw, cy = (c.y + c.h / 2) / 100 * rh;
  let wpx = c.w / 100 * rw, hpx = wpx / ratio;
  if (hpx > rh) { hpx = rh; wpx = hpx * ratio; }
  if (wpx > rw) { wpx = rw; hpx = wpx / ratio; }
  const x = Math.min(Math.max(cx - wpx / 2, 0), rw - wpx), y = Math.min(Math.max(cy - hpx / 2, 0), rh - hpx);
  return { x: x / rw * 100, y: y / rh * 100, w: wpx / rw * 100, h: hpx / rh * 100 };
}
