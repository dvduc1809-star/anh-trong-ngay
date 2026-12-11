<?php
// Giai đoạn 7 (SPEC 5–7, 14, 17): route của polaroid / collage / sticker × (khách, sai khoá, nhân viên, chủ tiệm, tính năng tắt).
declare(strict_types=1);

require_once __DIR__ . '/../http_lib.php';

use App\Db;

function http_part(string $tr, string $tk, int $w = 2000, int $h = 1500): array
{
    $r = req('POST', "/api/drafts/$tr/photos", ['headers' => ["X-Draft-Token: $tk"], 'form' => ['photo' => new CURLFile(make_jpeg($w, $h), 'image/jpeg', 'p.jpg'), 'kind' => 'part']]);
    eq(201, $r['status'], 'tải ảnh: ' . $r['body']);
    return $r['json']['photo'];
}

function shapes_now(): string
{
    return (string) Db::value("SELECT v FROM settings WHERE k = 'sticker_shapes'");
}

function dsz(string $type, string $name): int
{
    return (int) Db::value('SELECT id FROM sizes WHERE product_type = ? AND name = ?', [$type, $name]);
}

test('ảnh kind=part: không hiện ở lưới ảnh in thường, có trong "parts" của bản nháp; khách khác không đọc được', function () {
    [$tr, $tk] = http_draft();
    $part = http_part($tr, $tk);
    $u = http_upload($tr, $tk, make_jpeg(1200, 900));
    $d = req('GET', "/api/drafts/$tr", ['headers' => ["X-Draft-Token: $tk"]])['json'];
    eq([(int) $u['json']['photo']['id']], array_column($d['photos'], 'id'));
    eq([(int) $part['id']], array_column($d['parts'], 'id'));
    eq('part', Db::value('SELECT kind FROM order_photos WHERE id = ?', [$part['id']]));
    eq(404, req('GET', "/api/drafts/$tr", ['headers' => ['X-Draft-Token: ' . str_repeat('0', 32)]])['status'], 'sai khoá bản nháp');
    [$tr2, $tk2] = http_draft();
    // IDOR: dòng của bản nháp khác trỏ tới ảnh này → bị bỏ qua
    $q = req('POST', "/api/drafts/$tr2/quote", ['headers' => ["X-Draft-Token: $tk2"], 'json' => ['lines' => [['photo_id' => $part['id'], 'size_id' => dsz('sticker', 'Sticker 5×5'), 'qty' => 1]]]]);
    eq(0, $q['json']['qty']);
});

test('kiểm chú thích: cần khoá bản nháp, báo ký tự phông không có; kiểu chữ lạ dùng phông đơn giản', function () {
    [$tr, $tk] = http_draft();
    $ok = req('POST', "/api/drafts/$tr/caption-check", ['headers' => ["X-Draft-Token: $tk"], 'json' => ['text' => 'Nha Trang 芽庄 나트랑 Нячанг', 'font' => 'hand']]);
    eq(200, $ok['status']);
    eq([], $ok['json']['missing']);
    $bad = req('POST', "/api/drafts/$tr/caption-check", ['headers' => ["X-Draft-Token: $tk"], 'json' => ['text' => 'Yêu ❤️ 🌊', 'font' => 'comic']]);
    eq(['❤', '🌊'], $bad['json']['missing']);
    $no = req('POST', "/api/drafts/$tr/caption-check", ['headers' => ['X-Draft-Token: ' . str_repeat('a', 32)], 'json' => ['text' => 'x']]);
    eq(404, $no['status'], 'sai khoá bản nháp');
    eq(null, $no['json']['missing'] ?? null);
});

