<?php
// Giai đoạn 6 (SPEC 4): ảnh thẻ — hình học (khớp idgeo.js), mẫu, giỏ / giá theo bộ, ghép A4, tờ in, dọn ảnh sớm, chỉnh lại.
use App\Cart;
use App\Clock;
use App\Db;
use App\IdPhoto;
use App\Images;
use App\Imposition;
use App\Jobs;
use App\Orders;
use App\PrintFiles;
use App\Seed;
use App\Settings;
use App\SheetLayout;

/** Mẫu ảnh thẻ theo tên (đã chuẩn hoá). */
function id_preset(string $name = 'Ảnh thẻ 3×4'): array
{
    $row = Db::one("SELECT * FROM sizes WHERE product_type = 'id_photo' AND name = ?", [$name]);
    ok($row !== null, 'có mẫu ' . $name);
    return IdPhoto::preset($row, 'vi');
}

/**
 * Ảnh thẻ "đã xử lý" giả: đúng điểm ảnh 300 DPI của mẫu, nền $bg, một hình đầu tối đặt đúng vạch hướng dẫn của mẫu
 * (đỉnh đầu ở giữa khoảng đỉnh đầu, cằm ở giữa khoảng tỉ lệ đầu). Trả về đường dẫn JPEG.
 */
function id_processed_jpeg(array $p, string $bg = '#ffffff', int $dw = 0): string
{
    [$W, $H] = IdPhoto::outPx($p);
    $W += $dw;
    $im = imagecreatetruecolor($W, $H);
    [$r, $g, $b] = sscanf($bg, '#%02x%02x%02x');
    imagefill($im, 0, 0, imagecolorallocate($im, $r, $g, $b));
    $gd = IdPhoto::guides($p);
    $k = $H / $p['h'];
    $top = $gd['top'] * $k;
    $chin = $gd['chin'] * $k;
    imagefilledellipse($im, intdiv($W, 2), (int) round(($top + $chin) / 2), (int) round(($chin - $top) * 0.75), (int) round($chin - $top), imagecolorallocate($im, 60, 40, 30));
    imagefilledrectangle($im, (int) ($W * 0.15), (int) round($chin + 4), (int) ($W * 0.85), $H, imagecolorallocate($im, 20, 30, 70));
    $path = tempnam(sys_get_temp_dir(), 'idp') . '.jpg';
    imagejpeg($im, $path, 95);
    imagedestroy($im);
    return $path;
}

/** Thêm một ảnh thẻ vào bản nháp như API làm (ảnh gốc + ảnh đã xử lý + tham số). Trả về dòng order_photos của ảnh đã xử lý. */
function add_id_photo(array $order, array $p, array $params = [], ?int $replace = null): array
{
    $src = Images::store(make_jpeg(1200, 1600));
    $out = Images::store(id_processed_jpeg($p, $params['bg'] ?? '#ffffff'));
    $t = $params['t'] ?? IdPhoto::defaultTransform($src['w'], $src['h'], $p);
    $meta = IdPhoto::sanitizeMeta(['t' => $t, 'bg' => $params['bg'] ?? '#ffffff', 'mode' => 'manual', 'checks' => $params['checks'] ?? []] + $params, $p, $src['w'], $src['h']);
    ok($meta !== null, 'tham số hợp lệ');
    return Orders::addIdPhoto($order, $src, $out, 'chan-dung.jpg', $meta, $replace);
}

/** Đơn chỉ có ảnh thẻ (đã chốt, chờ tiền). */
function id_order(int $sets = 1, string $preset = 'Ảnh thẻ 3×4', array $addons = []): array
{
    $p = id_preset($preset);
    $o = Orders::createDraft('vi');
    $out = add_id_photo($o, $p);
    $r = Orders::submit(Orders::find((int) $o['id']), [
        'lines' => [['photo_id' => (int) $out['id'], 'size_id' => $p['id'], 'qty' => $sets, 'addons' => $addons]],
        'method' => 'pickup', 'slot' => App\Schedule::current(1)[0]['value'], 'name' => 'Khách Ảnh Thẻ', 'phone' => '0905123123',
    ]);
    eq([], $r['errors']);
    return $r['order'];
}

