<?php
// 0008 · Trạng thái file in của đơn; máy in mặc định lấy thông số ghép khổ từ cài đặt cũ (imp_*_mm).
declare(strict_types=1);

use App\Schema;
use App\Seed;

return function (PDO $pdo): void {
    // print_state: '' (chưa cần) | queued (chờ tạo) | ready (đã có PDF) | error (lỗi, xem print_error) | deleted (ảnh đã xoá)
    Schema::addColumnIfMissing($pdo, 'orders', 'print_state', "VARCHAR(10) NOT NULL DEFAULT '' AFTER sheets");
    Schema::addColumnIfMissing($pdo, 'orders', 'print_error', 'VARCHAR(300) NULL AFTER print_state');
    Schema::addColumnIfMissing($pdo, 'orders', 'print_built_at', 'DATETIME NULL AFTER print_error');
    Seed::printer($pdo);
};
