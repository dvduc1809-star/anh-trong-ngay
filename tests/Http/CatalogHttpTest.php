<?php
// Giai đoạn 2: route báo giá, in lại đơn, chia sẻ ảnh, admin Sản phẩm & giá / Khuyến mãi / Cài đặt theo vai trò.
require_once __DIR__ . '/../http_lib.php';

use App\Db;
use App\Settings;

function cat_draft_with_photo(): array
{
    [$tr, $tk] = http_draft();
    $pid = http_upload($tr, $tk, make_jpeg(1800, 1200))['json']['photo']['id'];
    return [$tr, $tk, $pid];
}

test('báo giá: cần đúng khoá bản nháp; trả giá theo bậc, số tờ, khung giờ', function () {
    [$tr, $tk, $pid] = cat_draft_with_photo();
    $body = ['items' => [['photo_id' => $pid, 'size_id' => 3, 'qty' => 20]], 'method' => 'pickup'];
    eq(404, req('POST', "/api/drafts/$tr/quote", ['headers' => ['X-Draft-Token: ' . str_repeat('0', 32)], 'json' => $body])['status']);
    eq(404, req('POST', '/api/drafts/' . str_repeat('a', 32) . '/quote', ['headers' => ["X-Draft-Token: $tk"], 'json' => $body])['status']);
    $r = req('POST', "/api/drafts/$tr/quote", ['headers' => ["X-Draft-Token: $tk"], 'json' => $body]);
    eq(200, $r['status']);
    eq(90000, $r['json']['quote']['total']);
    eq(7, $r['json']['sheets']);
    ok(count($r['json']['slots']) > 0);
    $bad = req('POST', "/api/drafts/$tr/quote", ['headers' => ["X-Draft-Token: $tk"], 'json' => ['items' => [['photo_id' => $pid, 'size_id' => 999, 'qty' => 1]]]]);
    eq(422, $bad['status']);
    eq('size', $bad['json']['fields']['items']);
});

test('mã giảm giá: thử sai quá 10 lần / 10 phút bị chặn (cả báo giá lẫn chốt đơn)', function () {
    [$tr, $tk, $pid] = cat_draft_with_photo();
    $body = ['items' => [['photo_id' => $pid, 'size_id' => 3, 'qty' => 1]], 'method' => 'pickup'];
    for ($i = 0; $i < 10; $i++) {
        $r = req('POST', "/api/drafts/$tr/quote", ['headers' => ["X-Draft-Token: $tk"], 'json' => $body + ['coupon' => 'SAI' . $i]]);
        eq(200, $r['status']);
        eq('not_found', $r['json']['coupon']['status']);
    }
    eq(429, req('POST', "/api/drafts/$tr/quote", ['headers' => ["X-Draft-Token: $tk"], 'json' => $body + ['coupon' => 'SAI99']])['status']);
    eq(429, req('POST', "/api/drafts/$tr/submit", ['headers' => ["X-Draft-Token: $tk"], 'json' => $body + ['coupon' => 'SAI100']])['status']);
    eq(200, req('POST', "/api/drafts/$tr/quote", ['headers' => ["X-Draft-Token: $tk"], 'json' => $body])['status'], 'không dùng mã thì vẫn báo giá được');
});

test('báo giá cho đơn đã chốt → 409', function () {
    [$tr, $tk] = http_order();
    eq(409, req('POST', "/api/drafts/$tr/quote", ['headers' => ["X-Draft-Token: $tk"], 'json' => []])['status']);
});

test('In lại đơn: chỉ với link theo dõi đúng; bản nháp mới có khoá mới; ảnh đã xoá thì 410', function () {
    [$tr] = http_order();
    eq(404, req('POST', '/api/orders/' . str_repeat('d', 32) . '/reorder')['status']);
    $r = req('POST', "/api/orders/$tr/reorder");
    eq(201, $r['status']);
    ok(preg_match('/^[0-9a-f]{32}$/', $r['json']['track']) === 1 && $r['json']['track'] !== $tr);
    eq(1, count($r['json']['photos']));
    eq([3, 2], [$r['json']['items'][0]['size_id'], $r['json']['items'][0]['qty']]);
    $nt = $r['json']['track'];
    $tk = $r['json']['token'];
    eq(200, req('GET', "/api/drafts/$nt", ['headers' => ["X-Draft-Token: $tk"]])['status']);
    eq(404, req('POST', "/api/orders/$nt/reorder")['status'], 'bản nháp không in lại được');
    Db::run("UPDATE order_photos SET file = '' WHERE order_id = (SELECT id FROM orders WHERE track_token = ?)", [$tr]);
    eq(410, req('POST', "/api/orders/$tr/reorder")['status']);
    ok(!str_contains(req('GET', "/don/$tr")['body'], 'data-testid="reorder"'), 'ẩn nút khi ảnh đã xoá');
});

