<?php
// 0003 · Thêm vai trò cho tài khoản quản lý: 'owner' (chủ tiệm) hoặc 'staff' (nhân viên).
// Tài khoản có sẵn từ v1 đều là chủ tiệm.
declare(strict_types=1);

use App\Schema;

return function (PDO $pdo): void {
    Schema::addColumnIfMissing($pdo, 'admins', 'role', "VARCHAR(10) NOT NULL DEFAULT 'owner' AFTER password_hash");
};
