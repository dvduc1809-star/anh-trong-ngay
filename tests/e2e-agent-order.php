<?php
// Test trình duyệt (giai đoạn 9): đơn đã trả tiền, đã có file in (2 tờ giấy ảnh) để agent giả nhận việc; in ra mã số đơn.
putenv('INANH_CONFIG=' . __DIR__ . '/../config.test.php');
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/lib.php';
App\Clock::fix(new DateTimeImmutable('2026-12-10 10:00:00'));
$o = make_order(['lines' => fn ($photos) => [['photo_id' => (int) $photos[0]['id'], 'size_id' => 3, 'qty' => 4, 'fit' => 'fill']]]);
App\Orders::transition((int) $o['id'], 'paid', 'test');
App\Jobs::run(microtime(true) + 60);
echo $o['id'], "\n";
