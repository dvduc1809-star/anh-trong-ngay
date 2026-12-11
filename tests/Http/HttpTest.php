<?php
use App\Auth;
use App\Db;
use App\Orders;
use App\Settings;

require_once __DIR__ . '/../http_lib.php';

test('các trang chính trả 200, có header bảo mật', function () {
    foreach (['/', '/dat-in', '/?lang=en', '/dat-in?lang=en', '/admin/login'] as $p) {
        $r = req('GET', $p);
        eq(200, $r['status'], $p);
        eq('DENY', $r['headers']['x-frame-options'] ?? '', $p);
        eq('nosniff', $r['headers']['x-content-type-options'] ?? '', $p);
        ok(str_contains($r['headers']['content-security-policy'] ?? '', "frame-ancestors 'none'"), "$p có CSP");
    }
    eq(404, req('GET', '/khong-ton-tai')['status']);
    eq(405, req('GET', '/api/drafts')['status']);
});

test('T17 · trang tiếng Anh không sót chữ tiếng Việt (trừ tên riêng)', function () {
    $data = [Settings::get('shop_name'), Settings::get('shop_address')];
    foreach (Settings::zones() as $z) {
        $data[] = $z['name'];
    }
    foreach (['/?lang=en', '/dat-in?lang=en'] as $p) {
        $html = req('GET', $p)['body'];
        $html = preg_replace('#<noscript>.*?</noscript>#s', '', $html);
        $text = html_entity_decode(strip_tags(preg_replace('#<(script|style)[^>]*>.*?</\1>#s', '', $html)));
        $boot = '';
        if (preg_match('/data-boot="([^"]+)"/', $html, $m)) {
            $b = json_decode(html_entity_decode($m[1]), true);
            $boot = implode(' ', $b['i18n']);
        }
        $all = str_replace($data, '', $text . ' ' . $boot);
        ok(!preg_match('/[ăâđêôơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ]/u', $all, $mm), "$p còn chữ Việt: " . ($mm[0] ?? ''));
    }
});

test('trọn luồng: đặt → trang thanh toán → webhook → đã nhận tiền', function () {
    [$tr] = http_order();
    $page = req('GET', "/don/$tr");
    eq(200, $page['status']);
    ok(str_contains($page['body'], '10.000đ'), 'tổng tiền 2 tấm × 5.000');
    ok(str_contains($page['body'], 'data-payload="000201'), 'có mã VietQR');
    ok(str_contains($page['body'], 'IA0001'), 'có nội dung chuyển khoản');
    eq('pending', req('GET', "/api/orders/$tr")['json']['status']);
    $w = req('POST', '/api/webhook/sepay', ['headers' => ['Authorization: Apikey k-test-123'], 'json' => ['id' => 77, 'transferType' => 'in', 'accountNumber' => '1234567890', 'transferAmount' => 10000, 'content' => 'KHACH HTTP IA0001']]);
    eq(200, $w['status']);
    eq('paid', $w['json']['result']);
    eq('paid', req('GET', "/api/orders/$tr")['json']['status']);
    ok(str_contains(req('GET', "/don/$tr")['body'], 'Đã nhận tiền, chờ in'));
});

test('T13 · không đoán được link / bản nháp / ảnh của người khác', function () {
    [$tr, $tk] = http_order();
    eq(404, req('GET', '/don/' . str_repeat('a', 32))['status']);
    eq(404, req('GET', '/api/orders/' . str_repeat('b', 32))['status']);
    eq(404, req('GET', "/api/drafts/$tr", ['headers' => ['X-Draft-Token: ' . str_repeat('0', 32)]])['status']);
    eq(404, http_upload($tr, str_repeat('0', 32), make_jpeg(400, 300))['status']);
    $pid = Db::value('SELECT id FROM order_photos LIMIT 1');
    eq(404, req('GET', '/api/thumb/' . str_repeat('c', 32) . "/$pid")['status']);
    eq(200, req('GET', "/api/thumb/$tr/$pid")['status']);
    eq(404, req('GET', '/don/IA0001')['status'], 'mã đơn ngắn không mở được trang đơn');
});

test('T14 · tải lên file PHP giả ảnh bị từ chối, không lưu', function () {
    [$tr, $tk] = http_draft();
    $p = tempnam(sys_get_temp_dir(), 'x');
    file_put_contents($p, '<?php echo 1;');
    $r = http_upload($tr, $tk, $p, 'shell.php.jpg');
    eq(415, $r['status']);
    eq('not_an_image', $r['json']['error']);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM order_photos'));
    eq(400, req('POST', "/api/drafts/$tr/photos", ['headers' => ["X-Draft-Token: $tk"], 'form' => ['x' => '1']])['status']);
});

