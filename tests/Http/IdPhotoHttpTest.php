<?php
// Giai đoạn 6 (SPEC 4, 14, 17): đường dữ liệu ảnh thẻ qua HTTP — khách (sai khoá, sai mẫu, sai kích thước, tính năng tắt),
// admin (chưa đăng nhập, nhân viên, chủ tiệm, CSRF, đơn đã in), trang chủ / trang đặt in.
use App\Db;
use App\IdPhoto;

require_once __DIR__ . '/../http_lib.php';

/** Mẫu theo tên, dạng IdPhoto::preset. */
function hid_preset(string $name = 'Ảnh thẻ 3×4'): array
{
    return IdPhoto::preset(Db::one("SELECT * FROM sizes WHERE product_type = 'id_photo' AND name = ?", [$name]), 'vi');
}

/** Ảnh đã xử lý giả đúng (hoặc lệch $dw px) điểm ảnh của mẫu. */
function hid_processed(array $p, int $dw = 0, string $bg = '#ffffff'): string
{
    [$W, $H] = IdPhoto::outPx($p);
    $im = imagecreatetruecolor($W + $dw, $H);
    [$r, $g, $b] = sscanf($bg, '#%02x%02x%02x');
    imagefill($im, 0, 0, imagecolorallocate($im, $r, $g, $b));
    imagefilledellipse($im, intdiv($W, 2), intdiv($H, 3), intdiv($W, 2), intdiv($H, 2), imagecolorallocate($im, 60, 40, 30));
    $path = tempnam(sys_get_temp_dir(), 'hid') . '.jpg';
    imagejpeg($im, $path, 92);
    return $path;
}

function hid_upload(string $tr, string $tk, array $p, array $over = []): array
{
    $form = $over + [
        'original' => new CURLFile(make_jpeg(1200, 1600), 'image/jpeg', 'chan-dung.jpg'),
        'processed' => new CURLFile(hid_processed($p), 'image/jpeg', 'anh-the.jpg'),
        'preset' => (string) $p['id'],
        'params' => json_encode(['t' => IdPhoto::defaultTransform(1200, 1600, $p), 'bg' => '#ffffff', 'mode' => 'manual', 'feather' => 3, 'checks' => ['no_face']]),
    ];
    return req('POST', "/api/drafts/$tr/id-photos", ['headers' => ["X-Draft-Token: $tk"], 'form' => $form]);
}

test('khách tải ảnh thẻ: sai khoá 404, mẫu sai 422, ảnh ra sai kích thước 422 (không để lại tệp), tham số sai 422, đúng 201', function () {
    [$tr, $tk] = http_draft();
    $p = hid_preset();
    eq(404, hid_upload($tr, str_repeat('0', 32), $p)['status']);
    eq('invalid_preset', hid_upload($tr, $tk, $p, ['preset' => '3'])['json']['error'], 'khổ in thường không phải mẫu ảnh thẻ');
    $before = count(glob(App\Config::storage('uploads') . '/*.jpg') ?: []);
    $bad = hid_upload($tr, $tk, $p, ['processed' => new CURLFile(hid_processed($p, 40), 'image/jpeg', 'x.jpg')]);
    eq([422, 'id_size_mismatch'], [$bad['status'], $bad['json']['error']]);
    eq('invalid_params', hid_upload($tr, $tk, $p, ['params' => '{"t":{"cx":1}}'])['json']['error']);
    eq(415, hid_upload($tr, $tk, $p, ['processed' => new CURLFile(__FILE__, 'image/jpeg', 'gia.jpg')])['status'], 'tệp giả ảnh');
    eq($before, count(glob(App\Config::storage('uploads') . '/*.jpg') ?: []), 'không để lại tệp khi lỗi');
    eq(400, req('POST', "/api/drafts/$tr/id-photos", ['headers' => ["X-Draft-Token: $tk"], 'form' => ['preset' => (string) $p['id'], 'x' => '1']])['status']);
    $ok = hid_upload($tr, $tk, $p);
    eq(201, $ok['status'], $ok['body']);
    $j = $ok['json']['id'];
    eq([$p['id'], '#ffffff', 'manual', ['no_face']], [$j['preset'], $j['bg'], $j['mode'], $j['checks']]);
    // bản nháp: ảnh thẻ trả riêng, không lẫn vào danh sách ảnh in thường
    $d = req('GET', "/api/drafts/$tr", ['headers' => ["X-Draft-Token: $tk"]])['json'];
    eq([], $d['photos']);
    eq([$j['id']], array_column($d['ids'], 'id'));
});

