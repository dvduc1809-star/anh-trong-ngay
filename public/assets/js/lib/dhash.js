/* "Dấu vân tay" ảnh để phát hiện ảnh trùng ngay trong trình duyệt.
   - difference hash 64 bit: ảnh thu về 9×8 điểm xám; mỗi bit = điểm bên trái sáng hơn điểm bên phải;
   - kèm màu trung bình và tỉ lệ khung hình, để hai ảnh cùng bố cục nhưng khác màu / khác khổ không bị coi là trùng.
   Hai ảnh trùng khi: lệch ≤ 5 bit, màu trung bình lệch ≤ 24 mỗi kênh, tỉ lệ khung lệch ≤ 3 %. */

export const DUP_BITS = 5;
const COLOR_TOL = 24, RATIO_TOL = 0.03;

/** @param source ảnh / canvas đã vẽ được  @returns {bits, rgb, ratio} */
export function dhash(source) {
  const c = document.createElement('canvas');
  c.width = 9; c.height = 8;
  const ctx = c.getContext('2d', { willReadFrequently: true });
  ctx.drawImage(source, 0, 0, 9, 8);
  const w = source.naturalWidth || source.width, h = source.naturalHeight || source.height;
  return fingerprint(ctx.getImageData(0, 0, 9, 8).data, w / h);
}

/** Phần tính toán (thuần, có test). */
export function fingerprint(d, ratio) {
  const rgb = [0, 0, 0];
  for (let i = 0; i < d.length; i += 4) { rgb[0] += d[i]; rgb[1] += d[i + 1]; rgb[2] += d[i + 2]; }
  const n = d.length / 4 || 1;
  return { bits: dhashFromPixels(d), rgb: rgb.map((v) => Math.round(v / n)), ratio };
}

/** Có phải cùng một ảnh không. */
export function isDuplicate(a, b) {
  if (!a || !b) return false;
  if (Math.abs(a.ratio / b.ratio - 1) > RATIO_TOL) return false;
  if (a.rgb.some((v, i) => Math.abs(v - b.rgb[i]) > COLOR_TOL)) return false;
  return distance(a.bits, b.bits) <= DUP_BITS;
}

/** @param d dữ liệu RGBA 9×8  @returns chuỗi 64 ký tự '0'/'1' */
export function dhashFromPixels(d) {
  let bits = '';
  for (let y = 0; y < 8; y++) {
    for (let x = 0; x < 8; x++) {
      const i = (y * 9 + x) * 4, j = i + 4;
      const a = d[i] * 299 + d[i + 1] * 587 + d[i + 2] * 114, b = d[j] * 299 + d[j + 1] * 587 + d[j + 2] * 114;
      bits += a > b ? '1' : '0';
    }
  }
  return bits;
}

export function distance(a, b) {
  if (!a || !b || a.length !== b.length) return 64;
  let n = 0;
  for (let i = 0; i < a.length; i++) if (a[i] !== b[i]) n++;
  return n;
}

/** Ngày chụp đọc thô từ đầu file (JPEG/HEIC đều chứa chuỗi EXIF "YYYY:MM:DD HH:MM:SS"). Máy chủ kiểm lại định dạng. */
export function findExifDate(bytes) {
  const n = Math.min(bytes.length, 262144);
  for (let i = 0; i + 19 <= n; i++) {
    if (bytes[i + 4] !== 58 || bytes[i + 7] !== 58 || bytes[i + 10] !== 32 || bytes[i + 13] !== 58 || bytes[i + 16] !== 58) continue;
    let ok = true, s = '';
    for (let k = 0; k < 19; k++) {
      const c = bytes[i + k];
      if ([4, 7, 10, 13, 16].indexOf(k) === -1 && (c < 48 || c > 57)) { ok = false; break; }
      s += String.fromCharCode(c);
    }
    if (ok && s.slice(0, 4) >= '1990' && s.slice(0, 4) !== '0000') return s;
  }
  return '';
}
