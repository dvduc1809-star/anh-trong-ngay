<?php
// Tạo một đơn đã trả tiền (2 ảnh, 3 dòng) cho test trình duyệt; in ra mã số đơn.
putenv('INANH_CONFIG=' . __DIR__ . '/../config.test.php');
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/lib.php';
App\Clock::fix(new DateTimeImmutable('2026-12-10 10:00:00'));
$o = make_order(['lines' => fn ($photos) => [
    ['photo_id' => (int) $photos[0]['id'], 'size_id' => 3, 'qty' => 3, 'fit' => 'fill'],
    ['photo_id' => (int) $photos[1]['id'], 'size_id' => 1, 'qty' => 2, 'fit' => 'fit'],
    ['photo_id' => (int) $photos[1]['id'], 'size_id' => 2, 'qty' => 1, 'fit' => 'fill'],
]], [[3000, 2000], [1600, 2400]]);
$o = App\Orders::transition((int) $o['id'], 'paid', 'test');
echo $o['id'], "\n";
