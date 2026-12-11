/* Phát hiện khuôn mặt trong trình duyệt để cắt thông minh (SPEC 3.3) — MediaPipe Tasks Vision (WASM) tự host
   ở /assets/vendor/mediapipe/ (xem scripts/vendor-mediapipe.sh). Model chỉ tải khi cần; máy không chạy được
   hoặc thiếu model thì trả về [] (khung đặt giữa như v1). Kết quả: hộp [x, y, w, h] tỉ lệ 0…1. */
const BASE = '/assets/vendor/mediapipe';
let detectorP = null;

/* MediaPipe ghi thông tin kỹ thuật (vd "INFO: Created TensorFlow Lite XNNPACK delegate") ra console.error —
   không phải lỗi; lọc bỏ trong lúc gọi thư viện để không làm khách / test hiểu nhầm. */
export function quiet(fn) {
  const orig = console.error;
  console.error = (...a) => { if (!/^(INFO|I\d{4}|W\d{4})\b|XNNPACK/.test(String(a[0]))) orig.apply(console, a); };
  const done = () => { console.error = orig; };
  try {
    const r = fn();
    if (r && typeof r.then === 'function') return r.finally(done);
    done();
    return r;
  } catch (e) { done(); throw e; }
}

function detector() {
  if (!detectorP) {
    detectorP = import(BASE + '/vision_bundle.mjs').then((mp) => quiet(async () => {
      const fileset = await mp.FilesetResolver.forVisionTasks(BASE + '/wasm');
      return mp.FaceDetector.createFromOptions(fileset, {
        baseOptions: { modelAssetPath: BASE + '/blaze_face_short_range.tflite', delegate: 'CPU' },
        runningMode: 'IMAGE', minDetectionConfidence: 0.5,
      });
    })).catch(() => null);
  }
  return detectorP;
}

/** Bật sẵn (gọi khi khách bắt đầu chọn ảnh để model tải song song). */
export function warm() { detector(); }

/* Các ô vuông phủ ảnh (ảnh dài thì mặt nhỏ so với cả ảnh; model nhận ảnh vuông 128 px) */
function tiles(w, h) {
  const out = [[0, 0, w, h]];
  const s = Math.min(w, h), long = Math.max(w, h);
  if (long / s < 1.3) return out;
  const n = Math.ceil(long / s) + 1;
  for (let i = 0; i < n; i++) {
    const off = Math.round((long - s) * i / (n - 1));
    out.push(w >= h ? [off, 0, s, s] : [0, off, s, s]);
  }
  return out;
}
function iou(a, b) {
  const x0 = Math.max(a[0], b[0]), y0 = Math.max(a[1], b[1]), x1 = Math.min(a[0] + a[2], b[0] + b[2]), y1 = Math.min(a[1] + a[3], b[1] + b[3]);
  const i = Math.max(0, x1 - x0) * Math.max(0, y1 - y0);
  return i / (a[2] * a[3] + b[2] * b[3] - i);
}

/** @param {HTMLCanvasElement} src ảnh nhỏ (≤ 640 px)  @returns {Promise<number[][]>} */
export async function detectFaces(src) {
  const d = await detector();
  if (!d) return [];
  try {
    const w = src.width, h = src.height, found = [];
    for (const [tx, ty, tw, th] of tiles(w, h)) {
      let input = src;
      if (tw !== w || th !== h) {
        input = document.createElement('canvas');
        input.width = tw; input.height = th;
        input.getContext('2d').drawImage(src, tx, ty, tw, th, 0, 0, tw, th);
      }
      const r = quiet(() => d.detect(input));
      (r.detections || []).forEach((det) => {
        const b = det.boundingBox;
        const box = [(tx + Math.max(0, b.originX)) / w, (ty + Math.max(0, b.originY)) / h, b.width / w, b.height / h];
        if (!found.some((f) => iou(f, box) > 0.3)) found.push(box);
      });
      if (input !== src) input.width = input.height = 0;
    }
    return found.slice(0, 20).map((f) => {
      const x = Math.min(1, Math.max(0, f[0])), y = Math.min(1, Math.max(0, f[1]));
      return [x, y, Math.min(1 - x, f[2]), Math.min(1 - y, f[3])].map((v) => Math.round(v * 1e4) / 1e4);
    }).filter((f) => f[2] > 0.005 && f[3] > 0.005);
  } catch (e) {
    return [];
  }
}
