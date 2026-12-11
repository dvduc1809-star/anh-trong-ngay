<?php
use App\Db;
use App\Orders;

require_once __DIR__ . '/../http_lib.php';

/** Đơn nhiều dòng qua HTTP: 2 ảnh, ảnh 1 có hai khổ. */
function http_multi(array $extra = []): array
{
    [$tr, $tk] = http_draft();
    $a = http_upload($tr, $tk, make_jpeg(1800, 1200))['json']['photo']['id'];
    $b = http_upload($tr, $tk, make_jpeg(1200, 1800))['json']['photo']['id'];
    $slots = req('GET', '/api/slots?mix=3:3,4:1')['json'];
    $r = req('POST', "/api/drafts/$tr/submit", ['headers' => ["X-Draft-Token: $tk"], 'json' => $extra + [
        'items' => [
            ['photo_id' => $a, 'size_id' => 3, 'qty' => 2, 'addons' => [1], 'crop' => ['x' => 0, 'y' => 0, 'w' => 50, 'h' => 50]],
            ['photo_id' => $a, 'size_id' => 4, 'qty' => 1, 'fit_mode' => 'fit'],
            ['photo_id' => $b, 'size_id' => 3, 'qty' => 1],
        ],
        'method' => 'pickup', 'slot' => $slots['slots'][0]['value'], 'name' => 'Khách Nhiều Khổ', 'phone' => '0905 222 333',
    ]]);
    return [$tr, $tk, $r];
}

test('API khung giờ ước tính số tờ theo tổ hợp khổ', function () {
    eq(1, req('GET', '/api/slots?mix=3:3')['json']['sheets']);
    eq(2, req('GET', '/api/slots?mix=3:3,4:1')['json']['sheets']);
    eq(1, req('GET', '/api/slots?mix=6:1')['json']['sheets'], 'A4 một tờ');
    eq(1, req('GET', '/api/slots?mix=999:5,abc')['json']['sheets'], 'dữ liệu lạ bị bỏ qua');
});

test('đặt đơn nhiều dòng qua HTTP, máy chủ tự tính tiền (không tin số liệu gửi lên)', function () {
    [$tr, , $r] = http_multi(['total' => 1, 'unit_price' => 1]);
    eq(200, $r['status'], $r['body']);
    $o = Orders::byTrack($tr);
    eq(3 * 5000 + 2 * 2000 + 10000, (int) $o['total']);
    $page = req('GET', "/don/$tr")['body'];
    ok(str_contains($page, '29.000đ'));
    ok(str_contains($page, '2 × 10×15') && str_contains($page, '1 × 13×18'), 'trang theo dõi liệt kê các dòng');
});

test('thử mã giảm giá: hợp lệ, sai, chưa đủ giá trị; có giới hạn số lần thử', function () {
    Db::insert('coupons', ['code' => 'GIAM10', 'kind' => 'percent', 'value' => 10, 'min_subtotal' => 0, 'created_at' => App\Clock::sql()]);
    Db::insert('coupons', ['code' => 'LON', 'kind' => 'amount', 'value' => 5000, 'min_subtotal' => 100000, 'created_at' => App\Clock::sql()]);
    $items = [['size_id' => 3, 'qty' => 4, 'addons' => [1]]];
    $ok = req('POST', '/api/coupon', ['json' => ['code' => 'giam10', 'items' => $items]])['json'];
    eq([true, 'GIAM10', 2800], [$ok['valid'], $ok['code'], $ok['discount']]);
    eq('not_found', req('POST', '/api/coupon', ['json' => ['code' => 'SAIMA', 'items' => $items]])['json']['error']);
    $min = req('POST', '/api/coupon', ['json' => ['code' => 'LON', 'items' => $items]])['json'];
    eq(['min_subtotal', 100000], [$min['error'], $min['min']]);
    for ($i = 0; $i < 20; $i++) {
        req('POST', '/api/coupon', ['json' => ['code' => 'X' . $i, 'items' => $items]]);
    }
    eq(429, req('POST', '/api/coupon', ['json' => ['code' => 'GIAM10', 'items' => $items]])['status']);
});

test('chốt đơn với mã giảm giá; mã sai trả lỗi trường coupon', function () {
    Db::insert('coupons', ['code' => 'GIAM10', 'kind' => 'percent', 'value' => 10, 'created_at' => App\Clock::sql()]);
    [$tr, , $r] = http_multi(['coupon' => 'GIAM10']);
    eq(200, $r['status']);
    eq(26100, (int) Orders::byTrack($tr)['total']);
    ok(str_contains(req('GET', "/don/$tr")['body'], 'GIẢM GIÁ · GIAM10'));
    [, , $bad] = http_multi(['coupon' => 'KHONGCO']);
    eq(422, $bad['status']);
    eq('not_found', $bad['json']['fields']['coupon']);
});

