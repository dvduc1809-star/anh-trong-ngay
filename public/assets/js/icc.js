/* Đọc hồ sơ màu ICC nhúng trong ảnh (JPEG APP2, PNG iCCP, WebP ICCP) — SPEC 9.
   Ảnh có hồ sơ khác sRGB (vd Display P3 của iPhone) luôn được mã hoá lại qua canvas: trình duyệt tự đổi màu về sRGB,
   nên bản in không bị nhạt / lệch màu kể cả khi máy chủ không có Imagick. Khớp App\Color::describe / isSrgb. */

const ascii = (b, s, n) => String.fromCharCode.apply(null, Array.from(b.subarray(s, s + n)));
const u32 = (b, i) => ((b[i] << 24) >>> 0) + (b[i + 1] << 16) + (b[i + 2] << 8) + b[i + 3];

/** Tên + không gian màu từ dữ liệu ICC. */
export function describe(icc) {
  const space = icc.length >= 20 ? ascii(icc, 16, 4).trim() : '';
  let name = '';
  if (icc.length >= 132) {
    const n = u32(icc, 128);
    for (let t = 0; t < Math.min(n, 100); t++) {
      const e = 132 + 12 * t;
      if (ascii(icc, e, 4) !== 'desc') continue;
      const off = u32(icc, e + 4), body = icc.subarray(off, off + u32(icc, e + 8));
      const type = ascii(body, 0, 4);
      if (type === 'desc') name = ascii(body, 12, u32(body, 8)).replace(/\0+$/, '');
      else if (type === 'mluc' && u32(body, 8) > 0) {
        const len = u32(body, 20), so = u32(body, 24);
        for (let i = so; i + 1 < so + len; i += 2) name += String.fromCharCode((body[i] << 8) | body[i + 1]);
      }
      break;
    }
  }
  return { name: name.replace(/[^\x20-\x7E]/g, '').trim(), space };
}

/** Hồ sơ màu của ảnh (đọc phần đầu file), null nếu không có. */
export function readProfile(b) {
  if (b[0] === 0xff && b[1] === 0xd8) {
    const parts = [];
    let i = 2;
    while (i + 4 <= b.length && b[i] === 0xff) {
      const m = b[i + 1];
      if (m === 0xd8 || (m >= 0xd0 && m <= 0xd7) || m === 0x01) { i += 2; continue; }
      if (m === 0xda || m === 0xd9) break;
      const len = (b[i + 2] << 8) | b[i + 3];
      if (len < 2) break;
      if (m === 0xe2 && ascii(b, i + 4, 12) === 'ICC_PROFILE\0') parts[b[i + 16]] = b.subarray(i + 18, i + 2 + len);
      i += 2 + len;
    }
    const got = parts.filter(Boolean);
    if (!got.length) return null;
    const all = new Uint8Array(got.reduce((a, p) => a + p.length, 0));
    let o = 0;
    got.forEach((p) => { all.set(p, o); o += p.length; });
    return describe(all);
  }
  if (b[0] === 0x89 && ascii(b, 1, 3) === 'PNG') {
    let i = 8;
    while (i + 8 <= b.length) {
      const len = u32(b, i), type = ascii(b, i + 4, 4);
      if (type === 'iCCP') { // dữ liệu nén zlib: dùng tên hồ sơ trong khối
        let z = i + 8;
        while (z < i + 8 + len && b[z] !== 0) z++;
        return { name: ascii(b, i + 8, z - i - 8), space: 'RGB' };
      }
      if (type === 'IDAT') return null;
      i += 12 + len;
    }
    return null;
  }
  if (ascii(b, 0, 4) === 'RIFF' && ascii(b, 8, 4) === 'WEBP') {
    let i = 12;
    while (i + 8 <= b.length) {
      const type = ascii(b, i, 4), len = b[i + 4] | (b[i + 5] << 8) | (b[i + 6] << 16) | (b[i + 7] << 24);
      if (type === 'ICCP') return describe(b.subarray(i + 8, i + 8 + len));
      i += 8 + len + (len & 1);
    }
  }
  return null;
}

/** Không có hồ sơ = sRGB (chuẩn web). */
export function isSrgb(info) {
  if (!info) return true;
  if (info.space && info.space !== 'RGB') return false;
  return /srgb|61966/i.test(info.name);
}

/** Đọc phần đầu file (tối đa 512 KB) để kiểm hồ sơ màu. */
export function profileOfFile(file) {
  return file.slice(0, 512 * 1024).arrayBuffer().then((buf) => readProfile(new Uint8Array(buf)), () => null);
}
