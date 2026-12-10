<?php
// Cập nhật CSDL lên bản mới nhất:  php cron/migrate.php
// Chạy lại nhiều lần không sao: migration đã chạy sẽ được bỏ qua.
// Không có SSH thì dùng nút "Cập nhật CSDL" trong admin (chỉ tài khoản chủ tiệm).
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/src/bootstrap.php';

$m = App\Migrator::default();
$pending = $m->pending();
if (!$pending) {
    echo "CSDL đã ở bản mới nhất.\n";
}
$r = $m->run(function (string $line): void {
    echo $line, "\n";
});
foreach ($m->changed() as $f) {
    echo "Cảnh báo: $f đã chạy trước đây nhưng nội dung file đã bị sửa.\n";
}
if ($r['ok'] && $r['ran']) {
    echo 'Đã chạy ' . count($r['ran']) . " migration.\n";
}
exit($r['ok'] ? 0 : 1);
