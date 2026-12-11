<?php
// Giai đoạn 7 (SPEC 5, 6, 7, 19.7): polaroid, collage, sticker — hình học, kiểm dòng khách gửi, dựng bản in, đơn, file in.
declare(strict_types=1);

use App\Cart;
use App\Catalog;
use App\Db;
use App\Design;
use App\DesignRender;
use App\FontCmap;
use App\Images;
use App\Orders;
use App\PrintFiles;
use App\PrintPack;
use App\Settings;
use App\TextRender;

/** Ảnh JPEG một màu (để kiểm điểm ảnh sau khi dựng). */
function solid_jpeg(int $w, int $h, array $rgb): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]));
    $path = tempnam(sys_get_temp_dir(), 'sol') . '.jpg';
    imagejpeg($im, $path, 95);
    imagedestroy($im);
    return $path;
}

/** Ảnh dùng cho polaroid / collage / sticker (kind = part) của bản nháp. */
function part_photo(array $order, int $w = 2400, int $h = 1800, ?array $rgb = null): array
{
    $tmp = $rgb ? solid_jpeg($w, $h, $rgb) : make_jpeg($w, $h);
    $p = Orders::addPhoto($order, Images::store($tmp), 'part-' . $w . '.jpg', '2026-07-14 09:30:00', null, 'part');
    @unlink($tmp);
    return $p;
}

function dsize(string $type, string $name): array
{
    $s = Db::one('SELECT * FROM sizes WHERE product_type = ? AND name = ?', [$type, $name]);
    ok($s !== null, 'có khổ ' . $name);
    return $s;
}

function layout_id(string $name): int
{
    return (int) Db::value('SELECT id FROM layouts WHERE name = ?', [$name]);
}

/** Dòng dựng từ phần tử giỏ (như khi xem trước / ghi order_items). */
function design_item(array $it): array
{
    return ['product_type' => $it['size']['product_type'], 'w_mm' => $it['size']['w_mm'], 'h_mm' => $it['size']['h_mm'], 'params' => $it['params'],
        'crop_x' => $it['crop']['x'], 'crop_y' => $it['crop']['y'], 'crop_w' => $it['crop']['w'], 'crop_h' => $it['crop']['h'], 'fit_mode' => 'fill'];
}

function render_line(array $it, int $dpi = 300, array $pb = [0.0, 0.0, 0.0, 0.0]): GdImage
{
    $item = design_item($it);
    [$pw, $ph] = Images::itemPaper($it['photo'], $item);
    return Images::lineImage($it['photo'], $item, $pw, $ph, $pb, $dpi, $it['photos']);
}

