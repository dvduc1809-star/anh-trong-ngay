/* Hash cảm nhận (dHash 64 bit) để cảnh báo ảnh trùng ngay trong trình duyệt. */

/** Tính dHash từ ảnh/canvas nguồn: thu về 9×8 xám, so sánh từng cặp điểm liền kề. Trả về chuỗi 16 ký tự hex. */
export function dhash(source) {
  const c = document.createElement('canvas');
  c.width = 9; c.height = 8;
  const ctx = c.getContext('2d', { willReadFrequently: true });
  ctx.drawImage(source, 0, 0, 9, 8);
  const d = ctx.getImageData(0, 0, 9, 8).data;
  let hex = '', nib = 0, n = 0;
  for (let y = 0; y < 8; y++) {
    for (let x = 0; x < 8; x++) {
      const i = (y * 9 + x) * 4, j = i + 4;
      const a = d[i] * 0.299 + d[i + 1] * 0.587 + d[i + 2] * 0.114;
      const b = d[j] * 0.299 + d[j + 1] * 0.587 + d[j + 2] * 0.114;
      nib = (nib << 1) | (a > b ? 1 : 0);
      if (++n === 4) { hex += nib.toString(16); nib = 0; n = 0; }
    }
  }
  c.width = c.height = 0;
  return hex;
}

/** Số bit khác nhau giữa hai hash. */
export function hamming(a, b) {
  let n = 0;
  for (let i = 0; i < a.length; i++) {
    let x = parseInt(a[i], 16) ^ parseInt(b[i], 16);
    while (x) { n += x & 1; x >>= 1; }
  }
  return n;
}

/**
 * Dấu vân ảnh để so trùng: dHash + tỉ lệ khung + màu trung bình.
 * Ảnh phẳng (ít chi tiết) có dHash gần giống nhau, nên phải khớp cả tỉ lệ và màu mới coi là trùng.
 */
export function signature(source, w, h) {
  const c = document.createElement('canvas');
  c.width = 8; c.height = 8;
  const ctx = c.getContext('2d', { willReadFrequently: true });
  ctx.drawImage(source, 0, 0, 8, 8);
  const d = ctx.getImageData(0, 0, 8, 8).data;
  const avg = [0, 0, 0];
  for (let i = 0; i < d.length; i += 4) { avg[0] += d[i]; avg[1] += d[i + 1]; avg[2] += d[i + 2]; }
  c.width = c.height = 0;
  return { hash: dhash(source), ratio: w / h, color: avg.map((v) => v / 64) };
}

/** Hai dấu vân có phải cùng một ảnh không. */
export function sameImage(a, b, bits = 5) {
  if (!a || !b) return false;
  const dc = Math.hypot(a.color[0] - b.color[0], a.color[1] - b.color[1], a.color[2] - b.color[2]);
  return Math.abs(a.ratio / b.ratio - 1) < 0.02 && dc < 12 && hamming(a.hash, b.hash) <= bits;
}
