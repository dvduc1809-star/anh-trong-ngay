<?php
// 0002 · Nạp giá, khu vực giao và cài đặt mặc định (database/seed.sql) khi CSDL còn trống.
// CSDL v1 đang có dữ liệu thì bỏ qua, không ghi đè gì.
declare(strict_types=1);

use App\Migrator;

return function (PDO $pdo): void {
    if ((int) $pdo->query('SELECT COUNT(*) FROM sizes')->fetchColumn() > 0) {
        return;
    }
    foreach (Migrator::splitSql((string) file_get_contents(dirname(__DIR__) . '/seed.sql')) as $stmt) {
        $pdo->exec(preg_replace('/^INSERT INTO/i', 'INSERT IGNORE INTO', $stmt) ?? $stmt);
    }
};
