<?php
// Tạo mã giảm giá cho test trình duyệt: php tests/e2e-coupon.php MA kieu gia_tri
putenv('INANH_CONFIG=' . __DIR__ . '/../config.test.php');
require __DIR__ . '/../src/bootstrap.php';
[$code, $kind, $value] = [$argv[1] ?? 'GIAM10', $argv[2] ?? 'percent', (int) ($argv[3] ?? 10)];
App\Db::insert('coupons', ['code' => $code, 'kind' => $kind, 'value' => $value, 'enabled' => 1, 'created_at' => App\Clock::sql(), 'updated_at' => App\Clock::sql()]);
echo "ok\n";
