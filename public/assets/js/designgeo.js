/*
 * Hình học polaroid / collage / sticker (giai đoạn 7) — khớp App\Design (PHP).
 * Ca mẫu chung: tests/fixtures/geometry.json khoá "design" (sinh bằng scripts/gen-fixtures.php).
 * Đơn vị mm, gốc trên trái; khung cắt ảnh theo % ảnh (như dòng in thường, geometry.js).
 */
import { lineGeometry, adaptCropTo } from './geometry.js';

const r4 = (v) => Math.round(v * 1e4) / 1e4;

/** Chiều cao dải chú thích collage (mm) khi có chú thích. */
export const collageBand = (W, H) => r4(Math.max(7, 0.08 * Math.min(W, H)));

/** Ô ảnh của collage (mm): khoảng cách giữa hai ô và tới mép đều bằng gap; bố cục chiếm phần trên, trừ dải chú thích. */
export function cellRects(cells, W, H, gap, band = 0) {
  const Ha = H - band;
  return cells.map(([x, y, w, h]) => {
    const x0 = x / 100 * W, y0 = y / 100 * Ha, x1 = (x + w) / 100 * W, y1 = (y + h) / 100 * Ha;
    const l = x <= 0.01 ? gap : gap / 2, t = y <= 0.01 ? gap : gap / 2;
    const r = x + w >= 99.99 ? gap : gap / 2, b = y + h >= 99.99 ? gap : gap / 2;
    return [r4(x0 + l), r4(y0 + t), r4(Math.max(1, x1 - x0 - l - r)), r4(Math.max(1, y1 - y0 - t - b))];
  });
}

/** Khổ theo hướng: polaroid luôn như kiểu đã định; collage / sticker dọc, hoặc ngang nếu chọn. */
export function paper(type, w, h, params) {
  if (type === 'polaroid') return [w, h];
  const s = Math.min(w, h), l = Math.max(w, h);
  return params && params.land ? [l, s] : [s, l];
}

/** Bán kính bo góc sticker "bo góc" (mm). */
export const roundRadius = (w, h, k = 0.12) => r4(k * Math.min(w, h));

/** Khung cắt cho khung fw×fh mm: khung đã có nếu hợp lệ, không thì mặc định (cắt thông minh theo khuôn mặt nếu bật). */
export function frame(iw, ih, faces, fw, fh, crop, smart, warnDpi = 150) {
  const g = lineGeometry(iw, ih, faces || [], fw, fh, { rotate: 0, landscape: fw > fh }, 'fill', crop, smart, warnDpi);
  return { crop: g.crop, dpi: g.dpi, low: g.low };
}

/** Giữ tâm khung cũ khi khung đổi tỉ lệ (đổi khổ / hướng / khoảng cách). */
export const adaptFrame = (crop, iw, ih, fw, fh) => adaptCropTo(crop, iw, ih, fw, fh);

/** Phóng / thu khung cắt quanh một điểm (tỉ lệ 0…1 trong khung), giữ tỉ lệ, không ra ngoài ảnh. f > 1 = phóng to ảnh. */
export function zoomCrop(c, f, iw, ih, at = [0.5, 0.5]) {
  const ratio = (c.w * iw) / (c.h * ih);
  let w = c.w / f, h = (w * iw) / (ratio * ih);
  if (w > 100) { w = 100; h = (w * iw) / (ratio * ih); }
  if (h > 100) { h = 100; w = (h * ih * ratio) / iw; }
  if (w < 3 || h < 3) return c;
  const px = c.x + c.w * at[0], py = c.y + c.h * at[1];
  return clampCrop({ x: px - w * at[0], y: py - h * at[1], w, h });
}

/** Dời khung cắt theo % ảnh, giữ trong ảnh. */
export const panCrop = (c, dx, dy) => clampCrop({ x: c.x + dx, y: c.y + dy, w: c.w, h: c.h });

function clampCrop(c) {
  return { x: Math.min(Math.max(c.x, 0), 100 - c.w), y: Math.min(Math.max(c.y, 0), 100 - c.h), w: c.w, h: c.h };
}