test('khôi phục bản nháp: lấy lại danh sách ảnh', function () {
    [$tr, $tk] = http_draft();
    http_upload($tr, $tk, make_jpeg(800, 600), 'a.jpg');
    http_upload($tr, $tk, make_jpeg(600, 800), 'b.jpg');
    $r = req('GET', "/api/drafts/$tr", ['headers' => ["X-Draft-Token: $tk"]]);
    eq(2, count($r['json']['photos']));
    eq(['a.jpg', 'b.jpg'], array_column($r['json']['photos'], 'name'));
    $id = $r['json']['photos'][0]['id'];
    eq(200, req('DELETE', "/api/drafts/$tr/photos/$id", ['headers' => ["X-Draft-Token: $tk"]])['status']);
    eq(1, count(req('GET', "/api/drafts/$tr", ['headers' => ["X-Draft-Token: $tk"]])['json']['photos']));
});

test('lỗi dữ liệu trả về đúng trường', function () {
    [$tr, $tk] = http_draft();
    http_upload($tr, $tk, make_jpeg(800, 600));
    $r = req('POST', "/api/drafts/$tr/submit", ['headers' => ["X-Draft-Token: $tk"], 'json' => ['size_id' => 3, 'method' => 'ship', 'zone_id' => 1, 'address' => '', 'slot' => 'x', 'name' => '', 'phone' => '12']]);
    eq(422, $r['status']);
    eq(['address', 'slot', 'name', 'phone'], array_keys($r['json']['fields']));
    eq(400, req('POST', "/api/drafts/$tr/submit", ['headers' => ["X-Draft-Token: $tk", 'Content-Type: application/json'], 'form' => ['a' => '{bad']])['status']);
});

test('bấm chốt 2 lần chỉ tạo 1 đơn', function () {
    [$tr, $tk] = http_order();
    $r = req('POST', "/api/drafts/$tr/submit", ['headers' => ["X-Draft-Token: $tk"], 'json' => []]);
    eq(200, $r['status']);
    eq(1, (int) Db::value("SELECT COUNT(*) FROM orders WHERE status = 'pending'"));
});

test('chống spam: tạo quá 30 bản nháp/giờ bị chặn', function () {
    for ($i = 0; $i < 30; $i++) {
        eq(201, req('POST', '/api/drafts', ['json' => []])['status']);
    }
    $r = req('POST', '/api/drafts', ['json' => []]);
    eq(429, $r['status']);
    eq('rate_limited', $r['json']['error']);
});

test('T11 · tạm ngưng nhận đơn: trang chủ báo, API từ chối', function () {
    Settings::set('accepting', '0');
    ok(str_contains(req('GET', '/')['body'], 'tạm ngưng nhận đơn'));
    eq(503, req('POST', '/api/drafts', ['json' => []])['status']);
    eq([], req('GET', '/api/slots?qty=1')['json']['slots']);
});

test('tra cứu đơn bằng số điện thoại + mã đơn', function () {
    [$tr] = http_order();
    $ok = req('POST', '/tra-cuu', ['form' => ['phone' => '+84 905 111 222', 'code' => 'ia-0001']]);
    eq(303, $ok['status']);
    eq("/don/$tr", $ok['headers']['location']);
    $bad = req('POST', '/tra-cuu', ['form' => ['phone' => '0905999999', 'code' => 'IA-0001']]);
    eq('/?tra-cuu=fail#tra-cuu', $bad['headers']['location']);
});

test('admin: phải đăng nhập', function () {
    foreach (['/admin', '/admin/cai-dat', '/admin/don/1', '/admin/don/1/zip', '/admin/anh/1'] as $p) {
        $r = req('GET', $p);
        eq(303, $r['status'], $p);
        eq('/admin/login', $r['headers']['location'], $p);
    }
});

test('admin: sai mật khẩu báo lỗi, không vào được', function () {
    Auth::createAdmin('admin', 'mat-khau-dung-123');
    $jar = tempnam(sys_get_temp_dir(), 'jar');
    $c = csrf_of(req('GET', '/admin/login', ['jar' => $jar])['body']);
    req('POST', '/admin/login', ['jar' => $jar, 'form' => ['_csrf' => $c, 'username' => 'admin', 'password' => 'sai']]);
    ok(str_contains(req('GET', '/admin/login', ['jar' => $jar])['body'], 'Sai tên đăng nhập'));
    eq(303, req('GET', '/admin', ['jar' => $jar])['status']);
    eq(303, req('POST', '/admin/login', ['jar' => $jar, 'form' => ['username' => 'admin', 'password' => 'mat-khau-dung-123']])['status'], 'thiếu CSRF');
    eq(303, req('GET', '/admin', ['jar' => $jar])['status'], 'thiếu CSRF thì không đăng nhập');
});

