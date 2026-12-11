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