test('ảnh gốc đầy đủ của bản nháp chỉ lấy được bằng khoá bản nháp (IDOR)', function () {
    [$tr, $tk] = http_draft();
    $j = hid_upload($tr, $tk, hid_preset())['json']['id'];
    eq(404, req('GET', "/api/drafts/$tr/photos/{$j['src']}/file")['status']);
    eq(404, req('GET', "/api/drafts/$tr/photos/{$j['src']}/file", ['headers' => ['X-Draft-Token: ' . str_repeat('a', 32)]])['status']);
    [$tr2, $tk2] = http_draft();
    eq(404, req('GET', "/api/drafts/$tr2/photos/{$j['src']}/file", ['headers' => ["X-Draft-Token: $tk2"]])['status'], 'ảnh của bản nháp khác');
    $r = req('GET', "/api/drafts/$tr/photos/{$j['src']}/file", ['headers' => ["X-Draft-Token: $tk"]]);
    eq(200, $r['status']);
    eq('image/jpeg', $r['headers']['content-type']);
    eq([1200, 1600], array_slice(getimagesizefromstring($r['body']) ?: [], 0, 2));
});

test('chỉnh lại (replace), xoá cặp ảnh thẻ, chốt đơn chỉ có ảnh thẻ; báo giá tính theo bộ', function () {
    [$tr, $tk] = http_draft();
    $p = hid_preset();
    $a = hid_upload($tr, $tk, $p)['json']['id'];
    eq(404, hid_upload($tr, $tk, $p, ['replace' => '999999'])['status']);
    $b = hid_upload($tr, $tk, $p, ['replace' => (string) $a['id']])['json']['id'];
    eq(2, (int) Db::value('SELECT COUNT(*) FROM order_photos'));
    $c = hid_upload($tr, $tk, $p)['json']['id'];
    eq(200, req('DELETE', "/api/drafts/$tr/photos/{$c['id']}", ['headers' => ["X-Draft-Token: $tk"]])['status']);
    eq(2, (int) Db::value('SELECT COUNT(*) FROM order_photos'), 'xoá ảnh đã xử lý xoá luôn ảnh gốc');
    $lines = [['photo_id' => $b['id'], 'size_id' => $p['id'], 'qty' => 3, 'addons' => [laminate_id()]]];
    $q = req('POST', "/api/drafts/$tr/quote", ['headers' => ["X-Draft-Token: $tk"], 'json' => ['lines' => $lines]])['json'];
    eq([[30000, 2000, 96000]], array_map(fn ($l) => [$l['unit'], $l['addon_unit'], $l['total']], $q['lines']));
    eq(1, $q['sheets'], '24 tấm 3×4 vừa một tờ (một tờ A4 xếp được 42 tấm, SPEC 8.3)');
    $slot = req('GET', '/api/slots?sheets=1')['json']['slots'][0]['value'];
    $r = req('POST', "/api/drafts/$tr/submit", ['headers' => ["X-Draft-Token: $tk"], 'json' => [
        'lines' => $lines, 'method' => 'pickup', 'slot' => $slot, 'name' => 'Khách Ảnh Thẻ', 'phone' => '0905 222 333',
    ]]);
    eq(200, $r['status'], $r['body']);
    $o = Db::one('SELECT * FROM orders WHERE track_token = ?', [$tr]);
    eq(['pending', 96000, '3×Ảnh thẻ 3×4'], [$o['status'], (int) $o['total'], $o['summary']]);
    eq(2, (int) Db::value('SELECT COUNT(*) FROM order_photos WHERE order_id = ?', [$o['id']]), 'giữ cả ảnh gốc');
    $page = req('GET', "/don/$tr");
    ok(str_contains($page['body'], 'ẢNH THẺ · 8 TẤM/BỘ'), 'trang theo dõi ghi số tấm mỗi bộ');
    eq(409, hid_upload($tr, $tk, $p)['status'], 'đơn đã chốt không thêm ảnh');
});

