<?php
// Điểm ảnh của một ảnh đã lưu cho test trình duyệt: php tests/e2e-pixel.php <id order_photos> <x> <y>  → in JSON [r, g, b]
putenv('INANH_CONFIG=' . __DIR__ . '/../config.test.php');
require __DIR__ . '/../src/bootstrap.php';
$p = App\Db::one('SELECT file FROM order_photos WHERE id = ?', [(int) ($argv[1] ?? 0)]);
$path = $p ? App\Images::path('uploads', (string) $p['file']) : null;
if ($path === null) {
    fwrite(STDERR, "không có ảnh\n");
    exit(1);
}
$im = imagecreatefromjpeg($path);
$c = imagecolorat($im, (int) ($argv[2] ?? 0), (int) ($argv[3] ?? 0));
echo json_encode([($c >> 16) & 255, ($c >> 8) & 255, $c & 255]);
