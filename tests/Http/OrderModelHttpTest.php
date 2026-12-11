<?php
// Giai đoạn 2: báo giá, mã giảm giá, danh mục, sửa đơn, hoàn tiền, in lại, chia sẻ ảnh — qua HTTP thật.
use App\Db;
use App\Orders;
use App\Settings;

require_once __DIR__ . '/../http_lib.php';

function draft_photo(): array
{
    [$tr, $tk] = http_draft();
    $pid = http_upload($tr, $tk, make_jpeg(1800, 1200), 'a.jpg')['json']['photo']['id'];
    return [$tr, $tk, $pid];
}

test('báo giá: giá bậc, số tờ, gợi ý; sai khoá bản nháp → 404', function () {
    [$tr, $tk, $pid] = draft_photo();
    $r = req('POST', "/api/drafts/$tr/quote", ['headers' => ["X-Draft-Token: $tk"], 'json' => ['lines' => [['photo_id' => $pid, 'size_id' => 3, 'qty' => 20], ['photo_id' => $pid, 'size_id' => 4, 'qty' => 1]]]]);
    eq(200, $r['status']);
    eq([4500, 10000], array_column($r['json']['lines'], 'unit'));
    eq(100000, $r['json']['total']);
    eq(8, $r['json']['sheets']);
    eq(['size_id' => 3, 'need' => 30, 'price' => 4000], $r['json']['hint']);
    eq(404, req('POST', "/api/drafts/$tr/quote", ['headers' => ['X-Draft-Token: ' . str_repeat('0', 32)], 'json' => []])['status']);
});

test('mã giảm giá qua báo giá; thử mã sai quá 15 lần / 10 phút bị chặn', function () {
    Db::insert('coupons', ['code' => 'TET', 'kind' => 'amount', 'value' => 3000, 'enabled' => 1, 'created_at' => App\Clock::sql(), 'updated_at' => App\Clock::sql()]);
    [$tr, $tk, $pid] = draft_photo();
    $q = fn (string $code) => req('POST', "/api/drafts/$tr/quote", ['headers' => ["X-Draft-Token: $tk"], 'json' => ['lines' => [['photo_id' => $pid, 'size_id' => 3, 'qty' => 2]], 'coupon' => $code]]);
    $ok = $q('tet');
    eq([true, 3000, 7000], [$ok['json']['coupon']['ok'], $ok['json']['discount'], $ok['json']['total']]);
    for ($i = 0; $i < 15; $i++) {
        eq('not_found', $q('SAI' . $i)['json']['coupon']['reason']);
    }
    eq(429, $q('SAI99')['status']);
    eq(200, $q('TET')['status'], 'mã đúng vẫn dùng được');
    eq(429, req('POST', "/api/drafts/$tr/submit", ['headers' => ["X-Draft-Token: $tk"], 'json' => ['coupon' => 'SAI100']])['status'], 'chốt đơn với mã sai cũng bị giới hạn');
});

test('khung giờ theo số tờ: ngày gần đầy công suất không hiện', function () {
    Settings::set('daily_cap_sheets', '5');
    eq('2026-12-10', req('GET', '/api/slots?sheets=5')['json']['slots'][0]['date']);
    eq([], req('GET', '/api/slots?sheets=6')['json']['slots'], 'cần 6 tờ > 5 tờ/ngày: không ngày nào nhận');
});

test('đơn nhiều khổ qua HTTP: trang theo dõi liệt kê từng dòng, admin thấy tóm tắt', function () {
    [$tr, $tk, $pid] = draft_photo();
    $slot = req('GET', '/api/slots?sheets=2')['json']['slots'][0]['value'];
    $lam = laminate_id();
    $r = req('POST', "/api/drafts/$tr/submit", ['headers' => ["X-Draft-Token: $tk"], 'json' => [
        'lines' => [['photo_id' => $pid, 'size_id' => 3, 'qty' => 2], ['photo_id' => $pid, 'size_id' => 4, 'qty' => 1, 'addons' => [$lam], 'fit' => 'fit']],
        'method' => 'pickup', 'slot' => $slot, 'name' => 'Khách Nhiều Khổ', 'phone' => '0905 333 444',
    ]]);
    eq(200, $r['status'], $r['body']);
    $page = req('GET', "/don/$tr")['body'];
    ok(str_contains($page, "22.000\u{a0}₫"), 'tổng 2×5.000 + 1×(10.000 + 2.000)');
    eq(2, substr_count($page, '<div class="it">'), 'hai dòng');
    ok(str_contains($page, '13×18 × 1') && str_contains($page, 'Ép plastic'));
    $jar = admin_jar();
    ok(str_contains(req('GET', '/admin', ['jar' => $jar])['body'], '2×10×15, 1×13×18'));
    eq('IA-0001', req('GET', "/api/orders/$tr")['json']['code'], 'API trạng thái trả mã đơn cho "Đơn của tôi"');
});