test('hình học ảnh thẻ khớp ca mẫu chung với idgeo.js (tests/fixtures/geometry.json)', function () {
    $fx = json_decode((string) file_get_contents(APP_ROOT . '/tests/fixtures/geometry.json'), true);
    ok(count($fx['id_photo']) >= 30, 'đủ ca mẫu');
    $close = function (array $a, array $b, string $msg): void {
        foreach ($a as $k => $v) {
            if (is_array($v)) {
                foreach ($v as $i => $x) {
                    near((float) $x, (float) $b[$k][$i], 1e-6, "$msg.$k.$i");
                }
            } else {
                near((float) $v, (float) $b[$k], 1e-6, "$msg.$k");
            }
        }
    };
    foreach ($fx['id_photo'] as $i => $c) {
        [$iw, $ih] = $c['img'];
        $p = $c['preset'];
        $t = IdPhoto::autoLayout($iw, $ih, $c['pts'], $p);
        $close($c['out']['auto'], $t, "ca $i auto");
        $close($c['out']['default'], IdPhoto::defaultTransform($iw, $ih, $p), "ca $i default");
        $close($c['out']['guides'], IdPhoto::guides($p), "ca $i guides");
        eq($c['out']['px'], IdPhoto::outPx($p));
        $close($c['out']['measure'], IdPhoto::measure($t, $iw, $ih, $c['pts'], $p), "ca $i measure");
        eq($c['out']['checks'], IdPhoto::geometryChecks($t, $iw, $ih, $c['pts'], $p));
        $close($c['out']['moved_measure'], IdPhoto::measure($c['out']['moved'], $iw, $ih, $c['pts'], $p), "ca $i moved");
        eq($c['out']['moved_checks'], IdPhoto::geometryChecks($c['out']['moved'], $iw, $ih, $c['pts'], $p));
    }
});

test('tự căn đặt đầu đúng giữa khoảng cho phép của mẫu, mắt nằm ngang, trục giữa qua giữa hai mắt', function () {
    $pts = ['eyeL' => [0.30, 0.36], 'eyeR' => [0.44, 0.40], 'chin' => [0.35, 0.58], 'crown' => [0.39, 0.17]];
    foreach (Seed::ID_PRESETS as [$name, , $w, $h, , , $head, $top]) {
        $p = ['w' => $w, 'h' => $h, 'head' => $head, 'top' => $top];
        $t = IdPhoto::autoLayout(3024, 4032, $pts, $p);
        $l = IdPhoto::toOutput($t, 3024, 4032, $p, $pts['eyeL']);
        $r = IdPhoto::toOutput($t, 3024, 4032, $p, $pts['eyeR']);
        near($l[1], $r[1], 1e-4, "$name: mắt nằm ngang (góc làm tròn 4 chữ số)");
        $m = IdPhoto::measure($t, 3024, 4032, $pts, $p);
        $g = IdPhoto::guides($p);
        near($g['top'], $m['top'], 0.01, "$name: đỉnh đầu ở vạch trên");
        // cằm không nằm đúng trục dọc (mặt nghiêng) nên tỉ lệ đầu gần giữa khoảng chứ không khít tuyệt đối
        ok($m['head'] >= $head[0] && $m['head'] <= $head[1], "$name: tỉ lệ đầu trong khoảng");
        near(0.0, $m['offset'], 1e-6, "$name: trục giữa");
        eq([], IdPhoto::geometryChecks($t, 3024, 4032, $pts, $p), "$name: không cảnh báo");
        $c = IdPhoto::fromOutput($t, 3024, 4032, $p, IdPhoto::toOutput($t, 3024, 4032, $p, [0.2, 0.7]));
        near(0.2, $c[0], 1e-9);
        near(0.7, $c[1], 1e-9);
    }
});

test('mẫu ảnh thẻ mặc định: đủ 9 mẫu, chưa kiểm tra, thông số hợp lý; spec sai được chuẩn hoá', function () {
    $ps = IdPhoto::presets('vi');
    eq(count(Seed::ID_PRESETS), count($ps));
    foreach ($ps as $p) {
        ok(!$p['checked'], $p['name'] . ': gắn nhãn cần kiểm tra');
        ok($p['top'][1] + $p['head'][1] * $p['h'] <= $p['h'], $p['name'] . ': đầu lớn nhất vẫn nằm trong ảnh');
        ok($p['bgs'] !== [] && $p['per_set'] >= 2 && $p['note'] !== '', $p['name']);
    }
    eq(['VN 3×4' => 'ID photo 3×4 cm'], ['VN 3×4' => IdPhoto::preset(id_preset()['row'], 'en')['name']]);
    $s = IdPhoto::spec(['spec' => '{"head":[0.9,0.2],"top":[50,"x"],"bgs":["#FFF","#D6E6F5","red"],"per_set":0,"notes":{"vi":" a ","xx":"b"}}']);
    eq([0.3, 0.9], $s['head'], 'đảo thứ tự và chặn dưới 30%');
    eq([2.0, 5.0], $s['top']);
    eq(['#d6e6f5'], $s['bgs']);
    eq(1, $s['per_set']);
    eq(['vi' => 'a'], $s['notes']);
    eq('#ffffff', IdPhoto::spec([])['bgs'][0]);
});

