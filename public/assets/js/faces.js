/* Phát hiện khuôn mặt trong trình duyệt để cắt thông minh (SPEC 3.3) — MediaPipe Tasks Vision (WASM) tự host
   ở /assets/vendor/mediapipe/ (xem scripts/vendor-mediapipe.sh). Model chỉ tải khi cần; máy không chạy được
   hoặc thiếu model thì trả về [] (khung đặt giữa như v1). Kết quả: hộp [x, y, w, h] tỉ lệ 0…1. */
const BASE = '/assets/vendor/mediapipe';
let detectorP = null;

function detector() {
  if (!detectorP) {
    detectorP = import(BASE + '/vision_bundle.mjs').then(async (mp) => {
      const fileset = await mp.FilesetResolver.forVisionTasks(BASE + '/wasm');
      return mp.FaceDetector.createFromOptions(fileset, {
        baseOptions: { modelAssetPath: BASE + '/blaze_face_short_range.tflite', delegate: 'CPU' },
        runningMode: 'IMAGE', minDetectionConfidence: 0.5,
      });
    }).catch(() => null);
  }
  return detectorP;
}

/** Bật sẵn (gọi khi khách bắt đầu chọn ảnh để model tải song song). */
export function warm() { detector(); }

/** @param {HTMLCanvasElement|HTMLImageElement} src  @returns {Promise<number[][]>} */
export async function detectFaces(src) {
  const d = await detector();
  if (!d) return [];
  try {
    const w = src.width || src.naturalWidth, h = src.height || src.naturalHeight;
    const r = d.detect(src);
    return (r.detections || []).slice(0, 20).map((det) => {
      const b = det.boundingBox;
      const x = Math.max(0, b.originX / w), y = Math.max(0, b.originY / h);
      return [x, y, Math.min(1 - x, b.width / w), Math.min(1 - y, b.height / h)].map((v) => Math.round(v * 1e4) / 1e4);
    }).filter((f) => f[2] > 0.005 && f[3] > 0.005);
  } catch (e) {
    return [];
  }
}