test('phân quyền: nhân viên không vào được Sản phẩm & giá, Mã giảm giá, sửa đơn, hoàn tiền', function () {
    [$tr] = http_order();
    $id = (int) Db::value('SELECT id FROM orders WHERE track_token = ?', [$tr]);
    $jar = admin_jar('nhanvien', 'staff');
    eq(403, req('GET', '/admin/san-pham', ['jar' => $jar])['status']);
    eq(403, req('GET', '/admin/khuyen-mai', ['jar' => $jar])['status']);
    $page = req('GET', "/admin/don/$id", ['jar' => $jar]);
    eq(200, $page['status']);
    ok(!str_contains($page['body'], 'edit-form'), 'nhân viên không thấy form sửa đơn');
    ok(!str_contains($page['body'], '/admin/san-pham'), 'menu không có Sản phẩm & giá');
    $csrf = csrf_of($page['body']);
    eq(403, req('POST', "/admin/don/$id/sua", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'reason' => 'x']])['status']);
    eq(403, req('POST', "/admin/don/$id/hoan-tien", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'amount' => '1000', 'reason' => 'x']])['status']);
    eq(403, req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'types']])['status']);
    eq(403, req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'code' => 'X']])['status']);
    eq(303, req('GET', '/admin/san-pham')['status'], 'chưa đăng nhập → trang đăng nhập');
});

test('admin Sản phẩm & giá: sửa giá, bậc giá, tắt khổ, thêm khổ, khổ mặc định, tên tiếng Anh', function () {
    $jar = admin_jar();
    $page = req('GET', '/admin/san-pham', ['jar' => $jar]);
    eq(200, $page['status']);
    $csrf = csrf_of($page['body']);
    $sizes = [];
    foreach (App\Catalog::sizes(null, false) as $s) {
        $sizes[$s['id']] = ['type' => 'print', 'name' => $s['name'], 'w' => $s['w_mm'], 'h' => $s['h_mm'], 'media' => 1, 'price' => (string) $s['price'], 'tiers' => '', 'sort' => $s['sort'], 'enabled' => '1'];
    }
    $sizes[3]['price'] = '6.000';
    $sizes[3]['tiers'] = '20:5.500, 50:5000';
    $sizes[3]['names'] = ['en' => '4×6 in'];
    unset($sizes[1]['enabled']);
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'sizes', 'size' => $sizes, 'default_size' => '4',
        'new' => ['type' => 'print', 'name' => '3×4', 'w' => '30', 'h' => '40', 'media' => '1', 'price' => '2000', 'tiers' => '']]]);
    App\Catalog::flush();
    Settings::flush();
    eq(6000, (int) Db::value('SELECT price FROM sizes WHERE id = 3'));
    eq([[20, 5500], [50, 5000]], App\Catalog::tiers()[3]);
    eq(0, (int) Db::value('SELECT enabled FROM sizes WHERE id = 1'));
    eq(1, (int) Db::value("SELECT COUNT(*) FROM sizes WHERE name = '3×4' AND w_mm = 30 AND h_mm = 40"));
    eq('4', Settings::get('default_size_id'));
    ok(!str_contains(req('GET', '/')['body'], '>6×9<'), 'khổ đã tắt không hiện cho khách');
    ok(str_contains(req('GET', '/?lang=en')['body'], '4×6 in'), 'tên tiếng Anh');
    ok(str_contains(req('GET', '/')['body'], 'từ 20 tấm: 5.500'), 'trang chủ ghi bậc giá');

    // bậc giá sai: không lưu gì
    $sizes[3]['tiers'] = '20:7000';
    $r = req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'sizes', 'size' => $sizes]]);
    eq(303, $r['status']);
    App\Catalog::flush();
    eq([[20, 5500], [50, 5000]], App\Catalog::tiers()[3], 'bậc đắt hơn giá gốc bị từ chối');

    // ép plastic: đổi giá
    $lam = laminate_id();
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'addons', 'addon' => [$lam => ['name' => 'Ép plastic', 'price' => '3.000', 'types' => ['print'], 'enabled' => '1']]]]);
    eq(3000, (int) Db::value('SELECT price FROM addons WHERE id = ?', [$lam]));
    // giai đoạn 7: mọi loại đã có luồng đặt — bật / tắt từng loại được
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'types', 'type' => ['print' => '1', 'sticker' => '1']]]);
    eq(1, (int) Db::value("SELECT enabled FROM product_types WHERE code = 'sticker'"));
    eq(0, (int) Db::value("SELECT enabled FROM product_types WHERE code = 'polaroid'"));
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'media', 'media' => [1 => ['name' => 'Giấy bóng A4', 'cost' => '3.200', 'stock' => '500', 'warn' => '50', 'enabled' => '1']]]]);
    eq(3200, (int) Db::value('SELECT cost_per_sheet FROM media WHERE id = 1'));
    // tắt loại "In ảnh": khách không đặt được
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'types', 'type' => []]]);
    ok(!str_contains(req('GET', '/')['body'], 'data-testid="cta"'), 'không còn nút đặt in');
});