test('báo giá + xem bản in + đặt đơn polaroid / collage / sticker qua API; lỗi chú thích trả về errors.design', function () {
    [$tr, $tk] = http_draft();
    $h = ['X-Draft-Token: ' . $tk];
    $a = http_part($tr, $tk, 2000, 2000);
    $b = http_part($tr, $tk, 2400, 1600);
    $c = http_part($tr, $tk, 1600, 2400);
    $d = http_part($tr, $tk, 1800, 1800);
    $lay = (int) Db::value("SELECT id FROM layouts WHERE name = 'Lưới 4 ô'");
    $lines = [
        ['photo_id' => $a['id'], 'size_id' => dsz('polaroid', 'Polaroid vuông cổ điển'), 'qty' => 1, 'params' => ['caption' => 'Chào <b>Nha Trang</b> 芽庄', 'font' => 'serif']],
        ['photo_id' => $b['id'], 'size_id' => dsz('collage', 'Collage 10×15'), 'qty' => 1, 'params' => ['layout' => $lay, 'cells' => array_map(fn ($p) => ['p' => $p['id']], [$b, $c, $d, $a])]],
        ['photo_id' => $d['id'], 'size_id' => dsz('sticker', 'Sticker 5×5'), 'qty' => 4, 'params' => ['shape' => 'circle']],
    ];
    $q = req('POST', "/api/drafts/$tr/quote", ['headers' => $h, 'json' => ['lines' => $lines]]);
    eq(200, $q['status']);
    eq([], $q['json']['errors']);
    eq(6, $q['json']['qty']);
    eq(15000 + 15000 + 4 * 6000, $q['json']['total']);
    ok($q['json']['sheets'] >= 2, 'giấy ảnh + decal');
    // xem bản in từng dòng (server dựng)
    foreach ($lines as $l) {
        $p = req('POST', "/api/drafts/$tr/preview", ['headers' => $h, 'json' => ['line' => $l]]);
        eq(200, $p['status']);
        eq('image/jpeg', $p['headers']['content-type']);
        $im = imagecreatefromstring($p['body']);
        ok($im !== false);
    }
    $p = req('POST', "/api/drafts/$tr/preview", ['headers' => $h, 'json' => ['line' => ['params' => ['cells' => []]] + $lines[1]]]);
    eq(422, $p['status'], 'collage thiếu ô');
    eq(404, req('POST', "/api/drafts/$tr/preview", ['headers' => ['X-Draft-Token: ' . str_repeat('b', 32)], 'json' => ['line' => $lines[0]]])['status'], 'xem bản in: sai khoá');
    // chú thích có emoji: báo giá và đặt đơn đều báo lỗi
    $badLines = $lines;
    $badLines[0]['params']['caption'] = 'Biển 🌊';
    eq(['design' => 'caption_glyphs'], req('POST', "/api/drafts/$tr/quote", ['headers' => $h, 'json' => ['lines' => $badLines]])['json']['errors']);
    $slot = req('GET', '/api/slots?sheets=3')['json']['slots'][0]['value'];
    $form = ['method' => 'pickup', 'slot' => $slot, 'name' => 'Khách Polaroid', 'phone' => '0905 222 333'];
    $s = req('POST', "/api/drafts/$tr/submit", ['headers' => $h, 'json' => ['lines' => $badLines] + $form]);
    eq(422, $s['status']);
    eq('caption_glyphs', $s['json']['fields']['design']);
    $s = req('POST', "/api/drafts/$tr/submit", ['headers' => $h, 'json' => ['lines' => $lines] + $form]);
    eq(200, $s['status'], $s['body']);
    $o = App\Orders::byTrack($tr);
    eq(54000, (int) $o['total']);
    // trang theo dõi: loại sản phẩm + chú thích (đã thoát HTML)
    $t = req('GET', "/don/$tr");
    ok(str_contains($t['body'], 'POLAROID · “Chào &lt;b&gt;Nha Trang&lt;/b&gt; 芽庄”'), 'chú thích được thoát HTML');
    ok(!str_contains($t['body'], '<b>Nha Trang</b>'));
    ok(str_contains($t['body'], 'ẢNH GHÉP') && str_contains($t['body'], 'STICKER DECAL'));
    $en = req('GET', "/don/$tr?lang=en");
    ok(str_contains($en['body'], 'COLLAGE') && str_contains($en['body'], 'VINYL STICKER'));
});

