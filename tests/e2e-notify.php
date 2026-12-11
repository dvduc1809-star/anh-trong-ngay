<?php
// Dữ liệu cho test trình duyệt giai đoạn 8 (e2e/notify.spec.js):
//   php tests/e2e-notify.php enable sms email webpush   bật kênh với cấu hình giả (không gọi mạng)
//   php tests/e2e-notify.php order                      tạo đơn chờ tiền; in ra "<id> <track token>"
//   php tests/e2e-notify.php paid                       tạo đơn và ghi nhận tiền qua Payments (như webhook); in ra "<id> <track token>"
putenv('INANH_CONFIG=' . __DIR__ . '/../config.test.php');
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/lib.php';
App\Clock::fix(new DateTimeImmutable('2026-12-10 10:00:00'));
$cmd = $argv[1] ?? '';
if ($cmd === 'enable') {
    foreach (array_slice($argv, 2) as $ch) {
        enable_channel($ch);
    }
    echo "ok\n";
} elseif ($cmd === 'order' || $cmd === 'paid') {
    $o = make_order(['name' => 'Khách Thông Báo']);
    if ($cmd === 'paid') {
        App\Payments::record('sepay', 'e2e-' . bin2hex(random_bytes(4)), (int) $o['total'], 'CK ' . $o['code']);
    }
    echo $o['id'], ' ', $o['track_token'], "\n";
} else {
    fwrite(STDERR, "lệnh: enable kênh… | order | paid\n");
    exit(1);
}