test('chia sẻ ảnh khi chưa có service worker: về trang đặt in; manifest có share_target', function () {
    $r = req('POST', '/chia-se', ['form' => ['x' => '1']]);
    eq(303, $r['status']);
    eq('/dat-in', $r['headers']['location']);
    $m = json_decode((string) file_get_contents(APP_ROOT . '/public/manifest.webmanifest'), true);
    eq('/chia-se', $m['share_target']['action']);
    ok(str_contains(req('GET', '/')['body'], 'rel="manifest"'));
});

test('trang chủ: bậc giá, giá ép plastic từ tuỳ chọn thêm, thông báo ngày nghỉ', function () {
    $home = req('GET', '/')['body'];
    ok(str_contains($home, 'từ 20 tấm: 4.500'));
    ok(str_contains($home, '+2.000'));
    Db::insert('special_days', ['day' => '2026-12-10', 'closed' => 1, 'note' => 'Nghỉ giỗ tổ']);
    $home = req('GET', '/')['body'];
    ok(str_contains($home, 'data-testid="today-notice"') && str_contains($home, 'Nghỉ giỗ tổ'));
    ok(str_contains(req('GET', '/dat-in')['body'], 'Nghỉ giỗ tổ'));
});

test('admin Sản phẩm & giá, Khuyến mãi, Cài đặt: khách phải đăng nhập, nhân viên bị chặn (403), chủ tiệm vào được', function () {
    foreach (['/admin/san-pham', '/admin/khuyen-mai', '/admin/cai-dat'] as $p) {
        $g = req('GET', $p);
        eq(303, $g['status'], "$p khách");
    }
    $staff = admin_jar('nhanvien', 'staff');
    foreach (['/admin/san-pham', '/admin/khuyen-mai', '/admin/cai-dat'] as $p) {
        eq(403, req('GET', $p, ['jar' => $staff])['status'], "$p nhân viên");
    }
    $csrf = csrf_of(req('GET', '/admin', ['jar' => $staff])['body']);
    eq(403, req('POST', '/admin/san-pham', ['jar' => $staff, 'form' => ['_csrf' => $csrf, 'section' => 'types', 'enabled' => []]])['status']);
    eq(403, req('POST', '/admin/khuyen-mai', ['jar' => $staff, 'form' => ['_csrf' => $csrf, 'code' => 'HACK', 'kind' => 'percent', 'value' => '100', 'enabled' => '1']])['status']);
    eq(403, req('POST', '/admin/cai-dat', ['jar' => $staff, 'form' => ['_csrf' => $csrf, 'section' => 'status', 'accepting' => '0']])['status']);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM coupons'));
    eq('1', Settings::get('accepting'));
    ok(!str_contains(req('GET', '/admin', ['jar' => $staff])['body'], 'href="/admin/san-pham"'), 'nhân viên không thấy menu giá');
    $owner = admin_jar();
    foreach (['/admin/san-pham', '/admin/khuyen-mai', '/admin/cai-dat'] as $p) {
        eq(200, req('GET', $p, ['jar' => $owner])['status'], "$p chủ tiệm");
    }
});

test('admin Khuyến mãi: tạo, sửa, kiểm lỗi; trang hiện lượt dùng và doanh thu', function () {
    $jar = admin_jar();
    $csrf = csrf_of(req('GET', '/admin/khuyen-mai', ['jar' => $jar])['body']);
    $base = ['_csrf' => $csrf, 'code' => 'chao-xuan', 'kind' => 'percent', 'value' => '15', 'max_discount' => '20.000', 'min_subtotal' => '0',
        'starts_at' => '2026-12-01T00:00', 'ends_at' => '2027-01-31T23:59', 'max_uses' => '100', 'per_phone' => '1', 'enabled' => '1'];
    req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => $base]);
    $c = Db::one("SELECT * FROM coupons WHERE code = 'CHAO-XUAN'");
    ok($c !== null);
    eq([15, 20000, 100, 1, '2027-01-31 23:59:00'], [(int) $c['value'], (int) $c['max_discount'], (int) $c['max_uses'], (int) $c['per_phone'], $c['ends_at']]);
    req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => ['code' => 'CHAO-XUAN', 'value' => '150'] + $base]);
    eq(1, (int) Db::value('SELECT COUNT(*) FROM coupons'), 'trùng mã / % > 100 không lưu');
    req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => ['id' => $c['id'], 'enabled' => ''] + $base]);
    eq(0, (int) Db::value('SELECT enabled FROM coupons WHERE id = ?', [$c['id']]));
    Db::run('UPDATE coupons SET enabled = 1 WHERE id = ?', [$c['id']]);
    $o = make_order(['coupon' => 'chao-xuan', 'photos' => []]);
    eq(750, (int) $o['discount']);
    App\Orders::transition((int) $o['id'], 'paid', 'test');
    $page = req('GET', '/admin/khuyen-mai', ['jar' => $jar])['body'];
    ok(str_contains($page, '1 / 100') && str_contains($page, '4.250'), 'lượt dùng và doanh thu');
});