test('admin: chi tiết đơn hiện dòng polaroid / collage, xem trước dòng collage dựng từ mọi ảnh ô; sửa đơn giữ kiểu', function () {
    [$tr, $tk] = http_draft();
    $h = ['X-Draft-Token: ' . $tk];
    $ps = [http_part($tr, $tk), http_part($tr, $tk), http_part($tr, $tk)];
    $lay = (int) Db::value("SELECT id FROM layouts WHERE name = '1 lớn + 2 nhỏ'");
    $slot = req('GET', '/api/slots?sheets=1')['json']['slots'][0]['value'];
    $s = req('POST', "/api/drafts/$tr/submit", ['headers' => $h, 'json' => [
        'lines' => [['photo_id' => $ps[0]['id'], 'size_id' => dsz('collage', 'Collage 13×18'), 'qty' => 1, 'params' => ['layout' => $lay, 'caption' => 'Hè', 'cells' => array_map(fn ($p) => ['p' => $p['id']], $ps)]]],
        'method' => 'pickup', 'slot' => $slot, 'name' => 'Khách Collage', 'phone' => '0905 333 444']]);
    eq(200, $s['status'], $s['body']);
    $o = App\Orders::byTrack($tr);
    $item = App\Orders::items((int) $o['id'])[0];
    $staff = admin_jar('nv', 'staff');
    $page = req('GET', '/admin/don/' . $o['id'], ['jar' => $staff]);
    eq(200, $page['status']);
    ok(str_contains($page['body'], 'collage (ghép ảnh) · 3 ô'), 'mô tả dòng collage');
    $pv = req('GET', '/admin/dong/' . $item['id'] . '/xem-truoc', ['jar' => $staff]);
    eq(200, $pv['status']);
    eq('image/jpeg', $pv['headers']['content-type']);
    eq('/admin/login', req('GET', '/admin/dong/' . $item['id'] . '/xem-truoc')['headers']['location'] ?? '', 'chưa đăng nhập');
    // chủ tiệm sửa số lượng: kiểu và ô giữ nguyên dù form gửi khổ khác
    $owner = admin_jar('chu', 'owner');
    $page = req('GET', '/admin/don/' . $o['id'], ['jar' => $owner]);
    $r = req('POST', '/admin/don/' . $o['id'] . '/sua', ['jar' => $owner, 'form' => ['_csrf' => csrf_of($page['body']), 'reason' => 'khách lấy 2 tấm',
        'line' => [['item_id' => $item['id'], 'size_id' => 3, 'qty' => 2]]]]);
    eq(303, $r['status']);
    $after = App\Orders::items((int) $o['id'])[0];
    eq('collage', $after['product_type']);
    eq((int) $item['size_id'], (int) $after['size_id']);
    eq(2, (int) $after['qty']);
    eq(3, count(App\Design::params($after['params'])['cells']));
});

