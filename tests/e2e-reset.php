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
// Mã giảm giá dùng trong test đặt nhiều khổ
App\Db::insert('coupons', ['code' => 'GIAM10', 'kind' => 'percent', 'value' => 10, 'max_discount' => 0, 'min_subtotal' => 0, 'products' => '', 'size_ids' => '',
    'max_uses' => 0, 'per_phone' => 0, 'first_order_only' => 0, 'enabled' => 1, 'created_at' => App\Clock::sql(), 'updated_at' => App\Clock::sql()]);
echo "reset\n";