test('tắt loại "Ảnh thẻ": trang đặt không có mẫu, API từ chối, trang chủ ẩn mục ảnh thẻ', function () {
    $home = req('GET', '/');
    ok(str_contains($home['body'], 'data-testid="home-id"'), 'trang chủ có bảng giá ảnh thẻ');
    ok(str_contains(req('GET', '/dat-in')['body'], 'Visa Trung Quốc 33×48'), 'trang đặt có mẫu');
    Db::run("UPDATE product_types SET enabled = 0 WHERE code = 'id_photo'");
    ok(!str_contains(req('GET', '/')['body'], 'data-testid="home-id"'));
    $order = req('GET', '/dat-in')['body'];
    preg_match('/data-boot="([^"]+)"/', $order, $m);
    eq([], json_decode(html_entity_decode($m[1]), true)['idPresets']);
    [$tr, $tk] = http_draft();
    eq('invalid_preset', hid_upload($tr, $tk, hid_preset())['json']['error']);
});

test('trang đặt bằng tiếng Trung: tên mẫu, lưu ý và chuỗi công cụ theo ngôn ngữ khách', function () {
    $html = req('GET', '/dat-in?lang=zh')['body'];
    preg_match('/data-boot="([^"]+)"/', $html, $m);
    $b = json_decode(html_entity_decode($m[1]), true);
    eq('中国签证 33×48', $b['idPresets'][3]['name']);
    ok(str_contains($b['idPresets'][3]['note'], '签证'), 'lưu ý tiếng Trung');
    eq('制作证件照', $b['i18n']['id_open']);
    eq(['landmarks', 'segment'], array_keys($b['idAi']));
});

/** Đơn chỉ có ảnh thẻ, đã trả tiền; trả về [mã đơn, id dòng]. */
function hid_paid_order(): array
{
    [$tr, $tk] = http_draft();
    $p = hid_preset();
    $j = hid_upload($tr, $tk, $p)['json']['id'];
    $slot = req('GET', '/api/slots?sheets=1')['json']['slots'][0]['value'];
    $r = req('POST', "/api/drafts/$tr/submit", ['headers' => ["X-Draft-Token: $tk"], 'json' => [
        'lines' => [['photo_id' => $j['id'], 'size_id' => $p['id'], 'qty' => 1]], 'method' => 'pickup', 'slot' => $slot, 'name' => 'Khách', 'phone' => '0905 222 444',
    ]]);
    eq(200, $r['status']);
    $o = Db::one('SELECT * FROM orders WHERE track_token = ?', [$tr]);
    App\Orders::transition((int) $o['id'], 'paid', 'test');
    return [(int) $o['id'], (int) Db::value('SELECT id FROM order_items WHERE order_id = ?', [$o['id']])];
}