test('admin Sản phẩm & giá: kiểu polaroid, bố cục collage, hình dạng sticker — chỉ chủ tiệm, CSRF, kiểm dữ liệu', function () {
    $staff = admin_jar('nv', 'staff');
    eq(403, req('GET', '/admin/san-pham', ['jar' => $staff])['status']);
    $jar = admin_jar('chu', 'owner');
    $page = req('GET', '/admin/san-pham', ['jar' => $jar]);
    eq(200, $page['status']);
    foreach (['Kiểu polaroid', 'Bố cục collage', 'Hình dạng sticker', 'Polaroid vuông cổ điển', 'Lưới 9 ô'] as $t) {
        ok(str_contains($page['body'], $t), 'có ' . $t);
    }
    $csrf = csrf_of($page['body']);
    eq(403, req('POST', '/admin/san-pham', ['jar' => $staff, 'form' => ['_csrf' => $csrf, 'section' => 'stickers', 'shapes' => ['rect']]])['status']);
    eq(303, req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => 'sai', 'section' => 'stickers', 'shapes' => ['rect']]])['status'], 'sai CSRF: quay lại, không lưu');
    eq('rect,rounded,circle', shapes_now());
    // hình dạng sticker
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'stickers', 'shapes' => ['circle', 'xx']]]);
    eq('circle', shapes_now());
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'stickers', 'shapes' => []]]);
    eq('circle', shapes_now(), 'không được bỏ hết');
    // kiểu polaroid: sửa viền + thêm kiểu mới; dữ liệu sai không lưu
    $sq = Db::one("SELECT * FROM sizes WHERE product_type = 'polaroid' AND name = 'Polaroid vuông cổ điển'");
    $row = ['enabled' => '1', 'name' => 'Polaroid vuông', 'w' => '88', 'h' => '107', 'price' => '18.000', 'bl' => '5', 'bt' => '5', 'br' => '5', 'bb' => '24',
        'color' => '#fffdf5', 'text' => '#222222', 'font_mm' => '5.5', 'max_chars' => '30', 'fonts' => ['hand', 'sans'], 'font' => 'sans', 'sort' => '9',
        'names' => ['en' => 'Square']];
    $new = ['name' => 'Polaroid rộng', 'w' => '108', 'h' => '86', 'price' => '20000', 'bl' => '5', 'bt' => '5', 'br' => '5', 'bb' => '18', 'color' => '#ffffff',
        'text' => '#333333', 'font_mm' => '5', 'max_chars' => '40', 'fonts' => ['hand'], 'font' => 'hand'];
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'polaroids', 'pol' => [$sq['id'] => $row, 'new' => $new]]]);
    App\Catalog::flush();
    $spec = App\Design::polaroidSpec(App\Catalog::size((int) $sq['id']));
    eq([78.0, 78.0], [$spec['window'][2], $spec['window'][3]]);
    eq(['sans', 'hand'], $spec['fonts']);
    eq('sans', $spec['font']);
    eq(18000, (int) App\Catalog::size((int) $sq['id'])['price']);
    $wide = Db::one("SELECT * FROM sizes WHERE name = 'Polaroid rộng'");
    eq('polaroid', $wide['product_type']);
    eq([108, 86], [(int) $wide['w_mm'], (int) $wide['h_mm']]);
    $bad = ['bb' => '100'] + $row;
    $r = req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'polaroids', 'pol' => [$sq['id'] => $bad]]]);
    eq(303, $r['status']);
    App\Catalog::flush();
    eq(24.0, (float) App\Design::polaroidSpec(App\Catalog::size((int) $sq['id']))['border'][3], 'vùng ảnh < 10 mm: không lưu');
    ok(str_contains(req('GET', '/admin/san-pham', ['jar' => $jar])['body'], 'vùng ảnh (thẻ trừ viền)'), 'báo lỗi cho chủ tiệm');
    // bố cục collage: thêm, sửa, bố cục sai không lưu
    $lid = (int) Db::value("SELECT id FROM layouts WHERE name = 'Lưới 2 ô'");
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'layouts', 'lay' => [
        $lid => ['name' => 'Hai ô', 'cells' => '[[0,0,100,50],[0,50,100,50]]', 'enabled' => '1', 'sort' => '1'],
        'new' => ['name' => 'Ba cột', 'cells' => '[[0,0,33.3,100],[33.3,0,33.4,100],[66.7,0,33.3,100]]', 'names' => ['en' => '3 columns']],
    ]]]);
    eq('Hai ô', Db::value('SELECT name FROM layouts WHERE id = ?', [$lid]));
    $cols = Db::one("SELECT * FROM layouts WHERE name = 'Ba cột'");
    eq(3, count((array) App\Design::layoutCells($cols['cells'])));
    eq('{"en":"3 columns"}', $cols['names']);
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'layouts', 'lay' => [$lid => ['name' => 'Hai ô', 'cells' => '[[0,0,100,60],[0,50,100,50]]', 'enabled' => '1']]]]);
    eq('[[0,0,100,50],[0,50,100,50]]', Db::value('SELECT cells FROM layouts WHERE id = ?', [$lid]), 'ô chồng nhau: không lưu');
    // tắt loại polaroid: biến mất khỏi trang đặt và trang chủ
    req('POST', '/admin/san-pham', ['jar' => $jar, 'form' => ['_csrf' => $csrf, 'section' => 'types', 'type' => ['print' => '1', 'collage' => '1', 'sticker' => '1', 'id_photo' => '1']]]);
    $order = req('GET', '/dat-in');
    preg_match('/data-boot="([^"]+)"/', $order['body'], $m);
    $boot = json_decode(html_entity_decode($m[1] ?? '', ENT_QUOTES), true);
    eq(['collage', 'sticker'], array_column($boot['design'], 'code'), 'trang đặt không còn polaroid');
    $home = req('GET', '/');
    ok(str_contains($home['body'], 'home-design-collage') && !str_contains($home['body'], 'home-design-polaroid'), 'trang chủ không còn polaroid');
});
