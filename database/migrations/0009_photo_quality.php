<?php
// 0009 · Chất lượng ảnh (SPEC 3.3, 9): hồ sơ màu của ảnh khách gửi, khuôn mặt phát hiện trong trình duyệt (cắt thông minh).
// Tham số chỉnh ảnh của từng dòng (xoay, hướng giấy, lọc, viền, ghi ngày) nằm trong order_items.params (JSON, có từ 0004).
declare(strict_types=1);

use App\Schema;

return function (PDO $pdo): void {
    Schema::addColumnIfMissing($pdo, 'order_photos', 'icc', 'VARCHAR(60) NULL AFTER taken_at');
    Schema::addColumnIfMissing($pdo, 'order_photos', 'color', "VARCHAR(12) NOT NULL DEFAULT 'srgb' AFTER icc");
    Schema::addColumnIfMissing($pdo, 'order_photos', 'faces', 'TEXT NULL AFTER color');
};
