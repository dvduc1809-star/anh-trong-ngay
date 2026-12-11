<?php
// Tạo một đơn ảnh thẻ 3×4 đã trả tiền cho test trình duyệt (ảnh gốc là ảnh mẫu có khuôn mặt); in ra "mã số đơn id dòng".
putenv('INANH_CONFIG=' . __DIR__ . '/../config.test.php');
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/lib.php';
App\Clock::fix(new DateTimeImmutable('2026-12-10 10:00:00'));
$row = App\Db::one("SELECT * FROM sizes WHERE product_type = 'id_photo' AND name = 'Ảnh thẻ 3×4'");
$p = App\IdPhoto::preset($row, 'vi');
$o = App\Orders::createDraft('vi');
$tmp = tempnam(sys_get_temp_dir(), 'e2eid') . '.jpg';
copy(__DIR__ . '/fixtures/faces/astronaut.jpg', $tmp);
$src = App\Images::store($tmp);
[$W, $H] = App\IdPhoto::outPx($p);
$im = imagecreatetruecolor($W, $H);
imagefill($im, 0, 0, imagecolorallocate($im, 255, 255, 255));
imagejpeg($im, $tmp, 92);
$out = App\Images::store($tmp);
$meta = App\IdPhoto::sanitizeMeta(['t' => App\IdPhoto::defaultTransform($src['w'], $src['h'], $p), 'bg' => '#ffffff', 'mode' => 'manual'], $p, $src['w'], $src['h']);
$ph = App\Orders::addIdPhoto($o, $src, $out, 'chan-dung.jpg', (array) $meta);
$r = App\Orders::submit(App\Orders::find((int) $o['id']), [
    'lines' => [['photo_id' => (int) $ph['id'], 'size_id' => $p['id'], 'qty' => 1]], 'method' => 'pickup',
    'slot' => App\Schedule::current(1)[0]['value'], 'name' => 'Khách Ảnh Thẻ', 'phone' => '0905123987',
]);
$o = App\Orders::transition((int) $r['order']['id'], 'paid', 'test');
echo $o['id'], ' ', App\Db::value('SELECT id FROM order_items WHERE order_id = ?', [$o['id']]), "\n";