test('tham số khách gửi: phép đặt sai bị từ chối, màu nền ngoài mẫu đổi về màu đầu, cảnh báo hình học server tự tính', function () {
    $p = id_preset('Visa Trung Quốc 33×48');
    eq(null, IdPhoto::sanitizeMeta(['t' => ['cx' => 0.5, 'cy' => 0.5, 's' => 9, 'a' => 0]], $p, 1200, 1600));
    eq(null, IdPhoto::sanitizeMeta(['t' => ['cx' => 'NaN', 'cy' => 0.5, 's' => 0.5, 'a' => 0]], $p, 1200, 1600));
    eq(null, IdPhoto::sanitizeMeta('không phải json', $p, 1200, 1600));
    $pts = ['eyeL' => [0.42, 0.40], 'eyeR' => [0.58, 0.40], 'chin' => [0.50, 0.62], 'crown' => [0.50, 0.18]];
    $good = IdPhoto::autoLayout(1200, 1600, $pts, $p);
    $m = IdPhoto::sanitizeMeta(['t' => $good, 'pts' => $pts, 'bg' => '#3f7fcf', 'mode' => 'auto', 'feather' => 99, 'checks' => ['dark', 'hack', 'head_size']], $p, 1200, 1600);
    eq('#ffffff', $m['bg'], 'visa Trung Quốc chỉ nền trắng');
    eq(['dark'], $m['checks'], 'cảnh báo hình học do server tính, không nhận từ khách');
    eq(IdPhoto::FEATHER_MAX, $m['feather']);
    eq('auto', $m['mode']);
    $big = ['s' => $good['s'] * 0.8] + $good; // đầu to hơn mẫu
    $m2 = IdPhoto::sanitizeMeta(['t' => $big, 'pts' => $pts], $p, 1200, 1600);
    ok(in_array('head_size', $m2['checks'], true));
    // ảnh gốc nhỏ: thiếu độ phân giải cho khổ
    $m3 = IdPhoto::sanitizeMeta(['t' => IdPhoto::autoLayout(300, 400, $pts, $p), 'pts' => $pts], $p, 300, 400);
    eq(['low_res'], $m3['checks']);
    // điểm mốc sai (cằm trên đỉnh đầu) bị bỏ, vẫn nhận phép đặt
    eq(null, IdPhoto::sanitizeMeta(['t' => $good, 'pts' => ['chin' => [0.5, 0.1]] + $pts], $p, 1200, 1600)['pts']);
});

