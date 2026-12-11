<?php
use App\Auth;
use App\Backup;
use App\Clock;
use App\Db;
use App\I18n;
use App\Orders;
use App\PrintPack;
use App\RateLimit;

test('T15 · sai mật khẩu 5 lần → khoá 15 phút', function () {
    Auth::createAdmin('admin', 'mat-khau-dung-123');
    for ($i = 1; $i <= 4; $i++) {
        eq('bad', Auth::attempt('admin', 'sai'), "lần $i");
    }
    eq('locked', Auth::attempt('admin', 'sai'), 'lần 5');
    eq('locked', Auth::attempt('admin', 'mat-khau-dung-123'), 'đúng mật khẩu cũng bị khoá');
    Clock::fix(new DateTimeImmutable('2026-12-10 10:16:00'));
    $_SERVER['HTTP_USER_AGENT'] = 'test';
    eq('ok', @Auth::attempt('admin', 'mat-khau-dung-123'), 'hết khoá');
});

test('mật khẩu admin phải ≥ 10 ký tự, được mã hoá', function () {
    throws(InvalidArgumentException::class, fn () => Auth::createAdmin('a', 'ngan'));
    Auth::createAdmin('admin', 'mat-khau-dung-123');
    $h = Db::value('SELECT password_hash FROM admins WHERE username = ?', ['admin']);
    ok(str_starts_with((string) $h, '$2y$') && !str_contains((string) $h, 'mat-khau'));
});

test('tên đăng nhập không tồn tại', function () {
    eq('bad', Auth::attempt('khong-co', 'x'));
});

test('giới hạn số lần gọi', function () {
    for ($i = 0; $i < 3; $i++) {
        ok(RateLimit::hit('k', 3, 60));
    }
    ok(!RateLimit::hit('k', 3, 60));
});

test('T17 · từ điển VI và EN có đủ các khoá như nhau', function () {
    $vi = I18n::dict('vi');
    $en = I18n::dict('en');
    eq([], array_values(array_diff(array_keys($vi), array_keys($en))), 'thiếu trong EN');
    eq([], array_values(array_diff(array_keys($en), array_keys($vi))), 'thiếu trong VI');
});

test('T17 · bản tiếng Anh không sót chữ tiếng Việt', function () {
    foreach (I18n::dict('en') as $k => $v) {
        ok(!preg_match('/[ăâđêôơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹáàãéèíìóòõúùýĂÂĐÊÔƠƯ]/u', $v), "en[$k] = $v");
    }
});

test('mọi khoá JS dùng trong order.js đều có trong từ điển', function () {
    $js = (string) file_get_contents(APP_ROOT . '/public/assets/js/order.js');
    preg_match_all("/\\bT\\('([a-z_]+)'\\s*[,)]/", $js, $m);
    // Khoá ghép động: T('coupon_' + trạng thái) — mọi trạng thái của App\Coupons::evaluate phải có bản dịch
    foreach (['not_found', 'disabled', 'not_started', 'expired', 'used_up', 'per_phone', 'first_order', 'min_subtotal', 'not_applicable', 'ship_only'] as $st) {
        $m[1][] = 'coupon_' . $st;
    }
    $dict = I18n::dict('vi');
    foreach (array_unique($m[1]) as $k) {
        ok(isset($dict['js.' . $k]), "thiếu js.$k");
    }
    ok(count($m[1]) > 30, 'đã quét được khoá');
});

test('mọi khoá t() trong giao diện đều có trong từ điển', function () {
    $dict = I18n::dict('vi');
    foreach (glob(APP_ROOT . '/views/*.php') as $f) {
        preg_match_all("/\\bt\\('([a-z_.]+[a-z_])'/", (string) file_get_contents($f), $m);
        foreach ($m[1] as $k) {
            ok(isset($dict[$k]), basename($f) . ": thiếu $k");
        }
    }
});

test('H4 · sao lưu rồi khôi phục được', function () {
    $o = make_order(['note' => "Ghi chú 'có nháy'; và chấm phẩy\nxuống dòng"]);
    $path = Backup::run();
    Db::run('DELETE FROM orders');
    eq(0, (int) Db::value('SELECT COUNT(*) FROM orders'));
    ok(Backup::restore($path) > 10);
    $x = Orders::find((int) $o['id']);
    eq('IA0001', $x['code']);
    eq("Ghi chú 'có nháy'; và chấm phẩy\nxuống dòng", $x['note']);
    eq(1, count(Orders::photos((int) $o['id'])));
    @unlink($path);
});