test('admin: xem đơn, xác nhận tiền, in, tải zip, giao', function () {
    [$tr] = http_order();
    $jar = admin_jar();
    $list = req('GET', '/admin', ['jar' => $jar]);
    eq(200, $list['status']);
    ok(str_contains($list['body'], 'Khách HTTP'));
    $id = (int) Db::value('SELECT id FROM orders WHERE track_token = ?', [$tr]);
    $page = req('GET', "/admin/don/$id", ['jar' => $jar]);
    eq(200, $page['status']);
    ok(str_contains(req('GET', '/admin/cai-dat', ['jar' => $jar])['body'], 'Kiểm tra hệ thống'));
    $csrf = csrf_of($page['body']);
    // thiếu CSRF → không đổi
    req('POST', "/admin/don/$id/trang-thai", ['jar' => $jar, 'form' => ['action' => 'next', 'from' => 'pending']]);
    eq('pending', Orders::find($id)['status']);
    // trạng thái cũ (bấm từ tab khác) → không đổi
    req('POST', "/admin/don/$id/trang-thai", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'next', 'from' => 'paid']]);
    eq('pending', Orders::find($id)['status']);
    foreach (['pending' => 'paid', 'paid' => 'printing', 'printing' => 'printed', 'printed' => 'ready'] as $from => $to) {
        $r = req('POST', "/admin/don/$id/trang-thai", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'next', 'from' => $from]]);
        eq(303, $r['status']);
        eq($to, Orders::find($id)['status']);
    }
    $zip = req('GET', "/admin/don/$id/zip", ['jar' => $jar]);
    eq(200, $zip['status']);
    eq('application/zip', $zip['headers']['content-type']);
    eq('PK', substr($zip['body'], 0, 2));
    $img = req('GET', '/admin/anh/' . Db::value('SELECT id FROM order_photos WHERE order_id = ?', [$id]) . '?full=1', ['jar' => $jar]);
    eq('image/jpeg', $img['headers']['content-type']);
    req('POST', "/admin/don/$id/trang-thai", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'next', 'from' => 'ready']]);
    eq('done', Orders::find($id)['status']);
    ok(str_contains(req('GET', "/don/$tr")['body'], 'Đã nhận ảnh'));
});

test('admin: huỷ đơn bắt buộc có lý do', function () {
    [$tr] = http_order();
    $jar = admin_jar();
    $id = (int) Db::value('SELECT id FROM orders WHERE track_token = ?', [$tr]);
    $csrf = csrf_of(req('GET', "/admin/don/$id", ['jar' => $jar])['body']);
    req('POST', "/admin/don/$id/trang-thai", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'cancel', 'from' => 'pending', 'reason' => '']]);
    eq('pending', Orders::find($id)['status']);
    req('POST', "/admin/don/$id/trang-thai", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'cancel', 'from' => 'pending', 'reason' => 'Khách huỷ']]);
    eq('cancelled', Orders::find($id)['status']);
    ok(str_contains(req('GET', "/don/$tr")['body'], 'Đơn đã huỷ'));
});

