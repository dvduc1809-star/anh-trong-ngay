<?php
// Cài đặt lần đầu:  php cron/install.php <tên_đăng_nhập_admin>
// Tạo bảng, nạp giá mặc định (nếu CSDL trống) và tạo/đặt lại mật khẩu admin.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Auth;
use App\Db;

$pdo = Db::pdo();
$schema = file_get_contents(APP_ROOT . '/database/schema.sql');
foreach (array_filter(array_map('trim', explode(';', (string) $schema))) as $sql) {
    if (!str_starts_with($sql, '--')) {
        $pdo->exec($sql);
    } else {
        $lines = array_filter(explode("\n", $sql), fn ($l) => !str_starts_with(trim($l), '--'));
        if ($stmt = trim(implode("\n", $lines))) {
            $pdo->exec($stmt);
        }
    }
}
if ((int) Db::value('SELECT COUNT(*) FROM sizes') === 0) {
    foreach (array_filter(array_map('trim', explode(";\n", (string) file_get_contents(APP_ROOT . '/database/seed.sql')))) as $sql) {
        $lines = array_filter(explode("\n", $sql), fn ($l) => !str_starts_with(trim($l), '--'));
        if ($stmt = trim(implode("\n", $lines), " \n;")) {
            $pdo->exec($stmt);
        }
    }
    echo "Đã nạp giá và cài đặt mặc định.\n";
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