test('admin Mã giảm giá: tạo, sửa, kiểm dữ liệu, xem lượt dùng', function () {
    $jar = admin_jar();
    $csrf = csrf_of(req('GET', '/admin/khuyen-mai', ['jar' => $jar])['body']);
    $base = ['_csrf' => $csrf, 'code' => 'he2027', 'kind' => 'percent', 'value' => '15', 'max_discount' => '20.000', 'min_subtotal' => '50.000', 'max_uses' => '100', 'max_per_phone' => '1', 'starts_at' => '2026-12-01', 'ends_at' => '2027-01-31', 'enabled' => '1'];
    req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => $base]);
    $c = Db::one("SELECT * FROM coupons WHERE code = 'HE2027'");
    eq([15, 20000, 50000, '2027-01-31 23:59:59'], [(int) $c['value'], (int) $c['max_discount'], (int) $c['min_subtotal'], $c['ends_at']]);
    req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => ['code' => 'TRUNG'] + $base]);
    req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => ['code' => 'TRUNG'] + $base]);
    eq(1, (int) Db::value("SELECT COUNT(*) FROM coupons WHERE code = 'TRUNG'"), 'mã trùng không tạo lần hai');
    req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => ['code' => 'SAI', 'value' => '150'] + $base]);
    eq(0, (int) Db::value("SELECT COUNT(*) FROM coupons WHERE code = 'SAI'"), 'giảm 150% bị từ chối');
    req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => ['id' => $c['id'], 'enabled' => ''] + $base]);
    eq(0, (int) Db::value('SELECT enabled FROM coupons WHERE id = ?', [$c['id']]));
    ok(str_contains(req('GET', '/admin/khuyen-mai', ['jar' => $jar])['body'], 'HE2027'));
});

test('admin sửa đơn và ghi hoàn tiền (chủ tiệm)', function () {
    [$tr] = http_order();
    $id = (int) Db::value('SELECT id FROM orders WHERE track_token = ?', [$tr]);
    App\Payments::record('sepay', 'X1', 10000, 'IA0001');
    $jar = admin_jar();
    $page = req('GET', "/admin/don/$id", ['jar' => $jar]);
    ok(str_contains($page['body'], 'edit-form'));
    $csrf = csrf_of($page['body']);
    $item = Orders::items($id)[0];
    $r = req('POST', "/admin/don/$id/sua", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'reason' => 'Khách đổi khổ',
        'line' => [['item_id' => $item['id'], 'size_id' => 4, 'qty' => 2, 'fit' => 'fill'], ['photo_id' => $item['photo_id'], 'size_id' => 1, 'qty' => 1, 'fit' => 'fill']]]]);
    eq(303, $r['status']);
    $o = Orders::find($id);
    eq(23000, (int) $o['total']);
    eq('1×6×9, 2×13×18', $o['summary'], 'tóm tắt theo thứ tự khổ');
    $track = req('GET', "/don/$tr")['body'];
    ok(str_contains($track, 'data-testid="topup"') && str_contains($track, "13.000\u{a0}₫"), 'khách thấy QR trả thêm 13.000');
    eq('topup', App\Payments::record('sepay', 'X2', 13000, 'IA0001')['result']);
    // giảm bớt → hoàn tiền
    $items = Orders::items($id);
    req('POST', "/admin/don/$id/sua", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'reason' => 'Bỏ 6×9', 'line' => [['item_id' => $items[0]['id'], 'size_id' => 4, 'qty' => 2, 'fit' => 'fill']]]]);
    ok(str_contains(req('GET', "/admin/don/$id", ['jar' => $jar])['body'], 'CẦN HOÀN'));
    req('POST', "/admin/don/$id/hoan-tien", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'amount' => '3.000', 'reason' => 'Bỏ 6×9', 'txn_ref' => 'FT1']]);
    eq(0, Orders::amountDue(Orders::find($id)));
    eq(1, count(Orders::refunds($id)));
});

