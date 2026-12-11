<?php
// Đọc CSDL test cho test trình duyệt: php tests/e2e-query.php "SELECT …"  → in JSON các dòng
putenv('INANH_CONFIG=' . __DIR__ . '/../config.test.php');
require __DIR__ . '/../src/bootstrap.php';
echo json_encode(App\Db::all((string) ($argv[1] ?? 'SELECT 1')), JSON_UNESCAPED_UNICODE);
