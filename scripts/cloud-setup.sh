#!/usr/bin/env bash
# Dựng môi trường dev/test trên máy Ubuntu 24.04 (sandbox Claude, máy dev Linux).
# Cài: MariaDB, PHP + gd/exif/zip/intl/mbstring/mysql/imagick, Node + Playwright Chromium, Python 3.12 (cho agent).
# Chạy lại nhiều lần không sao.  Dùng:  bash scripts/cloud-setup.sh
set -euo pipefail
cd "$(dirname "$0")/.."

export DEBIAN_FRONTEND=noninteractive
SUDO=""; [ "$(id -u)" -ne 0 ] && SUDO="sudo"

echo "== Gói hệ thống"
$SUDO apt-get update -qq
$SUDO apt-get install -y -qq mariadb-server php-cli php-gd php-mysql php-zip php-intl php-mbstring php-xml php-curl php-imagick \
  python3.12 python3.12-venv unzip >/dev/null
# PHP 8.1 không có sẵn trên Ubuntu 24.04; CI (GitHub Actions) test cả PHP 8.1 và bản mới.

echo "== MariaDB"
if ! mysqladmin ping >/dev/null 2>&1; then
  ($SUDO service mariadb start || $SUDO service mysql start) >/dev/null
  for _ in $(seq 1 30); do mysqladmin ping >/dev/null 2>&1 && break; sleep 1; done
fi
$SUDO mysql -uroot <<'SQL'
CREATE DATABASE IF NOT EXISTS inanh_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'inanh'@'localhost' IDENTIFIED BY 'inanh';
CREATE USER IF NOT EXISTS 'inanh'@'127.0.0.1' IDENTIFIED BY 'inanh';
GRANT ALL ON `inanh\_test%`.* TO 'inanh'@'localhost';
GRANT ALL ON `inanh\_test%`.* TO 'inanh'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

echo "== Cấu hình test"
[ -f config.test.php ] || cp tests/config.test.example.php config.test.php
INANH_CONFIG="$PWD/config.test.php" php cron/migrate.php

echo "== Node + Playwright"
npm ci --no-audit --no-fund
npx playwright install --with-deps chromium >/dev/null

echo "== Composer (công cụ dev: PHPStan) — bỏ qua nếu mạng chặn Packagist; CI vẫn chạy PHPStan"
if command -v composer >/dev/null; then
  timeout 300 composer install --no-interaction --no-progress --prefer-source || echo "   (không cài được gói Composer — xem docs/PROGRESS.md)"
fi
# Không có vendor/bin/phpstan: lấy bản phát hành chính thức (phpstan.phar nằm sẵn trong repo phpstan/phpstan) bằng git clone
if [ ! -x vendor/bin/phpstan ] && [ ! -f /opt/phpstan/phpstan.phar ]; then
  (cd / && timeout 300 git clone --depth 1 https://github.com/phpstan/phpstan /opt/phpstan) >/dev/null 2>&1 \
    && echo "   PHPStan: /opt/phpstan/phpstan.phar" || echo "   (không tải được PHPStan — CI vẫn chạy)"
fi

echo
echo "Xong. Chạy test:"
echo "  php tests/run.php            # test PHP"
echo "  php scripts/check-i18n.php   # khoá dịch"
echo "  npx playwright test          # test trình duyệt 5 cỡ màn hình"
echo "  npm run test:js              # test JavaScript (khớp PHP)"
echo "  php /opt/phpstan/phpstan.phar analyse -c phpstan.neon   # PHPStan khi không có vendor/"