test('giỏ: ảnh thẻ tính theo bộ, ép plastic áp dụng; khổ / ảnh không khớp loại bị từ chối; số tờ theo số tấm', function () {
    $p = id_preset();
    $o = Orders::createDraft('vi');
    $out = add_id_photo($o, $p);
    $photo = Orders::addPhoto($o, Images::store(make_jpeg(1800, 1200)), 'a.jpg');
    $byId = Orders::photosById((int) $o['id']);
    $cart = Cart::items([['photo_id' => $out['id'], 'size_id' => $p['id'], 'qty' => 2, 'addons' => [laminate_id()]]], $byId);
    eq([], $cart['errors']);
    $it = $cart['items'][0];
    eq(8, $it['pieces']);
    eq(1, count($it['addons']), 'ép plastic áp dụng cho ảnh thẻ');
    $q = Cart::quote($cart['items'], '', null, null);
    eq((30000 + 2000) * 2, $q['pricing']['total']);
    eq(Imposition::count([['key' => 0, 'w' => 30, 'h' => 40, 'qty' => 16, 'media' => 1]], Imposition::spec()), $q['sheets']);
    eq(1, $q['sheets'], '16 tấm 3×4 vừa một tờ A4');
    eq('2×Ảnh thẻ 3×4', Cart::summary($cart['items']));
    $bad = [
        [['photo_id' => $photo['id'], 'size_id' => $p['id'], 'qty' => 1]],              // ảnh thường + mẫu ảnh thẻ
        [['photo_id' => $out['id'], 'size_id' => 3, 'qty' => 1]],                          // ảnh thẻ + khổ in thường
        [['photo_id' => $out['src_id'], 'size_id' => $p['id'], 'qty' => 1]],               // ảnh gốc của ảnh thẻ
        [['photo_id' => $out['id'], 'size_id' => id_preset('Ảnh thẻ 4×6')['id'], 'qty' => 1]], // mẫu khác mẫu đã xử lý
    ];
    foreach ($bad as $i => $lines) {
        eq(['size' => 'invalid'], Cart::items($lines, $byId)['errors'], "ca $i");
    }
    // chủ tiệm đổi kích thước mẫu sau khi khách làm ảnh: ảnh cũ không còn đúng điểm ảnh
    Db::run('UPDATE sizes SET h_mm = 45 WHERE id = ?', [$p['id']]);
    App\Catalog::flush();
    eq(['size' => 'invalid'], Cart::items([['photo_id' => $out['id'], 'size_id' => $p['id'], 'qty' => 1]], $byId)['errors']);
    // tắt loại "Ảnh thẻ": dòng bị từ chối
    Db::run('UPDATE sizes SET h_mm = 40 WHERE id = ?', [$p['id']]);
    Db::run("UPDATE product_types SET enabled = 0 WHERE code = 'id_photo'");
    App\Catalog::flush();
    eq(['size' => 'invalid'], Cart::items([['photo_id' => $out['id'], 'size_id' => $p['id'], 'qty' => 1]], $byId)['errors']);
    eq([], IdPhoto::presets());
});

test('chốt đơn: giữ ảnh gốc của ảnh thẻ, dòng lưu số tấm mỗi bộ; xoá ảnh thẻ xoá cả cặp', function () {
    $o = id_order(2);
    $items = Orders::items((int) $o['id']);
    eq(1, count($items));
    eq(['id_photo', 2, 8, 30000, null], [$items[0]['product_type'], (int) $items[0]['qty'], (int) $items[0]['pieces'], (int) $items[0]['unit_price'], $items[0]['params']]);
    eq(16, Orders::pieceCount($items[0]));
    eq(['id_src', 'id_out'], array_column(Orders::photos((int) $o['id']), 'kind'));
    eq('2×Ảnh thẻ 3×4', $o['summary']);
    eq(16, (int) $o['qty_total'], 'tổng số tấm in = 2 bộ × 8 tấm');
    // bản nháp: xoá ảnh đã xử lý → xoá luôn ảnh gốc và tệp
    $d = Orders::createDraft('vi');
    $out = add_id_photo($d, id_preset());
    $files = array_column(Orders::photos((int) $d['id']), 'file');
    Orders::removePhoto($d, (int) $out['id']);
    eq(0, (int) Db::value('SELECT COUNT(*) FROM order_photos WHERE order_id = ?', [$d['id']]));
    foreach ($files as $f) {
        eq(null, Images::path('uploads', $f));
    }
    // khách chỉnh lại: cặp cũ bị thay, dòng nháp trỏ sang ảnh mới
    $d2 = Orders::createDraft('vi');
    $a = add_id_photo($d2, id_preset());
    $b = add_id_photo(Orders::find((int) $d2['id']), id_preset(), ['bg' => '#d6e6f5'], (int) $a['id']);
    eq(2, (int) Db::value('SELECT COUNT(*) FROM order_photos WHERE order_id = ?', [$d2['id']]));
    eq('#d6e6f5', IdPhoto::meta($b)['bg']);
    throws(App\HttpException::class, fn () => add_id_photo(Orders::find((int) $d2['id']), id_preset(), [], 999999), 'not_found');
});