test('"In lại đơn này" tạo bản nháp mới và mở trang đặt in; bản nháp có sẵn dòng', function () {
    [$tr] = http_order();
    eq(409, req('POST', "/don/$tr/in-lai")['status'], 'đơn chưa trả tiền chưa in lại được');
    App\Payments::record('sepay', 'R1', 10000, 'IA0001');
    ok(str_contains(req('GET', "/don/$tr")['body'], 'data-testid="reorder"'));
    $r = req('POST', "/don/$tr/in-lai");
    eq(303, $r['status']);
    ok(preg_match('#^/dat-in\#nhap=([0-9a-f]{32})\.([0-9a-f]{32})$#', $r['headers']['location'], $m) === 1);
    $d = req('GET', "/api/drafts/{$m[1]}", ['headers' => ["X-Draft-Token: {$m[2]}"]]);
    eq(false, $d['json']['submitted']);
    eq(1, count($d['json']['photos']));
    eq([[3, 2]], array_map(fn ($l) => [$l['size_id'], $l['qty']], $d['json']['lines']));
    eq(404, req('POST', '/don/' . str_repeat('d', 32) . '/in-lai')['status']);
});

test('PWA: manifest có Web Share Target; ảnh chia sẻ vào thẳng bản nháp', function () {
    $mf = req('GET', '/manifest.webmanifest');
    eq(200, $mf['status']);
    $j = json_decode($mf['body'], true);
    eq('/chia-se', $j['share_target']['action']);
    eq('multipart/form-data', $j['share_target']['enctype']);
    $r = req('POST', '/chia-se', ['form' => ['photos[0]' => new CURLFile(make_jpeg(1200, 900), 'image/jpeg', 'a.jpg'), 'photos[1]' => new CURLFile(make_jpeg(900, 1200), 'image/jpeg', 'b.jpg')]]);
    eq(303, $r['status']);
    ok(preg_match('#^/dat-in\#nhap=([0-9a-f]{32})\.([0-9a-f]{32})$#', $r['headers']['location'], $m) === 1);
    $d = req('GET', "/api/drafts/{$m[1]}", ['headers' => ["X-Draft-Token: {$m[2]}"]]);
    eq(['a.jpg', 'b.jpg'], array_column($d['json']['photos'], 'name'));
    $bad = req('POST', '/chia-se', ['form' => ['photos[0]' => new CURLFile(__FILE__, 'image/jpeg', 'x.jpg')]]);
    eq(303, $bad['status'], 'tệp không phải ảnh bị bỏ qua, vẫn mở trang đặt in');
});

test('tải ảnh kèm ngày chụp đọc trong trình duyệt', function () {
    [$tr, $tk] = http_draft();
    $r = req('POST', "/api/drafts/$tr/photos", ['headers' => ["X-Draft-Token: $tk"], 'form' => ['photo' => new CURLFile(make_jpeg(800, 600), 'image/jpeg', 'a.jpg'), 'taken_at' => '2025-07-04 18:30:00']]);
    eq('2025-07-04 18:30:00', $r['json']['photo']['taken']);
    $r = req('POST', "/api/drafts/$tr/photos", ['headers' => ["X-Draft-Token: $tk"], 'form' => ['photo' => new CURLFile(make_jpeg(800, 600), 'image/jpeg', 'b.jpg'), 'taken_at' => "'; DROP TABLE orders; --"]]);
    eq(null, $r['json']['photo']['taken']);
});

test('trang chủ và trang đặt báo giờ đặc biệt hôm nay', function () {
    Db::run("INSERT INTO special_days (day, closed, open_time, close_time, note) VALUES ('2026-12-10', 0, '08:00', '12:00', 'Giờ lễ')");
    ok(str_contains(req('GET', '/')['body'], 'Hôm nay tiệm mở 08:00–12:00. · Giờ lễ'));
    ok(str_contains(req('GET', '/dat-in')['body'], 'Hôm nay tiệm mở 08:00–12:00'));
});
