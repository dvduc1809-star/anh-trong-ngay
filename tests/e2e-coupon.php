<?php
// Dùng cho test trình duyệt: tạo mã giảm giá GIAM10 (giảm 10%).
declare(strict_types=1);

putenv('INANH_CONFIG=' . __DIR__ . '/../config.test.php');
require __DIR__ . '/../src/bootstrap.php';
App\Db::run("INSERT IGNORE INTO coupons (code, kind, value, created_at) VALUES ('GIAM10', 'percent', 10, '2026-12-01 00:00:00')");
