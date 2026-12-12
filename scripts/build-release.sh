#!/usr/bin/env bash
# Tạo gói phát hành sạch để tải lên hosting: dist/anh-trong-ngay-<VERSION>.zip
# Không gồm test, e2e, node_modules, công cụ dev, config.php, storage/ (chỉ giữ storage/.htaccess).
# Có vendor/ (nếu có gói Composer chạy thật) để hosting không phải chạy composer.
# Bản đầy đủ (build asset bằng esbuild, kiểm gói) làm ở giai đoạn 12 — xem docs/PROGRESS.md.
set -euo pipefail
cd "$(dirname "$0")/.."

VERSION="$(tr -d '[:space:]' < VERSION)"
OUT="dist/anh-trong-ngay-${VERSION}.zip"
STAGE="$(mktemp -d)/anh-trong-ngay"
mkdir -p "$STAGE" dist

# vendor/ chỉ gồm gói dùng khi chạy thật (bỏ phụ thuộc dev như PHPStan). Cần composer.lock.
if [ -f composer.lock ]; then
  VENDOR_DIR="$(mktemp -d)"
  COMPOSER_VENDOR_DIR="$VENDOR_DIR/vendor" composer install --no-dev --no-interaction --no-progress --optimize-autoloader
fi

# MediaPipe tự host (cắt thông minh SPEC 3.3, ảnh thẻ SPEC 4): chép từ npm + tải model. REQUIRE_FACE_MODEL=1 (CI) thì thiếu model là lỗi.
if command -v npm >/dev/null; then
  npm ci --omit=dev --no-fund --no-audit
  bash scripts/vendor-mediapipe.sh
fi
if [ "${REQUIRE_FACE_MODEL:-0}" = "1" ]; then
  for m in blaze_face_short_range.tflite face_landmarker.task selfie_segmenter.tflite; do
    if [ ! -s "public/assets/vendor/mediapipe/$m" ]; then
      echo "Thiếu model $m — gói phát hành phải có cắt thông minh và ảnh thẻ tự động" >&2; exit 1
    fi
  done
fi

INCLUDE=(public src views database cron resources config.example.php README.md VERSION CHANGELOG.md)
for p in "${INCLUDE[@]}"; do
  if [ -e "$p" ]; then cp -R "$p" "$STAGE/"; fi
done
if [ -n "${VENDOR_DIR:-}" ] && [ -d "$VENDOR_DIR/vendor" ]; then cp -R "$VENDOR_DIR/vendor" "$STAGE/"; rm -rf "$VENDOR_DIR"; fi
mkdir -p "$STAGE/storage" && cp storage/.htaccess "$STAGE/storage/"
mkdir -p "$STAGE/docs"
for d in docs/RUNBOOK.md docs/HANDOFF.md docs/ADMIN-GUIDE.md docs/AGENT.md docs/AGENT-TEST.md; do
  if [ -f "$d" ]; then cp "$d" "$STAGE/docs/"; fi
done

# Không bao giờ đóng gói bí mật hoặc file dev
find "$STAGE" \( -name 'config.php' -o -name 'config.test.php' -o -name '*.log' -o -name '.DS_Store' -o -name 'app-path.php' \) -delete

(cd "$(dirname "$STAGE")" && rm -f "$OLDPWD/$OUT" && zip -qr "$OLDPWD/$OUT" anh-trong-ngay)
rm -rf "$(dirname "$STAGE")"
echo "Đã tạo $OUT ($(du -h "$OUT" | cut -f1))"
