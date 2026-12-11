#!/usr/bin/env bash
# Tự host MediaPipe Tasks Vision (Apache-2.0) và các model: BlazeFace short range (cắt thông minh, SPEC 3.3),
# Face Landmarker + Selfie Segmenter (ảnh thẻ, SPEC 4).
# Chép từ node_modules (npm ci) vào public/assets/vendor/mediapipe/ và tải model (URL có số phiên bản, không đổi).
# Không commit các file này vào git (nặng ~15 MB); CI và scripts/build-release.sh tự chạy script này.
# Thiếu mạng / thiếu model thì web vẫn chạy: cắt thông minh tự tắt, khung cắt đặt giữa (Kiểm tra hệ thống báo).
set -euo pipefail
cd "$(dirname "$0")/.."
SRC=node_modules/@mediapipe/tasks-vision
DEST=public/assets/vendor/mediapipe
MODEL_URL=https://storage.googleapis.com/mediapipe-models/face_detector/blaze_face_short_range/float16/1/blaze_face_short_range.tflite
if [ ! -f "$SRC/vision_bundle.mjs" ]; then
  echo "Chưa có $SRC — chạy: npm ci" >&2; exit 1
fi
mkdir -p "$DEST/wasm"
cp "$SRC/vision_bundle.mjs" "$DEST/"
sed -i '/^\/\/# sourceMappingURL=/d' "$DEST/vision_bundle.mjs"
cp "$SRC/wasm/vision_wasm_internal.js" "$SRC/wasm/vision_wasm_internal.wasm" "$DEST/wasm/"
cp "$SRC/LICENSE" "$DEST/LICENSE"
node -p "require('./$SRC/package.json').version" > "$DEST/VERSION"
# Model (Apache-2.0, Google MediaPipe) — URL có số phiên bản nên nội dung không đổi:
#  - blaze_face_short_range: phát hiện khuôn mặt cho cắt thông minh (giai đoạn 4)
#  - face_landmarker: điểm mốc khuôn mặt cho ảnh thẻ (giai đoạn 6, SPEC 4 bước 2)
#  - selfie_segmenter: tách người khỏi nền cho ảnh thẻ (SPEC 4 bước 3)
fetch() { # $1 tên file, $2 URL, $3 dùng để làm gì
  if [ -s "$DEST/$1" ]; then return 0; fi
  if curl -fsSL --retry 3 -o "$DEST/$1.tmp" "$2"; then
    mv "$DEST/$1.tmp" "$DEST/$1"
  else
    rm -f "$DEST/$1.tmp"
    echo "Không tải được $1 (mạng chặn) — $3 sẽ tắt cho tới khi có model." >&2
  fi
}
fetch blaze_face_short_range.tflite "$MODEL_URL" "cắt thông minh"
fetch face_landmarker.task https://storage.googleapis.com/mediapipe-models/face_landmarker/face_landmarker/float16/1/face_landmarker.task "ảnh thẻ tự động (chỉ còn chỉnh tay)"
fetch selfie_segmenter.tflite https://storage.googleapis.com/mediapipe-models/image_segmenter/selfie_segmenter/float16/1/selfie_segmenter.tflite "tách nền ảnh thẻ"
if [ "${REQUIRE_ID_MODELS:-0}" = "1" ] && { [ ! -s "$DEST/face_landmarker.task" ] || [ ! -s "$DEST/selfie_segmenter.tflite" ]; }; then
  echo "Thiếu model ảnh thẻ (REQUIRE_ID_MODELS=1)." >&2; exit 1
fi
echo "MediaPipe $(cat "$DEST/VERSION") → $DEST ($(du -sh "$DEST" | cut -f1))"
