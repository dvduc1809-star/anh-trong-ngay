<?php
// Dữ liệu cho test trình duyệt giai đoạn 5 (e2e/i18n.spec.js):
//   php tests/e2e-i18n.php set k=v [k=v…]   đổi cài đặt (vd cash_enabled=1)
//   php tests/e2e-i18n.php paid             tạo đơn đã trả tiền (tên khách nhiều thứ tiếng); in ra "<id> <track token>"
putenv('INANH_CONFIG=' . __DIR__ . '/../config.test.php');
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/lib.php';
App\Clock::fix(new DateTimeImmutable('2026-12-10 10:00:00'));
$cmd = $argv[1] ?? '';
if ($cmd === 'set') {
    foreach (array_slice($argv, 2) as $kv) {
        [$k, $v] = explode('=', $kv, 2) + [1 => ''];
        App\Settings::set($k, $v);
    }
    echo "ok\n";
} elseif ($cmd === 'paid') {
    $lam = laminate_id();
    $o = make_order(['name' => 'Иван Петров 王小明', 'email' => 'ivan@example.com', 'contact_app' => 'kakao', 'contact_id' => 'ivan_k', 'lines' => fn ($p) => [
        ['photo_id' => (int) $p[0]['id'], 'size_id' => 3, 'qty' => 3, 'fit' => 'fill', 'addons' => [$lam]],
        ['photo_id' => (int) $p[0]['id'], 'size_id' => 6, 'qty' => 1, 'fit' => 'fit'],
    ]]);
    $o = App\Orders::transition((int) $o['id'], 'paid', 'test', null, ['paid_amount' => (int) $o['total']]);
    echo $o['id'], ' ', $o['track_token'], "\n";
} else {
    fwrite(STDERR, "lệnh: set k=v… | paid\n");
    exit(1);
}
