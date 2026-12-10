<?php
// Đưa CSDL test về trạng thái ban đầu cho test trình duyệt.
putenv('INANH_CONFIG=' . __DIR__ . '/../config.test.php');
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/lib.php';
ensure_schema();
fresh_db();
App\Settings::set('shop_zalo', '0905000000');
App\Settings::set('shop_phone', '0905000000');
App\Settings::set('shop_address', '12 Trần Phú, Nha Trang');
App\Auth::createAdmin('admin', 'mat-khau-dung-123');
echo "reset\n";