test('admin Sản phẩm & giá: bậc giá sai định dạng hoặc cao hơn giá gốc không lưu; tắt loại sản phẩm', function () {
    $jar = admin_jar();
    $csrf = csrf_of(req('GET', '/admin/san-pham', ['jar' => $jar])['body']);
    $row = ['name' => '10×15', 'price' => '5.000', 'enabled' => '1', 'media_id' => '1', 'sort' => '3'];
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'sizes', 'size' => [3 => $row + ['tiers' => 'hai mươi tấm']]]]);
    eq(2, count(App\Catalog::tiers()[3]), 'giữ bậc cũ');
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'sizes', 'size' => [3 => $row + ['tiers' => '20:6000']]]]);
    eq(4500, App\Catalog::tiers()[3][0]['unit_price']);
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'sizes', 'size' => [3 => $row + ['tiers' => '50 : 4.000; 20=4.500', 'names' => ['en' => '4×6 in', 'zh' => '6寸']]]]]);
    eq([[20, 4500], [50, 4000]], array_map(fn ($t) => [$t['min_qty'], $t['unit_price']], App\Catalog::tiers()[3]));
    eq('6寸', App\Catalog::name((string) Db::value('SELECT names FROM sizes WHERE id = 3'), 'zh'));
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'types', 'enabled' => ['id_photo']]]);
    eq(0, (int) Db::value("SELECT enabled FROM product_types WHERE code = 'print'"));
    eq(0, (int) Db::value("SELECT enabled FROM product_types WHERE code = 'id_photo'"), 'loại chưa làm xong không bật được');
    ok(!str_contains(req('GET', '/dat-in')['body'], '10×15'), 'tắt In ảnh thì trang đặt không còn khổ in');
    eq([[20, 4500]], App\Controllers\AdminCatalog::parseTiers('20:4500'));
    eq(null, App\Controllers\AdminCatalog::parseTiers('x'));
    eq(null, App\Controllers\AdminCatalog::parseTiers('1:100'), 'bậc từ 1 tấm vô nghĩa');
});

test('cài đặt: ngày đặc biệt, thông số ghép khổ (phần tràn ≤ nửa khe cắt), link đánh giá', function () {
    $jar = admin_jar();
    $csrf = csrf_of(req('GET', '/admin/cai-dat', ['jar' => $jar])['body']);
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'special', 'day' => '2027-02-10', 'closed' => '1', 'note' => 'Tết']]);
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'special', 'day' => '2026-12-24', 'sp_open' => '9:00', 'sp_close' => '23:00']]);
    eq(2, (int) Db::value('SELECT COUNT(*) FROM special_days'));
    eq(['09:00', '23:00', null], array_values(Db::one("SELECT open_time, close_time, cutoff_time FROM special_days WHERE day = '2026-12-24'")));
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'special', 'day' => '2026-02-30', 'closed' => '1']]);
    eq(2, (int) Db::value('SELECT COUNT(*) FROM special_days'), 'ngày không có thật');
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'special', 'delete' => ['2027-02-10']]]);
    eq(1, (int) Db::value('SELECT COUNT(*) FROM special_days'));
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'imposition', 'imp_margin' => '4', 'imp_label' => '6', 'imp_gutter' => '2', 'imp_bleed' => '1,5']]);
    Settings::flush();
    eq('3', Settings::get('imp_margin'), 'phần tràn 1,5 > nửa khe 2 → không lưu');
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'imposition', 'imp_margin' => '4', 'imp_label' => '6', 'imp_gutter' => '2,5', 'imp_bleed' => '1']]);
    Settings::flush();
    eq(['4', '6', '2.5', '1'], [Settings::get('imp_margin'), Settings::get('imp_label'), Settings::get('imp_gutter'), Settings::get('imp_bleed')]);
    $n = App\Imposition::perSheet(100, 150, App\Catalog::impositionSpec());
    eq(2, $n, 'lề 4 + khe 2,5: hai tấm 10×15 nằm ngang hàng không còn vừa (204,5 > 202 mm)');
    ok(str_contains(req('GET', '/admin/cai-dat', ['jar' => $jar])['body'], "10×15 $n tấm"));
    req('POST', '/admin/cai-dat', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'shop', 'shop_name' => 'Ảnh Trong Ngày', 'review_url' => 'http://x']]);
    Settings::flush();
    eq('', Settings::get('review_url'), 'link không https bị từ chối');
});