test('phân quyền: Sản phẩm & giá, Khuyến mãi, sửa đơn, hoàn tiền chỉ chủ tiệm', function () {
    [$tr] = http_multi();
    $id = (int) Orders::byTrack($tr)['id'];
    $routes = [['GET', '/admin/san-pham'], ['GET', '/admin/khuyen-mai'], ['POST', '/admin/san-pham'], ['POST', '/admin/khuyen-mai'], ['POST', "/admin/don/$id/sua-dong"], ['POST', "/admin/don/$id/tien"]];
    foreach ($routes as [$m, $p]) {
        eq(303, req($m, $p)['status'], "khách vãng lai $m $p → đăng nhập");
    }
    $staff = admin_jar('nhanvien', 'staff');
    $csrf = csrf_of(req('GET', '/admin', ['jar' => $staff])['body']);
    foreach ($routes as [$m, $p]) {
        eq(403, req($m, $p, ['jar' => $staff, 'form' => ['_csrf' => $csrf, 'section' => 'types']])['status'], "nhân viên $m $p");
    }
    ok(!str_contains(req('GET', '/admin', ['jar' => $staff])['body'], '/admin/san-pham'), 'nhân viên không thấy menu giá');
    $owner = admin_jar();
    eq(200, req('GET', '/admin/san-pham', ['jar' => $owner])['status']);
    eq(200, req('GET', '/admin/khuyen-mai', ['jar' => $owner])['status']);
    // thiếu CSRF
    req('POST', '/admin/san-pham', ['jar' => $owner, 'form' => ['section' => 'types', 'type' => []]]);
    eq(1, (int) Db::value("SELECT enabled FROM product_types WHERE code = 'print'"));
});

test('admin tạo / sửa / tắt mã giảm giá; dữ liệu sai không lưu', function () {
    $jar = admin_jar();
    $csrf = csrf_of(req('GET', '/admin/khuyen-mai', ['jar' => $jar])['body']);
    req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'code' => 'tet 2027', 'kind' => 'percent', 'value' => '15', 'max_discount' => '20.000', 'min_subtotal' => '50.000',
        'max_uses' => '100', 'max_per_phone' => '1', 'starts_at' => '2026-12-01T00:00', 'ends_at' => '2027-02-28', 'sizes' => [3 => '1'], 'enabled' => '1']]);
    $c = Db::one("SELECT * FROM coupons WHERE code = 'TET2027'");
    ok($c !== null, 'mã được chuẩn hoá');
    eq([15, 20000, 50000, '3', '2027-02-28 23:59:59'], [(int) $c['value'], (int) $c['max_discount'], (int) $c['min_subtotal'], $c['size_ids'], $c['ends_at']]);
    req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'code' => 'SAI', 'kind' => 'percent', 'value' => '150']]);
    eq(0, (int) Db::value("SELECT COUNT(*) FROM coupons WHERE code = 'SAI'"), '% > 100 không lưu');
    req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'code' => 'TET2027', 'kind' => 'amount', 'value' => '1000']]);
    eq(1, (int) Db::value('SELECT COUNT(*) FROM coupons'), 'không trùng mã');
    req('POST', '/admin/khuyen-mai', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'toggle', 'id' => $c['id']]]);
    eq(0, (int) Db::value('SELECT enabled FROM coupons WHERE id = ?', [$c['id']]));
    $page = req('GET', '/admin/khuyen-mai?sua=' . $c['id'], ['jar' => $jar])['body'];
    ok(str_contains($page, 'Sửa mã TET2027'));
});

test('admin sửa dòng đơn đã trả tiền → khách thấy khoản cần chuyển thêm kèm QR; ghi nhận hoàn tiền', function () {
    [$tr] = http_multi();
    $o = Orders::byTrack($tr);
    $id = (int) $o['id'];
    App\Payments::webhook(['id' => 5501, 'transferType' => 'in', 'accountNumber' => '1234567890', 'transferAmount' => (int) $o['total'], 'content' => $o['code']], 'Apikey k-test-123');
    $jar = admin_jar();
    $page = req('GET', "/admin/don/$id", ['jar' => $jar])['body'];
    eq(3, substr_count($page, 'data-testid="item"'));
    $csrf = csrf_of($page);
    $item = (int) Orders::items($id)[2]['id'];
    req('POST', "/admin/don/$id/sua-dong", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'item' => $item, 'size_id' => 5, 'qty' => 1, 'reason' => '']]);
    eq('10×15', Orders::items($id)[2]['size_name'], 'thiếu lý do thì không sửa');
    req('POST', "/admin/don/$id/sua-dong", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'item' => $item, 'size_id' => 5, 'qty' => 1, 'reason' => 'Khách đổi sang 15×21']]);
    eq('15×21', Orders::items($id)[2]['size_name']);
    $due = Orders::amountDue(Orders::find($id));
    ok($due > 0);
    $track = req('GET', "/don/$tr")['body'];
    ok(str_contains($track, 'data-testid="due"') && str_contains($track, 'data-payload="000201'), 'trang theo dõi có khoản cần chuyển thêm và mã QR');
    req('POST', "/admin/don/$id/tien", ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'action' => 'refund', 'amount' => '5.000', 'reason' => 'Tặng khách', 'ref' => 'FT9']]);
    eq(1, (int) Db::value("SELECT COUNT(*) FROM order_adjustments WHERE order_id = ? AND kind = 'refund' AND status = 'done' AND amount = 5000", [$id]));
});
