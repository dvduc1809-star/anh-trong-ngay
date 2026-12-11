#!/usr/bin/env bash
# Tự host MediaPipe Tasks Vision (Apache-2.0) và model BlazeFace short range cho cắt thông minh (SPEC 3.3).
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
if [ ! -s "$DEST/blaze_face_short_range.tflite" ]; then
  if curl -fsSL --retry 3 -o "$DEST/blaze_face_short_range.tflite.tmp" "$MODEL_URL"; then
    mv "$DEST/blaze_face_short_range.tflite.tmp" "$DEST/blaze_face_short_range.tflite"
  else
    rm -f "$DEST/blaze_face_short_range.tflite.tmp"
    echo "Không tải được model khuôn mặt (mạng chặn) — cắt thông minh sẽ tắt cho tới khi có model." >&2
  fi
fi
echo "MediaPipe $(cat "$DEST/VERSION") → $DEST ($(du -sh "$DEST" | cut -f1))"