/** @return array{0:int,1:int,2:int} */
function dpx_at(GdImage $im, float $xMm, float $yMm, int $dpi = 300): array
{
    $c = imagecolorat($im, (int) round($xMm / 25.4 * $dpi), (int) round($yMm / 25.4 * $dpi));
    return [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
}

function dclose_rgb(array $want, array $got, int $tol, string $msg): void
{
    foreach ([0, 1, 2] as $i) {
        ok(abs($want[$i] - $got[$i]) <= $tol, $msg . ': mong đợi ' . implode(',', $want) . ', nhận ' . implode(',', $got));
    }
}

/** Số điểm ảnh tối (mực chữ) trong vùng x,y,w,h mm. */
function ink_in(GdImage $im, array $r, int $dpi = 300): int
{
    $n = 0;
    $k = $dpi / 25.4;
    for ($y = (int) ($r[1] * $k); $y < (int) (($r[1] + $r[3]) * $k); $y += 2) {
        for ($x = (int) ($r[0] * $k); $x < (int) (($r[0] + $r[2]) * $k); $x += 2) {
            $c = imagecolorat($im, $x, $y);
            if ((($c >> 16) & 255) + (($c >> 8) & 255) + ($c & 255) < 3 * 140) {
                $n++;
            }
        }
    }
    return $n;
}

test('hình học polaroid / collage / sticker khớp ca mẫu chung với designgeo.js (tests/fixtures/geometry.json)', function () {
    $fx = json_decode((string) file_get_contents(APP_ROOT . '/tests/fixtures/geometry.json'), true)['design'];
    ok(count($fx['cells']) >= 100 && count($fx['frames']) >= 20, 'đủ ca mẫu');
    foreach ($fx['cells'] as $c) {
        $got = Design::cellRects($c['cells'], (float) $c['size'][0], (float) $c['size'][1], (float) $c['gap'], (float) $c['band']);
        foreach ($got as $i => $r) {
            foreach ($r as $j => $v) {
                near((float) $c['out'][$i][$j], $v, 1e-6, "ô $i.$j");
            }
        }
    }
    foreach ($fx['paper'] as $c) {
        eq(array_map('floatval', $c['out']), array_map('floatval', Design::paper($c['type'], (float) $c['size'][0], (float) $c['size'][1], ['land' => $c['land']])));
    }
    foreach ($fx['frames'] as $c) {
        $f = Design::frame(['w_px' => $c['img'][0], 'h_px' => $c['img'][1], 'faces' => json_encode($c['faces'])], (float) $c['frame'][0], (float) $c['frame'][1], $c['crop_in'], true);
        foreach (['x', 'y', 'w', 'h'] as $k) {
            near((float) $c['out']['crop'][$k], $f['crop'][$k], 1e-5, 'khung ' . $k);
        }
        eq($c['out']['low'], $f['low']);
    }
});

test('ô collage: khoảng cách giữa các ô và tới mép đều bằng gap; dải chú thích nằm dưới bố cục', function () {
    $grid = [[0, 0, 50, 50], [50, 0, 50, 50], [0, 50, 50, 50], [50, 50, 50, 50]];
    $r = Design::cellRects($grid, 100, 150, 4);
    eq([4.0, 4.0, 44.0, 69.0], $r[0]);
    eq([52.0, 4.0, 44.0, 69.0], $r[1]);
    near(4.0, $r[1][0] - ($r[0][0] + $r[0][2]), 1e-9, 'khoảng giữa hai ô');
    near(4.0, 150 - ($r[3][1] + $r[3][3]), 1e-9, 'khoảng tới mép dưới');
    $band = Design::collageBand(100, 150);
    eq(8.0, $band);
    $rb = Design::cellRects($grid, 100, 150, 4, $band);
    near(150 - $band - 4, $rb[3][1] + $rb[3][3], 1e-9, 'có chú thích: ô dưới dừng trên dải chú thích');
    eq([0.0, 0.0, 100.0, 150.0], Design::cellRects([[0, 0, 100, 100]], 100, 150, 0)[0], 'không khoảng cách: ô phủ kín');
});

test('bố cục collage: kiểm ô (sai cú pháp, ra ngoài khổ, quá nhỏ, chồng nhau, quá nhiều ô); bố cục mặc định đủ lưới 2/3/4/6/9 ô + 4 bố cục không đều', function () {
    ok(Design::layoutCells('[[0,0,50,100],[50,0,50,100]]') !== null);
    ok(Design::layoutCells('xin chào') === null);
    ok(Design::layoutCells('[]') === null);
    ok(Design::layoutCells('[[0,0,50,100],[40,0,60,100]]') === null, 'chồng nhau');
    ok(Design::layoutCells('[[60,0,50,100]]') === null, 'ra ngoài khổ');
    ok(Design::layoutCells('[[0,0,4,100]]') === null, 'ô quá nhỏ');
    ok(Design::layoutCells('[[0,0,50,"a",1]]') === null);
    ok(Design::layoutCells(json_encode(array_fill(0, 13, [0, 0, 5, 5]))) === null, 'quá nhiều ô');
    $counts = array_map(fn ($l) => count((array) Design::layoutCells($l['cells'])), Design::layouts());
    eq(9, count($counts));
    foreach ([2, 3, 4, 6, 9] as $n) {
        ok(in_array($n, $counts, true), "có lưới $n ô");
    }
    foreach (Design::layouts() as $l) {
        $area = array_sum(array_map(fn ($c) => $c[2] * $c[3], (array) Design::layoutCells($l['cells'])));
        near(10000, $area, 5, 'bố cục ' . $l['name'] . ' phủ kín khổ');
    }
});

test('kiểu polaroid mặc định (SPEC 5): vuông cổ điển 88×107 vùng ảnh 79×79, mini 54×86 vùng ảnh 46×62; chú thích ở viền dưới', function () {
    $sq = Design::polaroidSpec(dsize('polaroid', 'Polaroid vuông cổ điển'));
    eq([79.0, 79.0], [$sq['window'][2], $sq['window'][3]]);
    eq('hand', $sq['font']);
    eq(['hand', 'sans', 'serif'], $sq['fonts']);
    $mini = Design::polaroidSpec(dsize('polaroid', 'Polaroid mini'));
    eq([46.0, 62.0], [$mini['window'][2], $mini['window'][3]]);
    eq([4.5, 85.0, 79.0, 22.0], Design::captionBand($sq, 88, 107));
    // thông số hỏng → mặc định an toàn, vùng ảnh vẫn ≥ 10 mm
    $bad = Design::polaroidSpec(['w_mm' => 60, 'h_mm' => 70, 'spec' => '{"border":[40,40,40,40],"fonts":["comic"],"font_mm":99,"color":"red"}']);
    ok($bad['window'][2] >= 10 && $bad['window'][3] >= 10, 'vùng ảnh tối thiểu');
    eq(TextRender::FACES, $bad['fonts']);
    eq(15.0, $bad['font_mm']);
    eq('#ffffff', $bad['color']);
    eq('xin chào', Design::caption("  xin \t chào\n ", 40));
    eq('a b', Design::caption("a\u{202E}b", 40), 'bỏ ký tự đảo chiều');
    eq(null, Design::caption(str_repeat('á', 41), 40));
    eq('', Design::caption(['mảng'], 40));
});

test('phông chú thích: đọc bảng cmap (khớp fontTools), ký tự thiếu được báo trước (emoji, chữ Hán phồn thể hiếm)', function () {
    $n = 0;
    foreach (FontCmap::ranges(TextRender::font('cjk')) as [$a, $b]) {
        $n += $b - $a + 1;
    }
    eq(18864, $n, 'số chữ của text-cjk.otf (fontTools getBestCmap)');
    ok(FontCmap::has(TextRender::font('hand'), 0x1EA5), 'Pangolin có "ấ"');
    ok(FontCmap::has(TextRender::font('serif'), 0x0416), 'Noto Serif có "Ж"');
    eq([], FontCmap::parse('không phải phông'));
    foreach (TextRender::FACES as $f) {
        eq([], TextRender::missing('Kỷ niệm Nha Trang · 芽庄之旅 · 나트랑 여행 · Привет, Нячанг! 1–2 ₫', $f), 'đủ chữ 5 ngôn ngữ: ' . $f);
    }
    eq(['😀'], TextRender::missing('Vui quá 😀😀', 'hand'));
    eq(['龘'], TextRender::missing('龘', 'sans'), 'chữ Hán ngoài GB2312');
    // tiếng Hàn ngắt ở khoảng trắng, không cắt giữa từ
    $lines = TextRender::wrap('나트랑 여행 사진', 40, (int) (TextRender::width('나트랑 여행', 40) + 2));
    eq(['나트랑 여행', '사진'], $lines);
});

test('giỏ: dòng polaroid hợp lệ — khung cắt theo vùng ảnh, chú thích chuẩn hoá, lưu kèm thông số thẻ; lỗi chú thích dài / ký tự không in được', function () {
    $o = Orders::createDraft('vi');
    $p = part_photo($o, 3000, 2000);
    $sz = dsize('polaroid', 'Polaroid vuông cổ điển');
    $byId = Orders::photosById((int) $o['id']);
    $c = Cart::items([['photo_id' => $p['id'], 'size_id' => $sz['id'], 'qty' => 2, 'params' => ['caption' => '  Nha   Trang ', 'font' => 'serif']]], $byId);
    eq([], $c['errors']);
    $it = $c['items'][0];
    eq('Nha Trang', $it['params']['caption']);
    eq('serif', $it['params']['font']);
    eq([4.5, 6.0, 4.5, 22.0], array_map('floatval', $it['params']['card']['border']));
    near(1.0, ($it['crop']['w'] * 3000) / ($it['crop']['h'] * 2000), 1e-6, 'khung cắt vuông như vùng ảnh 79×79');
    eq(1, $it['pieces']);
    // khung cắt sai tỉ lệ → khung mặc định; phông không cho chọn → phông mặc định của kiểu
    $c = Cart::items([['photo_id' => $p['id'], 'size_id' => $sz['id'], 'qty' => 1, 'crop' => ['x' => 0, 'y' => 0, 'w' => 100, 'h' => 100], 'params' => ['font' => 'comic']]], $byId);
    near(1.0, ($c['items'][0]['crop']['w'] * 3000) / ($c['items'][0]['crop']['h'] * 2000), 1e-6);
    eq('hand', $c['items'][0]['params']['font']);
    eq('', $c['items'][0]['params']['caption']);
    eq(['design' => 'caption_long'], Cart::items([['photo_id' => $p['id'], 'size_id' => $sz['id'], 'qty' => 1, 'params' => ['caption' => str_repeat('a', 41)]]], $byId)['errors']);
    eq(['design' => 'caption_glyphs'], Cart::items([['photo_id' => $p['id'], 'size_id' => $sz['id'], 'qty' => 1, 'params' => ['caption' => 'Đẹp 😍']]], $byId)['errors']);
    // ảnh không thuộc đơn bị bỏ qua; ảnh thẻ đã xử lý không dùng làm polaroid
    $other = part_photo(Orders::createDraft('vi'));
    eq(['photos' => 'empty'], Cart::items([['photo_id' => $other['id'], 'size_id' => $sz['id'], 'qty' => 1]], $byId)['errors']);
    // loại bị tắt: khổ không còn hợp lệ
    Db::run("UPDATE product_types SET enabled = 0 WHERE code = 'polaroid'");
    Catalog::flush();
    eq(['size' => 'invalid'], Cart::items([['photo_id' => $p['id'], 'size_id' => $sz['id'], 'qty' => 1]], $byId)['errors']);
});

test('giỏ: dòng collage — đủ ảnh mọi ô, khung cắt từng ô, khoảng cách / bo góc / màu nền giới hạn, lưu ô bố cục; lỗi thiếu ô, ảnh lạ, bố cục tắt', function () {
    $o = Orders::createDraft('vi');
    $ps = [part_photo($o, 3000, 2000), part_photo($o, 2000, 3000), part_photo($o, 1600, 1600), part_photo($o, 300, 200)];
    $sz = dsize('collage', 'Collage 10×15');
    $lay = layout_id('Lưới 4 ô');
    $byId = Orders::photosById((int) $o['id']);
    $cells = array_map(fn ($p) => ['p' => (int) $p['id'], 'c' => null], $ps);
    $line = ['photo_id' => $ps[0]['id'], 'size_id' => $sz['id'], 'qty' => 1, 'params' => ['layout' => $lay, 'gap' => 7.3, 'radius' => 1.2, 'bg' => '#123456', 'caption' => 'Hè 2026', 'cells' => $cells]];
    $c = Cart::items([$line], $byId);
    eq([], $c['errors']);
    $p = $c['items'][0]['params'];
    eq(5.0, (float) $p['gap'], 'khoảng cách tối đa 5 mm');
    eq(1.0, (float) $p['radius'], 'bo góc làm tròn 0,5 mm');
    eq('#ffffff', $p['bg'], 'màu nền ngoài bảng màu → trắng');
    eq(4, count($p['cells']));
    eq([50.0, 50.0, 50.0, 50.0], array_map('floatval', $p['cells'][3]['r']));
    ok($c['items'][0]['low_res'], 'ô có ảnh 300×200 bị cảnh báo ảnh nhỏ');
    eq(4, count($c['items'][0]['photos']));
    // khung cắt mỗi ô đúng tỉ lệ ô (có dải chú thích)
    $rects = Design::cellRects([[0, 0, 50, 50], [50, 0, 50, 50], [0, 50, 50, 50], [50, 50, 50, 50]], 100, 150, 5, Design::collageBand(100, 150));
    foreach ($p['cells'] as $i => $cell) {
        $ph = $byId[$cell['p']];
        near($rects[$i][2] / $rects[$i][3], ($cell['c']['w'] * $ph['w_px']) / ($cell['c']['h'] * $ph['h_px']), 2e-3, 'tỉ lệ ô ' . $i);
    }
    // ngang
    $land = Cart::items([['params' => ['land' => true] + $line['params']] + $line], $byId)['items'][0];
    eq([150.0, 100.0], Design::paper('collage', 100, 150, $land['params']));
    // thiếu ô / ảnh ô đầu không khớp ảnh dòng / ảnh của đơn khác / bố cục tắt
    eq(['design' => 'cells'], Cart::items([['params' => ['cells' => array_slice($cells, 0, 3)] + $line['params']] + $line], $byId)['errors']);
    eq(['design' => 'cells'], Cart::items([['photo_id' => $ps[1]['id']] + $line], $byId)['errors']);
    $foreign = part_photo(Orders::createDraft('vi'));
    $bad = $cells;
    $bad[2]['p'] = (int) $foreign['id'];
    eq(['design' => 'cells'], Cart::items([['params' => ['cells' => $bad] + $line['params']] + $line], $byId)['errors']);
    Db::run('UPDATE layouts SET enabled = 0 WHERE id = ?', [$lay]);
    eq(['design' => 'invalid'], Cart::items([$line], $byId)['errors']);
});

test('giỏ: dòng sticker — hình dạng theo cài đặt, ngang chỉ với cỡ chữ nhật; in trên decal (chất liệu riêng → tờ riêng)', function () {
    $o = Orders::createDraft('vi');
    $p = part_photo($o, 2000, 2000);
    $byId = Orders::photosById((int) $o['id']);
    $sq = dsize('sticker', 'Sticker 5×5');
    $rect = dsize('sticker', 'Sticker 5×7');
    eq(2, (int) $sq['media_id']);
    $c = Cart::items([['photo_id' => $p['id'], 'size_id' => $sq['id'], 'qty' => 3, 'params' => ['shape' => 'circle', 'land' => true]]], $byId);
    eq(['shape' => 'circle', 'land' => false], $c['items'][0]['params']);
    $c = Cart::items([['photo_id' => $p['id'], 'size_id' => $rect['id'], 'qty' => 1, 'params' => ['shape' => 'rounded', 'land' => true]]], $byId);
    eq(['shape' => 'rounded', 'land' => true], $c['items'][0]['params']);
    near(70 / 50, ($c['items'][0]['crop']['w'] * 2000) / ($c['items'][0]['crop']['h'] * 2000), 1e-6, 'sticker ngang 70×50');
    Settings::set('sticker_shapes', 'rect');
    eq(['shape' => 'rect', 'land' => false], Cart::items([['photo_id' => $p['id'], 'size_id' => $sq['id'], 'qty' => 1, 'params' => ['shape' => 'circle']]], $byId)['items'][0]['params']);
    // 1 tấm 10×15 + 1 sticker: giấy ảnh và decal không ghép chung tờ
    $p2 = Orders::addPhoto($o, Images::store(make_jpeg(3000, 2000)), 'in.jpg');
    $c = Cart::items([['photo_id' => $p2['id'], 'size_id' => 3, 'qty' => 1], ['photo_id' => $p['id'], 'size_id' => $sq['id'], 'qty' => 1]], Orders::photosById((int) $o['id']));
    eq(2, Cart::sheets($c['items']));
});

test('dựng polaroid 300 DPI: đúng điểm ảnh, viền màu thẻ, ảnh trong vùng ảnh, phần tràn màu viền; chú thích tiếng Việt, Trung, Hàn, Nga in ra chữ (SPEC 19.7)', function () {
    $o = Orders::createDraft('vi');
    $p = part_photo($o, 2000, 2000, [200, 30, 40]);
    $sz = dsize('polaroid', 'Polaroid vuông cổ điển');
    $byId = Orders::photosById((int) $o['id']);
    $inks = [];
    foreach (['Kỷ niệm Nha Trang', '芽庄之旅', '나트랑 여행', 'Привет из Нячанга', ''] as $cap) {
        $it = Cart::items([['photo_id' => $p['id'], 'size_id' => $sz['id'], 'qty' => 1, 'params' => ['caption' => $cap]]], $byId)['items'][0];
        $im = render_line($it);
        eq([Images::pxF(88), Images::pxF(107)], [imagesx($im), imagesy($im)]);
        dclose_rgb([255, 255, 255], dpx_at($im, 2, 2), 0, 'viền trắng');
        dclose_rgb([200, 30, 40], dpx_at($im, 44, 45), 12, 'giữa vùng ảnh là ảnh');
        dclose_rgb([255, 255, 255], dpx_at($im, 44, 107 - 2), 0, 'mép dưới thẻ');
        [$bx, $by, $bw, $bh] = Design::captionBand(Design::polaroidSpec($sz), 88, 107);
        $inks[$cap] = ink_in($im, [$bx, $by + 0.5, $bw, $bh - 0.5]);
        imagedestroy($im);
    }
    eq(0, $inks[''], 'không chú thích: viền dưới trống');
    foreach (['Kỷ niệm Nha Trang', '芽庄之旅', '나트랑 여행', 'Привет из Нячанга'] as $cap) {
        ok($inks[$cap] > 300, 'chú thích "' . $cap . '" có chữ trong dải chú thích (' . $inks[$cap] . ')');
        eq([], TextRender::missing($cap, 'hand'), 'phông vẽ được mọi chữ của "' . $cap . '"');
    }
    // phần tràn 1 mm: màu viền thẻ
    $it = Cart::items([['photo_id' => $p['id'], 'size_id' => $sz['id'], 'qty' => 1]], $byId)['items'][0];
    $im = render_line($it, 300, [1.0, 1.0, 1.0, 1.0]);
    eq([Images::pxF(90), Images::pxF(109)], [imagesx($im), imagesy($im)]);
    dclose_rgb([255, 255, 255], dpx_at($im, 0.3, 0.3), 0, 'phần tràn');
});

test('dựng collage: mỗi ô đúng ảnh của nó, khoảng cách và góc bo là màu nền, chú thích ở dải dưới', function () {
    $o = Orders::createDraft('vi');
    $colors = [[220, 20, 20], [20, 160, 40], [30, 60, 220], [240, 200, 0]];
    $ps = array_map(fn ($c) => part_photo($o, 1800, 1800, $c), $colors);
    $sz = dsize('collage', 'Collage 10×15');
    $line = ['photo_id' => $ps[0]['id'], 'size_id' => $sz['id'], 'qty' => 1, 'params' => [
        'layout' => layout_id('Lưới 4 ô'), 'gap' => 4, 'radius' => 3, 'bg' => '#1c1c1c', 'caption' => 'Hè 2026 · 夏天',
        'cells' => array_map(fn ($p) => ['p' => (int) $p['id'], 'c' => null], $ps)]];
    $it = Cart::items([$line], Orders::photosById((int) $o['id']))['items'][0];
    $im = render_line($it);
    eq([Images::pxF(100), Images::pxF(150)], [imagesx($im), imagesy($im)]);
    $band = Design::collageBand(100, 150);
    $rects = Design::cellRects([[0, 0, 50, 50], [50, 0, 50, 50], [0, 50, 50, 50], [50, 50, 50, 50]], 100, 150, 4, $band);
    foreach ($rects as $i => [$x, $y, $w, $h]) {
        dclose_rgb($colors[$i], dpx_at($im, $x + $w / 2, $y + $h / 2), 14, 'ô ' . ($i + 1));
        dclose_rgb([28, 28, 28], dpx_at($im, $x + 0.2, $y + 0.2), 6, 'góc bo ô ' . ($i + 1) . ' là màu nền');
    }
    dclose_rgb([28, 28, 28], dpx_at($im, 50, 30), 6, 'khoảng giữa hai ô');
    dclose_rgb([28, 28, 28], dpx_at($im, 1, 75), 6, 'mép ngoài');
    // nền tối → chữ sáng
    $light = 0;
    $k = 300 / 25.4;
    for ($x = (int) (10 * $k); $x < (int) (90 * $k); $x += 2) {
        for ($y = (int) ((150 - $band) * $k); $y < (int) (150 * $k); $y += 2) {
            $c = imagecolorat($im, $x, $y);
            $light += (($c >> 16) & 255) > 180 ? 1 : 0;
        }
    }
    ok($light > 200, 'chú thích sáng trên nền tối');
    imagedestroy($im);
});

test('dựng sticker: tròn — ngoài hình trắng (decal không in), ảnh tràn qua đường cắt, đường cắt xám nhạt; vuông góc có đường cắt ở mép', function () {
    $o = Orders::createDraft('vi');
    $p = part_photo($o, 1500, 1500, [20, 90, 200]);
    $byId = Orders::photosById((int) $o['id']);
    $sz = dsize('sticker', 'Sticker 5×5');
    $it = Cart::items([['photo_id' => $p['id'], 'size_id' => $sz['id'], 'qty' => 1, 'params' => ['shape' => 'circle']]], $byId)['items'][0];
    $im = render_line($it, 300, [1.0, 1.0, 1.0, 1.0]);
    eq([Images::pxF(52), Images::pxF(52)], [imagesx($im), imagesy($im)]);
    dclose_rgb([255, 255, 255], dpx_at($im, 2, 2), 0, 'góc ngoài hình tròn');
    dclose_rgb([20, 90, 200], dpx_at($im, 26, 26), 12, 'tâm');
    // điểm ngay ngoài đường tròn (0,5 mm) vẫn là ảnh — lệch kéo không lộ trắng
    $out = 26 + (25 + 0.5) / sqrt(2);
    dclose_rgb([20, 90, 200], dpx_at($im, $out, $out), 14, 'ảnh tràn qua đường cắt');
    // trên đường cắt: xám nhạt
    $grey = 0;
    for ($a = 0; $a < 360; $a += 15) {
        $x = 26 + 25 * cos(deg2rad($a));
        $y = 26 + 25 * sin(deg2rad($a));
        $c = dpx_at($im, $x, $y);
        $grey += (abs($c[0] - $c[1]) < 20 && abs($c[1] - $c[2]) < 20 && $c[0] > 140 && $c[0] < 215) ? 1 : 0;
    }
    ok($grey >= 20, 'đường cắt xám nhạt bám theo hình tròn (' . $grey . '/24)');
    imagedestroy($im);
    $it = Cart::items([['photo_id' => $p['id'], 'size_id' => $sz['id'], 'qty' => 1, 'params' => ['shape' => 'rect']]], $byId)['items'][0];
    $im = render_line($it, 300, [1.0, 1.0, 1.0, 1.0]);
    dclose_rgb([20, 90, 200], dpx_at($im, 0.3, 0.3), 14, 'vuông góc: phần tràn là ảnh');
    $c = dpx_at($im, 1, 26);
    ok($c[0] > 140 && abs($c[0] - $c[2]) < 25, 'đường cắt ở mép trái');
    imagedestroy($im);
    $it = Cart::items([['photo_id' => $p['id'], 'size_id' => $sz['id'], 'qty' => 1, 'params' => ['shape' => 'rounded']]], $byId)['items'][0];
    $im = render_line($it, 300, [1.0, 1.0, 1.0, 1.0]);
    dclose_rgb([255, 255, 255], dpx_at($im, 1.2, 1.2), 0, 'bo góc: góc ngoài trắng');
    dclose_rgb([20, 90, 200], dpx_at($im, 26, 1.5), 14, 'bo góc: giữa cạnh là ảnh');
    imagedestroy($im);
    // ảnh đã xoá: không dựng được
    Images::delete((string) $p['file']);
    throws(App\HttpException::class, fn () => render_line($it), 'photos_deleted');
});

test('đặt đơn polaroid + collage + sticker + ảnh in thường: lưu dòng, giữ ảnh đang dùng, xoá ảnh bỏ dở; file in, PHIEU-IN, xem trước dòng; "In lại đơn này" giữ collage', function () {
    $o = Orders::createDraft('vi');
    $ps = [part_photo($o, 2000, 2000), part_photo($o, 2400, 1600), part_photo($o, 1600, 2400), part_photo($o, 1800, 1800)];
    $unused = part_photo($o);
    $print = Orders::addPhoto($o, Images::store(make_jpeg(3000, 2000)), 'in.jpg');
    $lines = [
        ['photo_id' => $print['id'], 'size_id' => 3, 'qty' => 1],
        ['photo_id' => $ps[0]['id'], 'size_id' => dsize('polaroid', 'Polaroid mini')['id'], 'qty' => 2, 'params' => ['caption' => 'Kỷ niệm 芽庄', 'font' => 'hand']],
        ['photo_id' => $ps[1]['id'], 'size_id' => dsize('collage', 'Collage 13×18')['id'], 'qty' => 1, 'params' => ['layout' => layout_id('1 lớn + 2 nhỏ'), 'gap' => 2,
            'cells' => [['p' => $ps[1]['id']], ['p' => $ps[2]['id']], ['p' => $ps[3]['id']]]]],
        ['photo_id' => $ps[3]['id'], 'size_id' => dsize('sticker', 'Sticker 4×4')['id'], 'qty' => 6, 'params' => ['shape' => 'circle']],
    ];
    $r = Orders::submit(Orders::find((int) $o['id']), ['lines' => $lines, 'method' => 'pickup', 'slot' => App\Schedule::current(3)[0]['value'], 'name' => 'Khách Polaroid', 'phone' => '0905123456']);
    eq([], $r['errors']);
    $ord = $r['order'];
    eq(1 + 2 + 1 + 6, (int) $ord['qty_total']);
    eq(5000 + 2 * 10000 + 25000 + 6 * 5000, (int) $ord['total']);
    $items = Orders::items((int) $ord['id']);
    eq(['print', 'polaroid', 'collage', 'sticker'], array_column($items, 'product_type'));
    eq('Kỷ niệm 芽庄', Design::params($items[1]['params'])['caption']);
    eq(3, count(Design::params($items[2]['params'])['cells']));
    eq([(int) $ps[1]['id'], (int) $ps[2]['id'], (int) $ps[3]['id']], Design::photoIds($items[2]));
    $kept = array_map('intval', array_column(Orders::photos((int) $ord['id']), 'id'));
    ok(!in_array((int) $unused['id'], $kept, true), 'ảnh tải lên rồi bỏ bị xoá khi chốt đơn');
    eq(5, count($kept));
    ok(str_contains(Design::describe($items[3]), 'tròn'));
    // trả tiền → file in: sticker nằm trên tờ decal riêng
    $paid = Orders::transition((int) $ord['id'], 'paid', 'test');
    ok(PrintFiles::build((int) $paid['id']));
    $sheets = PrintFiles::sheets((int) $paid['id']);
    $media = array_count_values(array_map(fn ($s) => (int) $s['media_id'], $sheets));
    ok(($media[2] ?? 0) >= 1, 'có tờ decal');
    ok(($media[1] ?? 0) >= 1, 'có tờ giấy ảnh');
    ok(is_file(PrintFiles::pdfPath(Orders::find((int) $paid['id']))), 'có PDF');
    $pack = PrintPack::build(Orders::find((int) $paid['id']));
    $zip = new ZipArchive();
    ok($zip->open($pack['path']) === true);
    $txt = (string) $zip->getFromName('PHIEU-IN.txt');
    ok(str_contains($txt, 'polaroid (chú thích "Kỷ niệm 芽庄")'), 'phiếu in ghi chú thích');
    ok(str_contains($txt, 'collage (3 ô'), 'phiếu in ghi collage');
    ok(str_contains($txt, 'sticker trên decal (tròn)'), 'phiếu in ghi sticker');
    $zip->close();
    @unlink($pack['path']);
    // "In lại đơn này": collage trỏ tới bản sao ảnh
    Orders::transition((int) $paid['id'], 'printing', 'test');
    $draft = Orders::reorder(Orders::find((int) $paid['id']));
    $copy = array_values(array_filter(Orders::items((int) $draft['id']), fn ($it) => $it['product_type'] === 'collage'))[0];
    $ids = Design::photoIds($copy);
    eq(3, count($ids));
    $draftPhotos = Orders::photosById((int) $draft['id']);
    foreach ($ids as $id) {
        ok(isset($draftPhotos[$id]), 'ảnh ô thuộc bản nháp mới');
    }
    $dl = array_values(array_filter(Orders::draftLines((int) $draft['id']), fn ($l) => $l['type'] === 'collage'))[0];
    ok(!isset($dl['params']['cells'][0]['r']), 'gửi lại trang đặt không kèm ô bố cục');
    eq([], Cart::items([$dl], $draftPhotos)['errors'], 'dòng gợi ý dùng lại được');
});

test('chủ tiệm sửa đơn: dòng polaroid giữ kiểu, ảnh, khung cắt, chú thích; chỉ đổi số lượng', function () {
    $o = Orders::createDraft('vi');
    $p = part_photo($o, 2000, 2000);
    $sz = dsize('polaroid', 'Polaroid vuông cổ điển');
    $r = Orders::submit(Orders::find((int) $o['id']), ['lines' => [['photo_id' => $p['id'], 'size_id' => $sz['id'], 'qty' => 1, 'params' => ['caption' => 'Giữ nguyên']]],
        'method' => 'pickup', 'slot' => App\Schedule::current(1)[0]['value'], 'name' => 'Khách', 'phone' => '0905123456']);
    eq([], $r['errors']);
    $it = Orders::items((int) $r['order']['id'])[0];
    $line = ['photo_id' => (int) $it['photo_id'], 'size_id' => (int) $it['size_id'], 'qty' => 3, 'addons' => [], 'fit' => 'fill',
        'crop' => ['x' => $it['crop_x'], 'y' => $it['crop_y'], 'w' => $it['crop_w'], 'h' => $it['crop_h']], 'params' => Orders::lineParams($it)];
    $e = Orders::edit((int) $r['order']['id'], [$line], 'chủ tiệm', 'khách lấy thêm');
    eq([], $e['errors']);
    $after = Orders::items((int) $r['order']['id'])[0];
    eq(3, (int) $after['qty']);
    eq('Giữ nguyên', Design::params($after['params'])['caption']);
    near((float) $it['crop_x'], (float) $after['crop_x'], 1e-4);
    eq(45000, (int) Orders::find((int) $r['order']['id'])['total']);
});
