/*
 * Đọc ngày chụp (EXIF DateTimeOriginal) ngay trong trình duyệt, trước khi ảnh bị chuyển đổi / thu nhỏ (mất EXIF).
 * JPEG: đoạn APP1 "Exif". HEIC: tìm khối "Exif\0\0" trong phần đầu tệp. Trả về 'YYYY-MM-DD HH:MM:SS' hoặc null.
 */
const HEAD = 512 * 1024;

export async function readTakenAt(file) {
  try {
    const buf = new Uint8Array(await file.slice(0, HEAD).arrayBuffer());
    const tiff = findTiff(buf);
    return tiff < 0 ? null : parseTiff(buf, tiff);
  } catch (e) {
    return null;
  }
}

function findTiff(b) {
  // "Exif\0\0" rồi tới đầu TIFF ("II*\0" hoặc "MM\0*")
  for (let i = 0; i < b.length - 10; i++) {
    if (b[i] === 0x45 && b[i + 1] === 0x78 && b[i + 2] === 0x69 && b[i + 3] === 0x66 && b[i + 4] === 0 && b[i + 5] === 0) {
      const t = i + 6;
      if ((b[t] === 0x49 && b[t + 1] === 0x49 && b[t + 2] === 0x2a) || (b[t] === 0x4d && b[t + 1] === 0x4d && b[t + 3] === 0x2a)) return t;
    }
  }
  return -1;
}

function parseTiff(b, t) {
  const le = b[t] === 0x49;
  const u16 = (o) => (le ? b[o] | (b[o + 1] << 8) : (b[o] << 8) | b[o + 1]);
  const u32 = (o) => (le ? (b[o] | (b[o + 1] << 8) | (b[o + 2] << 16)) + b[o + 3] * 16777216 : b[o] * 16777216 + ((b[o + 1] << 16) | (b[o + 2] << 8) | b[o + 3]));
  const ifd = (off) => {
    const out = {};
    const p = t + off;
    if (p + 2 > b.length) return out;
    const n = u16(p);
    for (let i = 0; i < n; i++) {
      const e = p + 2 + i * 12;
      if (e + 12 > b.length) break;
      out[u16(e)] = { type: u16(e + 2), count: u32(e + 4), val: e + 8 };
    }
    return out;
  };
  const str = (ent) => {
    if (!ent || ent.type !== 2) return null;
    const start = ent.count > 4 ? t + u32(ent.val) : ent.val;
    if (start + ent.count > b.length) return null;
    let s = '';
    for (let i = 0; i < ent.count - 1; i++) s += String.fromCharCode(b[start + i]);
    return s;
  };
  const ifd0 = ifd(u32(t + 4));
  let date = null;
  if (ifd0[0x8769]) {
    const ex = ifd(u32(ifd0[0x8769].val));
    date = str(ex[0x9003]) || str(ex[0x9004]);
  }
  date = date || str(ifd0[0x0132]);
  const m = date && date.match(/^(\d{4}):(\d{2}):(\d{2}) (\d{2}):(\d{2}):(\d{2})/);
  return m ? `${m[1]}-${m[2]}-${m[3]} ${m[4]}:${m[5]}:${m[6]}` : null;
}