test('admin: sửa giá, thêm khổ, khu vực, giờ, tạm ngưng', function () {
    $jar = admin_jar();
    $csrf = csrf_of(req('GET', '/admin/san-pham', ['jar' => $jar])['body']);
    $sizes = [];
    foreach (App\Catalog::sizes(false, null) as $s) {
        $sizes[$s['id']] = ['price' => $s['id'] == 3 ? '6.000' : (string) $s['price'], 'enabled' => $s['id'] == 1 ? '' : '1', 'media_id' => '1', 'sort' => (string) $s['sort'],
            'tiers' => $s['id'] == 3 ? '20=5.500; 50 = 5.000' : '', 'names' => ['vi' => $s['name'], 'en' => $s['name'] . ($s['id'] == 3 ? ' cm' : '')]];
    }
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'sizes', 'size' => $sizes, 'new_name' => '3×4', 'new_w' => '30', 'new_h' => '40', 'new_price' => '2000']]);
    eq(6000, (int) Db::value('SELECT price FROM sizes WHERE id = 3'));
    eq(0, (int) Db::value('SELECT enabled FROM sizes WHERE id = 1'));
    eq(1, (int) Db::value("SELECT COUNT(*) FROM sizes WHERE name = '3×4' AND w_mm = 30 AND h_mm = 40"));
    eq([[20, 5500], [50, 5000]], array_map(fn ($r) => [(int) $r['min_qty'], (int) $r['price']], Db::all('SELECT min_qty, price FROM price_tiers WHERE size_id = 3 ORDER BY min_qty')));
    ok(str_contains(req('GET', '/?lang=en')['body'], '10×15 cm'), 'tên theo ngôn ngữ');
    ok(!str_contains(req('GET', '/')['body'], '>6×9<'), 'khổ đã tắt không hiện cho khách');
    // bậc giá sai dạng: không lưu gì
    $bad = $sizes;
    $bad[3]['tiers'] = '1=100';
    $bad[3]['price'] = '7.000';
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'sizes', 'size' => $bad]]);
    eq(6000, (int) Db::value('SELECT price FROM sizes WHERE id = 3'));

    $lam = (int) Db::value("SELECT id FROM addons WHERE code = 'laminate'");
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'addons', 'addon' => [$lam => ['price' => '3.000', 'enabled' => '1', 'names' => ['vi' => 'Ép plastic', 'en' => 'Laminate'], 'types' => ['print' => '1']]]]]);
    eq(3000, (int) Db::value('SELECT price FROM addons WHERE id = ?', [$lam]));
    eq('3000', Settings::get('laminate_price'));

    $csrf = csrf_of(req('GET', '/admin/cai-dat', ['jar' => $jar])['body']);
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'hours', 'open_time' => '7:30', 'close_time' => '22:00', 'cutoff_time' => '18:00', 'daily_cap_sheets' => '80', 'lead_minutes' => '45', 'lead_per_sheet' => '2', 'hold_minutes' => '20', 'days_ahead' => '3', 'max_photos' => '150', 'closed_weekdays' => [7 => '1']]]);
    Settings::flush();
    eq('07:30', Settings::get('open_time'));
    eq('18:00', Settings::get('cutoff_time'));
    eq(['80', '2', '150', '7'], [Settings::get('daily_cap_sheets'), Settings::get('lead_per_sheet'), Settings::get('max_photos'), Settings::get('closed_weekdays')]);
    // giờ sai không được lưu
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'hours', 'open_time' => '25:00', 'close_time' => '22:00', 'cutoff_time' => '18:00', 'daily_cap_sheets' => '1', 'lead_minutes' => '0', 'hold_minutes' => '20', 'days_ahead' => '1']]);
    Settings::flush();
    eq('80', Settings::get('daily_cap_sheets'));
    // ngày nghỉ
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'special', 'day' => '2026-12-10', 'closed' => '1', 'note' => 'Nghỉ sửa máy']]);
    eq(1, (int) Db::value("SELECT closed FROM special_days WHERE day = '2026-12-10'"));
    ok(str_contains(req('GET', '/')['body'], 'Hôm nay tiệm nghỉ'), 'trang chủ báo hôm nay nghỉ');
    ok(!array_filter(req('GET', '/api/slots?mix=3:1')['json']['slots'], fn ($x) => $x['date'] === '2026-12-10'), 'không còn khung hôm nay');
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'special', 'delete' => '2026-12-10']]);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM special_days'));

    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'zones', 'zone' => [1 => ['name' => 'Nội thành', 'fee' => '10.000', 'enabled' => '1']], 'free_ship_from' => '200.000', 'new_zone' => 'Cam Ranh', 'new_fee' => '60000']]);
    eq('Nội thành', Db::value('SELECT name FROM zones WHERE id = 1'));
    eq(1, (int) Db::value("SELECT COUNT(*) FROM zones WHERE name = 'Cam Ranh' AND fee = 60000"));

    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'bank', 'bank_bin' => '12', 'bank_account' => '1234567890', 'bank_name' => 'X', 'bank_holder' => 'y', 'webhook_key' => 'k']]);
    Settings::flush();
    eq('970436', Settings::get('bank_bin'), 'BIN sai không được lưu');

    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'status', 'accepting' => '0']]);
    Settings::flush();
    eq('0', Settings::get('accepting'));
});

test('admin: đổi mật khẩu', function () {
    $jar = admin_jar();
    $csrf = csrf_of(req('GET', '/admin/cai-dat', ['jar' => $jar])['body']);
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'password', 'current' => 'sai', 'new' => 'mat-khau-moi-456', 'confirm' => 'mat-khau-moi-456']]);
    eq('bad', Auth::attempt('admin', 'mat-khau-moi-456'));
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'password', 'current' => 'mat-khau-dung-123', 'new' => 'mat-khau-moi-456', 'confirm' => 'mat-khau-moi-456']]);
    eq('ok', Auth::attempt('admin', 'mat-khau-moi-456'));
});
