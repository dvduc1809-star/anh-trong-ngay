<?php
// Cài đặt lần đầu:  php cron/install.php <tên_đăng_nhập_admin>
// Tạo/cập nhật bảng (chạy mọi migration đang chờ, nạp giá mặc định nếu CSDL trống) và tạo/đặt lại mật khẩu admin.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Auth;
use App\Migrator;

$r = Migrator::default()->run(function (string $line): void {
    echo $line, "\n";
});
if (!$r['ok']) {
    fwrite(STDERR, "Không cập nhật được CSDL: " . ($r['error'] ?? '') . "\n");
    exit(1);
}
$user = $argv[1] ?? '';
if ($user !== '') {
    $pass = getenv('ADMIN_PASSWORD') ?: '';
    if ($pass === '') {
        echo "Mật khẩu admin (≥ 10 ký tự): ";
        system('stty -echo 2>/dev/null');
        $pass = trim((string) fgets(STDIN));
        system('stty echo 2>/dev/null');
        echo "\n";
    }
    Auth::createAdmin($user, $pass);
    echo "Đã tạo/đặt lại tài khoản admin '$user'.\n";
}
echo "Xong.\n";
