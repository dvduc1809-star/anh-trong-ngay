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

INCLUDE=(public src views database cron config.example.php README.md VERSION CHANGELOG.md)
for p in "${INCLUDE[@]}"; do
  if [ -e "$p" ]; then cp -R "$p" "$STAGE/"; fi
done
if [ -n "${VENDOR_DIR:-}" ] && [ -d "$VENDOR_DIR/vendor" ]; then cp -R "$VENDOR_DIR/vendor" "$STAGE/"; rm -rf "$VENDOR_DIR"; fi
mkdir -p "$STAGE/storage" && cp storage/.htaccess "$STAGE/storage/"
mkdir -p "$STAGE/docs"
for d in docs/RUNBOOK.md docs/HANDOFF.md docs/ADMIN-GUIDE.md; do
  if [ -f "$d" ]; then cp "$d" "$STAGE/docs/"; fi
done

# Không bao giờ đóng gói bí mật hoặc file dev
rm -f "$STAGE/public/assets/js/package.json"   # chỉ để Node chạy test tests/js
find "$STAGE" \( -name 'config.php' -o -name 'config.test.php' -o -name '*.log' -o -name '.DS_Store' -o -name 'app-path.php' \) -delete

(cd "$(dirname "$STAGE")" && rm -f "$OLDPWD/$OUT" && zip -qr "$OLDPWD/$OUT" anh-trong-ngay)
rm -rf "$(dirname "$STAGE")"
echo "Đã tạo $OUT ($(du -h "$OUT" | cut -f1))"
