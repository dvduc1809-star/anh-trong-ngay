<?php
// 0005 · Bảng "sizes" của v1 trở thành bảng KHỔ của mọi loại sản phẩm (thêm loại, tên 5 ngôn ngữ, chất liệu mặc định).
// Đơn có thêm mã giảm giá, số tờ A4 ước tính, tóm tắt dòng; ảnh có ngày chụp. Nạp dữ liệu mặc định của danh mục.
declare(strict_types=1);

use App\Schema;
use App\Seed;

return function (PDO $pdo): void {
    Schema::addColumnIfMissing($pdo, 'sizes', 'product_type', "VARCHAR(20) NOT NULL DEFAULT 'print' AFTER id");
    Schema::addColumnIfMissing($pdo, 'sizes', 'names', 'TEXT NULL AFTER name');
    Schema::addColumnIfMissing($pdo, 'sizes', 'media_id', 'INT UNSIGNED NOT NULL DEFAULT 1 AFTER h_mm');
    Schema::addIndexIfMissing($pdo, 'sizes', 'idx_type', 'product_type, enabled, sort');

    Schema::addColumnIfMissing($pdo, 'orders', 'coupon_code', 'VARCHAR(30) NULL AFTER subtotal');
    Schema::addColumnIfMissing($pdo, 'orders', 'discount', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER coupon_code');
    Schema::addColumnIfMissing($pdo, 'orders', 'ship_discount', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER ship_fee');
    Schema::addColumnIfMissing($pdo, 'orders', 'refunded_amount', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER paid_amount');
    Schema::addColumnIfMissing($pdo, 'orders', 'sheets', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER qty_total');
    Schema::addColumnIfMissing($pdo, 'orders', 'summary', 'VARCHAR(255) NULL AFTER sheets');

    Schema::addColumnIfMissing($pdo, 'order_photos', 'taken_at', 'DATETIME NULL AFTER h_px');

    Seed::defaults($pdo);
};