test('admin chỉnh ảnh thẻ: chưa đăng nhập bị chuyển, nhân viên và chủ tiệm xem / lưu được, CSRF, sai kích thước, dòng không phải ảnh thẻ', function () {
    [$oid, $item] = hid_paid_order();
    eq(303, req('GET', "/admin/dong/$item/anh-the")['status']);
    eq(303, req('POST', "/admin/dong/$item/anh-the")['status']);
    $staff = admin_jar('nhanvien', 'staff');
    $page = req('GET', "/admin/dong/$item/anh-the", ['jar' => $staff]);
    eq(200, $page['status']);
    ok(str_contains($page['body'], 'data-testid="id-pair"') && str_contains($page['body'], 'data-testid="admin-id-tool"'));
    $detail = req('GET', "/admin/don/$oid", ['jar' => $staff])['body'];
    ok(str_contains($detail, 'data-testid="item-id"') && str_contains($detail, 'Xem / chỉnh lại ảnh thẻ'), 'trang đơn có ô ảnh thẻ');
    $csrf = csrf_of($page['body']) ?: (preg_match('/&quot;csrf&quot;:&quot;([0-9a-f]+)&quot;/', $page['body'], $mm) ? $mm[1] : '');
    ok($csrf !== '', 'có mã CSRF');
    $p = hid_preset();
    $params = json_encode(['t' => IdPhoto::defaultTransform(1200, 1600, $p), 'bg' => '#3f7fcf', 'mode' => 'manual']);
    eq(303, req('POST', "/admin/dong/$item/anh-the", ['jar' => $staff, 'form' => ['processed' => new CURLFile(hid_processed($p), 'image/jpeg', 'a.jpg'), 'params' => $params]])['status']);
    $bad = req('POST', "/admin/dong/$item/anh-the", ['jar' => $staff, 'form' => ['_csrf' => $csrf, 'processed' => new CURLFile(hid_processed($p, 30), 'image/jpeg', 'a.jpg'), 'params' => $params]]);
    eq([422, 'id_size_mismatch'], [$bad['status'], $bad['json']['error']], 'lỗi trả JSON cho công cụ');
    $ok = req('POST', "/admin/dong/$item/anh-the", ['jar' => $staff, 'form' => ['_csrf' => $csrf, 'processed' => new CURLFile(hid_processed($p, 0, '#3f7fcf'), 'image/jpeg', 'a.jpg'), 'params' => $params]]);
    eq(200, $ok['status'], $ok['body']);
    eq("/admin/don/$oid", $ok['json']['back']);
    $meta = IdPhoto::meta(Db::one("SELECT * FROM order_photos WHERE kind = 'id_out' AND order_id = ?", [$oid]));
    eq('#3f7fcf', $meta['bg']);
    ok((bool) Db::value("SELECT COUNT(*) FROM order_events WHERE order_id = ? AND actor = 'nhanvien' AND note LIKE 'Chỉnh lại ảnh thẻ%'", [$oid]));
    // tờ đã in → 409
    $sheets = App\PrintFiles::plan(App\Orders::find($oid));
    App\PrintFiles::setStatus((int) $sheets[0]['id'], 'printed', 'test');
    $owner = admin_jar();
    $page2 = req('GET', "/admin/dong/$item/anh-the", ['jar' => $owner]);
    eq(200, $page2['status']);
    ok(!str_contains($page2['body'], 'data-testid="admin-id-tool"'), 'không còn công cụ chỉnh');
    preg_match('/name="_csrf" value="([^"]+)"/', req('GET', '/admin', ['jar' => $owner])['body'], $m2);
    $no = req('POST', "/admin/dong/$item/anh-the", ['jar' => $owner, 'form' => ['_csrf' => $m2[1], 'processed' => new CURLFile(hid_processed($p), 'image/jpeg', 'a.jpg'), 'params' => $params]]);
    eq([409, 'not_editable'], [$no['status'], $no['json']['error']]);
    // dòng in thường
    http_order();
    $printItem = (int) Db::value("SELECT id FROM order_items WHERE product_type = 'print' LIMIT 1");
    eq(404, req('GET', "/admin/dong/$printItem/anh-the", ['jar' => $owner])['status']);
});

