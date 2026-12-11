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

test('mọi khoá JS dùng trong order.js, idphoto.js đều có trong từ điển', function () {
    $js = (string) file_get_contents(APP_ROOT . '/public/assets/js/order.js') . (string) file_get_contents(APP_ROOT . '/public/assets/js/idphoto.js');
    preg_match_all("/\\bT\\('([a-z_]+)'/", $js, $m);
    $dict = I18n::dict('vi');
    // khoá ghép động, vd T('filter_' + f): mọi đuôi phải có
    $dynamic = ['filter_' => ['none', 'bw', 'sepia'], 'id_chk_' => App\IdPhoto::CHECKS, 'notify_' => App\Notify::CHOOSABLE];
    foreach (array_unique($m[1]) as $k) {
        if (isset($dynamic[$k])) {
            foreach ($dynamic[$k] as $sfx) {
                ok(isset($dict['js.' . $k . $sfx]), "thiếu js.$k$sfx");
            }
            continue;
        }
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
    $o = make_order(['lines' => fn ($ph) => [['photo_id' => $ph[0]['id'], 'size_id' => 3, 'qty' => 1], ['photo_id' => $ph[1]['id'], 'size_id' => 3, 'qty' => 3]]], [[3000, 2000], [2000, 3000]]);
    $pack = PrintPack::build(Orders::find((int) $o['id']));
    eq('IA0001_10x15.zip', $pack['name']);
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

test('zip đơn nhiều khổ: tên tệp theo từng dòng, phiếu in liệt kê từng dòng', function () {
    $lam = laminate_id();
    $o = make_order(['lines' => fn ($ph) => [['photo_id' => $ph[0]['id'], 'size_id' => 3, 'qty' => 2], ['photo_id' => $ph[0]['id'], 'size_id' => 4, 'qty' => 1, 'addons' => [$lam]]]]);
    $pack = PrintPack::build(Orders::find((int) $o['id']));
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
    ok(str_contains($txt, 'Ảnh 01 · 13×18 · 1 tấm · in tràn · ÉP PLASTIC'), $txt);
    ok(str_contains($txt, '2×10×15, 1×13×18'));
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