test('SPEC 19.6 · bộ 3×4 nền trắng ghép lên A4 có vạch cắt: đúng 8 tấm 30×40 mm, ảnh đặt khít không phóng, phần tràn là màu nền', function () {
    $o = Orders::transition((int) id_order(1)['id'], 'paid', 'test');
    eq(1, Jobs::run(microtime(true) + 60)['done']);
    $o = Orders::find((int) $o['id']);
    eq('ready', $o['print_state']);
    $sheets = PrintFiles::sheets((int) $o['id']);
    eq(1, count($sheets));
    $s = $sheets[0];
    eq(8, (int) $s['pieces']);
    foreach ($s['items'] as $it) {
        eq([30.0, 40.0], [min((float) $it['w'], (float) $it['h']), max((float) $it['w'], (float) $it['h'])]);
    }
    ok(count(SheetLayout::marks($s)) >= 4, 'có vạch cắt');
    // ảnh từng tấm: giữa tấm giống ảnh đã xử lý (không phóng), mép tràn là màu nền trắng
    $p = $s['items'][0];
    $path = PrintFiles::piecePath((int) $o['id'], $p, $s['spec']);
    ok(is_file($path), 'đã dựng tấm');
    $im = imagecreatefromjpeg($path);
    [$L, $T, $R, $B] = SheetLayout::bleedOf($p, $s['spec']);
    near(Images::pxF((float) $p['w'] + $L + $R), imagesx($im), 1.0, 'rộng = ô + phần tràn');
    $px = fn (int $x, int $y): array => [(imagecolorat($im, $x, $y) >> 16) & 255, (imagecolorat($im, $x, $y) >> 8) & 255, imagecolorat($im, $x, $y) & 255];
    foreach ([[0, 0], [imagesx($im) - 1, 0], [0, imagesy($im) - 1]] as [$x, $y]) {
        ok(min($px($x, $y)) > 240, "mép tràn ($x,$y) là màu nền trắng");
    }
    // đỉnh đầu ảnh mẫu nằm ở vạch đỉnh đầu (3,5 mm từ mép trên tấm): ngay trên là nền, ngay dưới là tóc
    $gd = IdPhoto::guides(id_preset());
    $rot = (float) $p['w'] > (float) $p['h']; // tấm có thể nằm ngang trên tờ
    if (!$rot) {
        $cx = intdiv(imagesx($im), 2);
        $yTop = (int) round(($T + $gd['top']) / 25.4 * 300);
        ok(min($px($cx, $yTop - 6)) > 200, 'trên đỉnh đầu là nền');
        ok(max($px($cx, $yTop + 8)) < 120, 'dưới vạch là đầu');
    }
    $pdf = PrintFiles::pdfPath($o);
    ok(is_file($pdf), 'có PDF');
    preg_match('#/MediaBox \[0 0 ([\d.]+) ([\d.]+)\]#', (string) file_get_contents($pdf), $mb);
    near(210 / 25.4 * 72, (float) $mb[1], 0.01, 'trang A4 rộng');
    near(297 / 25.4 * 72, (float) $mb[2], 0.01, 'trang A4 cao');
});

test('in lại một số tấm của dòng ảnh thẻ: tối đa số bộ × số tấm mỗi bộ', function () {
    $o = Orders::transition((int) id_order(1)['id'], 'paid', 'test');
    $item = Orders::items((int) $o['id'])[0];
    throws(App\HttpException::class, fn () => PrintFiles::reprintItem((int) $o['id'], (int) $item['id'], 9, 'lem', 'test'), 'bad_qty');
    $ids = PrintFiles::reprintItem((int) $o['id'], (int) $item['id'], 8, 'cắt lệch', 'test');
    eq(1, count($ids));
    eq(8, (int) PrintFiles::sheet($ids[0])['pieces']);
});