test('admin Sản phẩm & giá › Mẫu ảnh thẻ: nhân viên 403; chủ tiệm sửa, thêm mẫu; giá trị sai báo lỗi, không lưu', function () {
    $staff = admin_jar('nv2', 'staff');
    eq(403, req('GET', '/admin/san-pham', ['jar' => $staff])['status']);
    $owner = admin_jar();
    $page = req('GET', '/admin/san-pham', ['jar' => $owner]);
    eq(200, $page['status']);
    ok(str_contains($page['body'], 'CẦN CHỦ TIỆM KIỂM TRA THÔNG SỐ'));
    $csrf = csrf_of($page['body']);
    $p = hid_preset();
    $row = ['enabled' => '1', 'name' => 'Ảnh thẻ 3×4', 'w' => '30', 'h' => '40', 'price' => '35.000', 'per_set' => '6', 'head0' => '62', 'head1' => '70,5',
        'top0' => '2', 'top1' => '4', 'bgs' => '#FFFFFF, d6e6f5', 'checked' => '1', 'sort' => '7', 'notes' => ['vi' => 'Lưu ý mới', 'en' => 'New note'], 'names' => ['en' => '3x4 ID']];
    $r = req('POST', '/admin/san-pham', ['jar' => $owner, 'form' => ['_csrf' => $csrf, 'section' => 'id_presets', 'idp' => [$p['id'] => $row,
        'new' => ['name' => 'Visa Úc 35×45', 'w' => '35', 'h' => '45', 'price' => '55000', 'per_set' => '4', 'head0' => '70', 'head1' => '80', 'top0' => '2', 'top1' => '6', 'bgs' => '#ffffff']]]]);
    eq(303, $r['status']);
    App\Catalog::flush();
    $q = hid_preset();
    eq([35000, 6, [0.62, 0.705], [2.0, 4.0], ['#ffffff', '#d6e6f5'], true, 'Lưu ý mới'], [$q['price'], $q['per_set'], $q['head'], $q['top'], $q['bgs'], $q['checked'], $q['note']]);
    eq('3x4 ID', IdPhoto::preset($q['row'], 'en')['name']);
    $new = hid_preset('Visa Úc 35×45');
    eq([35, 45, 55000, 1], [$new['w'], $new['h'], $new['price'], (int) $new['row']['enabled']]);
    // sai: đầu lớn hơn ảnh, màu sai → báo lỗi, không đổi
    $bad = $row;
    $bad['head0'] = '90';
    $bad['head1'] = '95';
    $bad['top1'] = '10';
    $r2 = req('POST', '/admin/san-pham', ['jar' => $owner, 'form' => ['_csrf' => $csrf, 'section' => 'id_presets', 'idp' => [$p['id'] => $bad, $new['id'] => ['bgs' => 'đỏ'] + $row]]]);
    eq(303, $r2['status']);
    $flash = req('GET', '/admin/san-pham', ['jar' => $owner])['body'];
    ok(str_contains($flash, 'vượt quá chiều cao ảnh') && str_contains($flash, 'màu nền viết dạng'), 'báo lỗi rõ');
    App\Catalog::flush();
    eq([0.62, 0.705], hid_preset()['head'], 'không lưu dòng lỗi');
});

test('admin Cài đặt: số ngày giữ ảnh thẻ 0–7', function () {
    $owner = admin_jar();
    $csrf = csrf_of(req('GET', '/admin/cai-dat', ['jar' => $owner])['body']);
    req('POST', '/admin/cai-dat', ['jar' => $owner, 'form' => ['_csrf' => $csrf, 'section' => 'quality', 'smart_crop' => '1', 'sharpen' => '1', 'id_keep_days' => '1']]);
    App\Settings::flush();
    eq('1', App\Settings::get('id_keep_days'));
    req('POST', '/admin/cai-dat', ['jar' => $owner, 'form' => ['_csrf' => $csrf, 'section' => 'quality', 'smart_crop' => '1', 'sharpen' => '1', 'id_keep_days' => '30']]);
    App\Settings::flush();
    eq('1', App\Settings::get('id_keep_days'), 'quá 7 ngày không nhận');
});

test('trang quyền riêng tư ghi số ngày giữ ảnh thẻ theo cài đặt (5 ngôn ngữ)', function () {
    App\Settings::set('id_keep_days', '2');
    $vi = req('GET', '/chinh-sach-rieng-tu')['body'];
    ok(str_contains($vi, 'data-testid="privacy-id"') && str_contains($vi, '2 ngày sau khi đơn hoàn tất'));
    foreach (['en' => '2 days after', 'zh' => '2 天', 'ru' => '2 дн.', 'ko' => '2일'] as $l => $needle) {
        ok(str_contains(req('GET', '/chinh-sach-rieng-tu?lang=' . $l)['body'], $needle), $l);
    }
});
