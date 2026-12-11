<?php
// 0005 · Thêm cột cho khổ (loại sản phẩm, tên 5 ngôn ngữ, chất liệu) và cho đơn (mã giảm giá, số tờ A4 ước tính, tóm tắt).
// Các cột một-khổ-cho-cả-đơn của v1 (size_id, unit_price, laminate…) được giữ để đọc đơn cũ; đơn mới dùng order_items.
declare(strict_types=1);

use App\Schema;

return function (PDO $pdo): void {
    Schema::addColumnIfMissing($pdo, 'sizes', 'product_type', "VARCHAR(16) NOT NULL DEFAULT 'print' AFTER id");
    Schema::addColumnIfMissing($pdo, 'sizes', 'names', 'TEXT NULL AFTER name');
    Schema::addColumnIfMissing($pdo, 'sizes', 'media_id', 'INT UNSIGNED NULL AFTER h_mm');

    Schema::addColumnIfMissing($pdo, 'orders', 'pay_method', "VARCHAR(8) NOT NULL DEFAULT 'bank' AFTER method");
    Schema::addColumnIfMissing($pdo, 'orders', 'coupon_id', 'INT UNSIGNED NULL AFTER subtotal');
    Schema::addColumnIfMissing($pdo, 'orders', 'coupon_code', 'VARCHAR(32) NULL AFTER coupon_id');
    Schema::addColumnIfMissing($pdo, 'orders', 'discount', 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER coupon_code');
    Schema::addColumnIfMissing($pdo, 'orders', 'sheets_est', 'SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER qty_total');
    Schema::addColumnIfMissing($pdo, 'orders', 'summary', 'VARCHAR(300) NULL AFTER sheets_est');
    Schema::addIndexIfMissing($pdo, 'orders', 'idx_coupon', 'coupon_id');
};
