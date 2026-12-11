<?php
// 0010 · Giai đoạn 5 (SPEC 3.7, 3.8, 11): khách nước ngoài, liên hệ, trả tiền mặt.
// - orders: email, ứng dụng liên lạc + ID, cách trả (bank | cash), giờ bắt đầu in đơn tiền mặt.
// - zones.names, product_types.descs: tên / mô tả 5 ngôn ngữ (JSON) + bản dịch mặc định.
// - cash_blocks: số điện thoại bị tắt quyền trả tiền mặt (đơn tiền mặt bỏ không tới nhận).
declare(strict_types=1);

use App\Schema;
use App\Seed;

return function (PDO $pdo): void {
    Schema::addColumnIfMissing($pdo, 'orders', 'email', 'VARCHAR(160) NULL AFTER phone');
    Schema::addColumnIfMissing($pdo, 'orders', 'contact_app', 'VARCHAR(12) NULL AFTER email');
    Schema::addColumnIfMissing($pdo, 'orders', 'contact_id', 'VARCHAR(80) NULL AFTER contact_app');
    Schema::addColumnIfMissing($pdo, 'orders', 'pay_method', "VARCHAR(8) NOT NULL DEFAULT 'bank' AFTER total");
    Schema::addColumnIfMissing($pdo, 'orders', 'print_after', 'DATETIME NULL AFTER pay_method');
    Schema::addIndexIfMissing($pdo, 'orders', 'idx_print_after', 'status, print_after');

    Schema::addColumnIfMissing($pdo, 'zones', 'names', 'TEXT NULL AFTER name');
    Schema::addColumnIfMissing($pdo, 'product_types', 'descs', 'TEXT NULL AFTER names');

    $pdo->exec("CREATE TABLE IF NOT EXISTS cash_blocks (
        phone VARCHAR(32) NOT NULL PRIMARY KEY,
        order_id INT UNSIGNED NULL,
        reason VARCHAR(200) NULL,
        created_by VARCHAR(60) NOT NULL,
        created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    Seed::translations($pdo);
};
