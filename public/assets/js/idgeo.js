/*
 * Hình học ảnh thẻ (SPEC 4) — khớp App\IdPhoto (PHP là nguồn chuẩn; ca mẫu chung tests/fixtures/geometry.json, khoá "id_photo").
 * Điểm trên ảnh gốc theo tỉ lệ 0…1. Phép đặt t = { cx, cy, s, a }: tâm khung (tỉ lệ), chiều cao khung / chiều cao ảnh,
 * góc nghiêng khung (độ). Mẫu p = { w, h (mm), head: [min, max] (tỉ lệ đầu / cao ảnh), top: [min, max] (mm) }.
 */
export const WARN_DPI = 150;
const r6 = (v) => Math.round(v * 1e6) / 1e6;
const r4 = (v) => Math.round(v * 1e4) / 1e4;

/** Điểm ảnh của ảnh ra ở 300 DPI (khớp Images::pxF). */
export const outPx = (p) => [Math.max(1, Math.round(p.w / 25.4 * 300)), Math.max(1, Math.round(p.h / 25.4 * 300))];

export function guides(p) {
  const top = (p.top[0] + p.top[1]) / 2, r = (p.head[0] + p.head[1]) / 2;
  return { top: r4(top), chin: r4(top + r * p.h), chin_min: r4(top + p.head[0] * p.h), chin_max: r4(top + p.head[1] * p.h), center: r4(p.w / 2) };
}

export function defaultTransform(imgW, imgH, p) {
  const s = Math.min(1, (imgW * p.h) / (imgH * p.w));
  const cy = Math.max(s / 2, Math.min(1 - s / 2, 0.45));
  return { cx: 0.5, cy: r6(cy), s: r6(s), a: 0 };
}

export function autoLayout(imgW, imgH, pts, p) {
  const P = (q) => [q[0] * imgW, q[1] * imgH];
  const [lx, ly] = P(pts.eyeL), [rx, ry] = P(pts.eyeR);
  const th = Math.atan2(ry - ly, rx - lx), c = Math.cos(th), sn = Math.sin(th);
  const rot = (q) => [q[0] * c + q[1] * sn, -q[0] * sn + q[1] * c];
  const crown = rot(P(pts.crown)), chin = rot(P(pts.chin)), mid = rot([(lx + rx) / 2, (ly + ry) / 2]);
  const len = Math.max(1e-6, chin[1] - crown[1]);
  const r = (p.head[0] + p.head[1]) / 2, top = (p.top[0] + p.top[1]) / 2;
  const H = len / r;
  const cyR = crown[1] - top / p.h * H + H / 2, cxR = mid[0];
  const x = cxR * c - cyR * sn, y = cxR * sn + cyR * c;
  return { cx: r6(x / imgW), cy: r6(y / imgH), s: r6(H / imgH), a: r4(th * 180 / Math.PI) };
}

export function toOutput(t, imgW, imgH, p, q) {
  const th = t.a * Math.PI / 180, c = Math.cos(th), sn = Math.sin(th);
  const H = t.s * imgH, W = H * p.w / p.h;
  const dx = q[0] * imgW - t.cx * imgW, dy = q[1] * imgH - t.cy * imgH;
  const u = dx * c + dy * sn, v = -dx * sn + dy * c;
  return [(u / W + 0.5) * p.w, (v / H + 0.5) * p.h];
}

/** Điểm (mm trên ảnh ra) → điểm ảnh gốc (tỉ lệ). Dùng để vẽ ảnh ra và kéo/zoom trong công cụ. */
export function fromOutput(t, imgW, imgH, p, mm) {
  const th = t.a * Math.PI / 180, c = Math.cos(th), sn = Math.sin(th);
  const H = t.s * imgH, W = H * p.w / p.h;
  const u = (mm[0] / p.w - 0.5) * W, v = (mm[1] / p.h - 0.5) * H;
  return [(t.cx * imgW + u * c - v * sn) / imgW, (t.cy * imgH + u * sn + v * c) / imgH];
}

export const dpi = (t, imgH, p) => t.s * imgH / (p.h / 25.4);

export function measure(t, imgW, imgH, pts, p) {
  const crown = toOutput(t, imgW, imgH, p, pts.crown), chin = toOutput(t, imgW, imgH, p, pts.chin);
  const l = toOutput(t, imgW, imgH, p, pts.eyeL), r = toOutput(t, imgW, imgH, p, pts.eyeR);
  return { head: r4((chin[1] - crown[1]) / p.h), top: r4(crown[1]), offset: r4((l[0] + r[0]) / 2 - p.w / 2) };
}

export function geometryChecks(t, imgW, imgH, pts, p) {
  const out = [];
  if (dpi(t, imgH, p) < WARN_DPI) out.push('low_res');
  if (pts) {
    const m = measure(t, imgW, imgH, pts, p);
    if (m.head < p.head[0] - 0.01 || m.head > p.head[1] + 0.01) out.push('head_size');
    if (m.top < p.top[0] - 0.5 || m.top > p.top[1] + 0.5) out.push('head_position');
  }
  return out;
}