test('ảnh thẻ xoá sớm: id_keep_days ngày sau khi đơn xong; ảnh thường cùng đơn giữ tới hạn 7 ngày; đơn chưa xong không xoá sớm', function () {
    $p = id_preset();
    $d = Orders::createDraft('vi');
    $out = add_id_photo($d, $p);
    $ph = Orders::addPhoto(Orders::find((int) $d['id']), Images::store(make_jpeg(1800, 1200)), 'b.jpg');
    $r = Orders::submit(Orders::find((int) $d['id']), [
        'lines' => [['photo_id' => $out['id'], 'size_id' => $p['id'], 'qty' => 1], ['photo_id' => $ph['id'], 'size_id' => 3, 'qty' => 1]],
        'method' => 'pickup', 'slot' => App\Schedule::current(1)[0]['value'], 'name' => 'Khách', 'phone' => '0905123124',
    ]);
    eq([], $r['errors']);
    $id = (int) $r['order']['id'];
    $other = id_order(1); // đơn chưa xong
    foreach (['paid', 'printing', 'printed', 'ready', 'done'] as $st) {
        Orders::transition($id, $st, 'test');
    }
    eq(0, Orders::cleanupIdPhotos(), 'vừa xong: chưa xoá');
    Clock::fix(Clock::now()->modify('+3 days +1 minute'));
    eq(1, Orders::cleanup()['id_photos']);
    $kinds = [];
    foreach (Orders::photos($id) as $row) {
        $kinds[$row['kind']] = $row['file'] !== '';
    }
    eq(['id_src' => false, 'id_out' => false, 'photo' => true], $kinds, 'ảnh thẻ đã xoá, ảnh thường còn');
    ok(Db::value("SELECT COUNT(*) FROM order_photos WHERE order_id = ? AND file = ''", [$other['id']]) == 0, 'đơn chưa xong không bị xoá sớm');
    eq(0, Orders::cleanupIdPhotos(), 'chạy lại không làm gì');
    // id_keep_days = 0: xoá ở lượt cron đầu tiên sau khi xong
    Settings::set('id_keep_days', '0');
    Orders::transition((int) $other['id'], 'cancelled', 'test');
    Clock::fix(Clock::now()->modify('+1 minute'));
    eq(1, Orders::cleanupIdPhotos());
});

test('"In lại đơn này" chép cặp ảnh thẻ và nối lại ảnh gốc', function () {
    $o = Orders::transition((int) id_order(2)['id'], 'paid', 'test');
    $d = Orders::reorder($o);
    $ph = Orders::photos((int) $d['id']);
    eq(['id_src', 'id_out'], array_column($ph, 'kind'));
    eq((int) $ph[0]['id'], (int) $ph[1]['src_id']);
    ok(IdPhoto::meta($ph[1]) !== null, 'giữ tham số');
    $lines = Orders::draftLines((int) $d['id']);
    eq([[(int) $ph[1]['id'], 2]], array_map(fn ($l) => [$l['photo_id'], $l['qty']], $lines));
    eq(8, (int) Orders::items((int) $d['id'])[0]['pieces']);
});

test('admin chỉnh lại ảnh thẻ: thay ảnh, bỏ tờ cũ, ghi lịch sử, xếp tạo lại; tờ đã in thì không cho', function () {
    $o = Orders::transition((int) id_order(1)['id'], 'paid', 'test');
    $item = Orders::items((int) $o['id'])[0];
    PrintFiles::plan(Orders::find((int) $o['id']));
    ok(IdPhoto::canReedit(Orders::find((int) $o['id']), $item));
    $old = Db::one('SELECT * FROM order_photos WHERE id = ?', [$item['photo_id']]);
    $p = id_preset();
    $new = Images::store(id_processed_jpeg($p, '#d6e6f5'));
    $meta = IdPhoto::sanitizeMeta(['t' => IdPhoto::defaultTransform(1200, 1600, $p), 'bg' => '#d6e6f5'], $p, 1200, 1600);
    IdPhoto::replaceProcessed(Orders::find((int) $o['id']), $item, $new, $meta, 'nhanvien');
    $row = Db::one('SELECT * FROM order_photos WHERE id = ?', [$item['photo_id']]);
    eq($new['file'], $row['file']);
    eq(null, Images::path('uploads', $old['file']), 'tệp cũ đã xoá');
    eq('#d6e6f5', IdPhoto::meta($row)['bg']);
    eq(0, count(PrintFiles::sheets((int) $o['id'])), 'tờ cũ đã bỏ');
    ok(Jobs::pending('print_file', (int) $o['id']) !== null, 'xếp tạo lại file in');
    $ev = Orders::events((int) $o['id']);
    ok(str_contains((string) ($ev[count($ev) - 1]['note'] ?? ''), 'Chỉnh lại ảnh thẻ'), 'ghi lịch sử');
    // một tờ đã in → không chỉnh được nữa
    $sheets = PrintFiles::plan(Orders::find((int) $o['id']));
    PrintFiles::setStatus((int) $sheets[0]['id'], 'printed', 'test');
    ok(!IdPhoto::canReedit(Orders::find((int) $o['id']), $item));
    $again = Images::store(id_processed_jpeg($p));
    throws(App\HttpException::class, fn () => IdPhoto::replaceProcessed(Orders::find((int) $o['id']), $item, $again, $meta, 'x'), 'not_editable');
    eq(null, Images::path('uploads', $again['file']), 'ảnh không dùng bị xoá');
});