test('T16 · file zip: đủ số tấm, tên ghi khổ, có phiếu in', function () {
    $o = make_order([], [[3000, 2000], [2000, 3000]]);
    $ph = Orders::photos((int) $o['id']);
    Db::run('UPDATE order_items SET qty = 3 WHERE photo_id = ?', [$ph[1]['id']]);
    $pack = PrintPack::build(Orders::find((int) $o['id']));
    $z = new ZipArchive();
    $z->open($pack['path']);
    $names = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $names[] = $z->getNameIndex($i);
    }
    sort($names);
    eq(['IA0001_10x15_anh01_tam1-1.jpg', 'IA0001_10x15_anh02_tam1-3.jpg', 'IA0001_10x15_anh02_tam2-3.jpg', 'IA0001_10x15_anh02_tam3-3.jpg', 'PHIEU-IN.txt'], $names);
    $txt = (string) $z->getFromName('PHIEU-IN.txt');
    ok(str_contains($txt, 'IA-0001') && str_contains($txt, 'Ảnh 02 · 10×15 · 3 tấm'), $txt);
    $z->close();
    $one = PrintPack::build(Orders::find((int) $o['id']), false);
    $z->open($one['path']);
    eq(3, $z->numFiles, 'chế độ mỗi ảnh 1 tệp');
    $z->close();
    @unlink($pack['path']);
    @unlink($one['path']);
    Orders::removePrintDir((int) $o['id']);
});

test('zip đơn nhiều khổ: một ảnh in hai khổ, tên tệp ghi đúng khổ, phiếu in liệt kê theo khổ', function () {
    $o = Orders::createDraft('vi');
    $p = Orders::addPhoto($o, App\Images::store(make_jpeg(3000, 2000)), 'bien.jpg');
    $slot = App\Schedule::current(1)[0]['value'];
    $r = Orders::submit(Orders::find((int) $o['id']), ['items' => [
        ['photo_id' => $p['id'], 'size_id' => 3, 'qty' => 2], ['photo_id' => $p['id'], 'size_id' => 4, 'qty' => 1, 'addons' => [1]],
    ], 'method' => 'pickup', 'slot' => $slot, 'name' => 'Khách Zip', 'phone' => '0905123456']);
    eq([], $r['errors']);
    $pack = PrintPack::build($r['order']);
    eq('IA0001.zip', $pack['name']);
    $z = new ZipArchive();
    $z->open($pack['path']);
    $names = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $names[] = $z->getNameIndex($i);
    }
    sort($names);
    eq(['IA0001_10x15_anh01_tam1-2.jpg', 'IA0001_10x15_anh01_tam2-2.jpg', 'IA0001_13x18_anh01_tam1-1.jpg', 'PHIEU-IN.txt'], $names);
    $txt = (string) $z->getFromName('PHIEU-IN.txt');
    ok(str_contains($txt, '10×15: 2 tấm') && str_contains($txt, '13×18: 1 tấm') && str_contains($txt, 'ÉP PLASTIC'), $txt);
    $sizes = [];
    foreach (['IA0001_10x15_anh01_tam1-2.jpg', 'IA0001_13x18_anh01_tam1-1.jpg'] as $n) {
        $info = getimagesizefromstring((string) $z->getFromName($n));
        $sizes[] = [$info[0], $info[1]];
    }
    eq([[1772, 1181], [2126, 1535]], $sizes, 'ảnh ngang → giấy ngang, đúng pixel 300 DPI từng khổ');
    $z->close();
    @unlink($pack['path']);
    Orders::removePrintDir((int) $o['id']);
});

test('zip báo lỗi khi ảnh đã bị xoá sau 7 ngày', function () {
    $o = make_order();
    Clock::fix(new DateTimeImmutable('2026-12-18 10:00:00'));
    Orders::cleanup();
    throws(App\HttpException::class, fn () => PrintPack::build(Orders::find((int) $o['id'])), 'photos_deleted');
});

test('đọc giới hạn dung lượng của PHP', function () {
    eq(20 * 1024 * 1024, App\SystemCheck::bytes('20M'));
    eq(2 * 1024 ** 3, App\SystemCheck::bytes('2G'));
    eq(512 * 1024, App\SystemCheck::bytes('512K'));
    eq(PHP_INT_MAX, App\SystemCheck::bytes('-1'));
    ok(count(App\SystemCheck::run()) >= 10);
});
