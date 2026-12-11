<?php
// Giai đoạn 4 · SPEC 3.3, 3.4, 9: quản lý màu, chỉnh ảnh từng dòng, làm nét, xem bản in, cắt thông minh.
use App\Color;
use App\Db;
use App\Images;
use App\Orders;
use App\Settings;

const FX_COLOR = APP_ROOT . '/tests/fixtures/color';

function px_at(GdImage $im, int $x, int $y): array
{
    $c = imagecolorsforindex($im, imagecolorat($im, $x, $y));
    return [$c['red'], $c['green'], $c['blue']];
}
function close_rgb(array $want, array $got, int $tol, string $msg): void
{
    foreach ([0, 1, 2] as $i) {
        near((float) $want[$i], (float) $got[$i], $tol, "$msg kênh $i: " . json_encode($got));
    }
}
function tmp_copy(string $src): string
{
    $t = tempnam(sys_get_temp_dir(), 'q');
    copy($src, $t);
    return $t;
}

test('đọc hồ sơ màu: ảnh Display P3 nhận ra, ảnh không có hồ sơ coi là sRGB', function () {
    $icc = Color::iccFromFile(FX_COLOR . '/p3.jpg');
    ok($icc !== null);
    eq(['name' => 'Display P3', 'space' => 'RGB'], Color::describe($icc));
    ok(!Color::isSrgb($icc));
    eq(null, Color::iccFromFile(APP_ROOT . '/tests/fixtures/faces/astronaut.jpg'));
    ok(Color::isSrgb(null));
    ok(Color::isSrgb(Color::srgbProfile()), 'hồ sơ sRGB đi kèm repo được nhận là sRGB');
});

test('SPEC 9 · ảnh P3: có Imagick → chuyển sang sRGB khớp màu mẫu (Little CMS); không có → giữ nguyên và đánh dấu', function () {
    $fx = json_decode((string) file_get_contents(FX_COLOR . '/expected.json'), true);
    if (Color::canConvert()) {
        $r = Images::store(tmp_copy(FX_COLOR . '/p3.jpg'));
        eq('converted', $r['color']);
        eq('Display P3', $r['icc']);
        $im = imagecreatefromjpeg((string) Images::path('uploads', $r['file']));
        foreach ($fx['points'] as $i => [$x, $y]) {
            close_rgb($fx['srgb'][$i], px_at($im, $x, $y), 4, "ô $i");
        }
        ok(abs(px_at($im, 100, 100)[0] - $fx['p3_input'][0][0]) >= 10, 'màu đã đổi so với số liệu P3 gốc');
    }
    Color::$forceNoImagick = true;
    try {
        $r = Images::store(tmp_copy(FX_COLOR . '/p3.jpg'));
        eq('unconverted', $r['color'], 'không Imagick: đánh dấu chưa chuyển (trình duyệt khách đã chuyển trước khi gửi)');
        $im = imagecreatefromjpeg((string) Images::path('uploads', $r['file']));
        close_rgb($fx['p3_input'][0], px_at($im, 100, 100), 4, 'giữ nguyên số liệu');
    } finally {
        Color::$forceNoImagick = null;
    }
    $plain = Images::store(make_jpeg(400, 300));
    eq('srgb', $plain['color']);
    eq(null, $plain['icc']);
});

test('file in luôn nhúng hồ sơ sRGB (JPEG) và PDF dùng ICCBased', function () {
    $o = make_order();
    $it = Orders::items((int) $o['id'])[0];
    $photo = Orders::photosById((int) $o['id'])[(int) $it['photo_id']];
    $path = Images::renderPrint($photo, $it);
    ok(Color::isSrgb(Color::iccFromFile($path)) && Color::iccFromFile($path) !== null, 'JPEG có hồ sơ sRGB');
    $tmp = tempnam(sys_get_temp_dir(), 'pdf');
    $pdf = new App\Pdf($tmp, 'x');
    $pdf->page(210, 297);
    $pdf->jpeg($path, 10, 10, 100, 150);
    $pdf->close();
    $data = (string) file_get_contents($tmp);
    ok(str_contains($data, '/ICCBased') && str_contains($data, '/N 3'), 'PDF đánh dấu sRGB');
    ok(!str_contains($data, '/ColorSpace /DeviceRGB'), 'không còn DeviceRGB cho ảnh màu');
    Orders::removePrintDir((int) $o['id']);
});

/** Ảnh 1800×1200: nửa trái đỏ, nửa phải xanh dương; có ngày chụp. */
function two_tone_photo(): array
{
    $src = imagecreatetruecolor(1800, 1200);
    imagefilledrectangle($src, 0, 0, 899, 1199, imagecolorallocate($src, 220, 20, 20));
    imagefilledrectangle($src, 900, 0, 1799, 1199, imagecolorallocate($src, 20, 20, 220));
    $tmp = tempnam(sys_get_temp_dir(), 'tt') . '.jpg';
    imagejpeg($src, $tmp, 95);
    $r = Images::store($tmp);
    return ['file' => $r['file'], 'w_px' => 1800, 'h_px' => 1200, 'taken_at' => '2025-07-14 18:30:05', 'faces' => null];
}
function line_item(array $params, string $fit = 'fill', ?array $crop = null): array
{
    $c = $crop ?? ['x' => 0, 'y' => 0, 'w' => 100, 'h' => 100];
    return ['fit_mode' => $fit, 'w_mm' => 100, 'h_mm' => 150, 'params' => json_encode($params), 'crop_x' => $c['x'], 'crop_y' => $c['y'], 'crop_w' => $c['w'], 'crop_h' => $c['h']];
}

test('SPEC 3.3 · xoay 90°, giấy dọc, đen trắng, viền 5 mm, ghi ngày chụp màu cam', function () {
    $ph = two_tone_photo();
    $g = Images::lineGeometry($ph, 100, 150, ['rotate' => 90], 'fill', null, false);
    eq([1200, 1800, 100.0, 150.0], [$g['rw'], $g['rh'], $g['pw'], $g['ph']], 'ảnh ngang xoay 90° → dọc, giấy dọc');
    $item = line_item(['rotate' => 90], 'fill', $g['crop']);
    $im = Images::lineImage($ph, $item, $g['pw'], $g['ph'], [0, 0, 0, 0], 300);
    eq([1181, 1772], [imagesx($im), imagesy($im)]);
    ok(px_at($im, 590, 300)[0] > 180, 'nửa trên đỏ (xoay theo chiều kim đồng hồ)');
    ok(px_at($im, 590, 1500)[2] > 180, 'nửa dưới xanh');
    $bw = Images::lineImage($ph, line_item(['rotate' => 90, 'filter' => 'bw', 'border' => 5, 'date' => true], 'fill', $g['crop']), 100, 150, [0, 0, 0, 0], 300);
    $c = px_at($bw, 590, 300);
    ok(abs($c[0] - $c[2]) < 8, 'đen trắng');
    eq([255, 255, 255], px_at($bw, 25, 900), 'viền trắng 5 mm (59 px)');
    // ngày chụp: có điểm màu cam ở góc dưới phải trong vùng ảnh
    $orange = 0;
    for ($x = 820; $x < 1110; $x += 2) {
        for ($y = 1560; $y < 1700; $y += 2) {
            [$r, $gg, $b] = px_at($bw, $x, $y);
            $orange += ($r > 200 && $gg > 90 && $gg < 190 && $b < 90) ? 1 : 0;
        }
    }
    ok($orange > 30, "có chữ ngày cam ($orange điểm)");
});

test('giấy ngang theo lựa chọn của khách dù ảnh dọc; giữ trọn ảnh không cắt', function () {
    $ph = two_tone_photo();
    $g = Images::lineGeometry($ph, 100, 150, ['rotate' => 90, 'landscape' => true], 'fit', null, false);
    eq([150.0, 100.0], [$g['pw'], $g['ph']]);
    $im = Images::lineImage($ph, line_item(['rotate' => 90, 'landscape' => true], 'fit'), $g['pw'], $g['ph'], [0, 0, 0, 0], 100);
    eq([591, 394], [imagesx($im), imagesy($im)]);
    eq([255, 255, 255], px_at($im, 10, 200), 'ảnh dọc giữ trọn trên giấy ngang: hai bên trắng');
});

test('làm nét: bật thì mép sắc hơn tắt; thu nhỏ nhiều bước đúng kích thước', function () {
    $ph = two_tone_photo();
    $item = line_item([]);
    Settings::set('sharpen', '0');
    $a = Images::lineImage($ph, $item, 150, 100, [0, 0, 0, 0], 300);
    Settings::set('sharpen', '1');
    Settings::flush();
    $b = Images::lineImage($ph, $item, 150, 100, [0, 0, 0, 0], 300);
    $edge = fn (GdImage $im) => abs(px_at($im, 880, 500)[0] - px_at($im, 892, 500)[0]);
    ok($edge($b) >= $edge($a), 'làm nét không làm mép mềm đi');
    $diff = 0;
    for ($x = 870; $x < 900; $x++) {
        $diff += abs(px_at($a, $x, 500)[0] - px_at($b, $x, 500)[0]);
    }
    ok($diff > 0, 'làm nét có tác dụng');
    $dst = imagecreatetruecolor(100, 67);
    $src = imagecreatetruecolor(1800, 1200);
    Images::resample($dst, $src, 0, 0, 0, 0, 1800, 1200, 100, 67);
    eq([100, 67], [imagesx($dst), imagesy($dst)]);
});

test('cạnh dài tối đa đủ cho A4 300 DPI, trong khoảng 3600–4800', function () {
    $e = Images::maxEdge();
    ok($e >= 3600 && $e <= 4800);
    ok($e >= Images::px(297), 'A4 không thiếu điểm ảnh');
});

test('đơn lưu tham số chỉnh ảnh; ngày chụp bị bỏ khi ảnh không có ngày; cắt thông minh theo khuôn mặt đã lưu', function () {
    $o = App\Orders::createDraft('vi');
    $p1 = Orders::addPhoto($o, Images::store(make_jpeg(1800, 700)), 'a.jpg', null, '[[0.03,0.2,0.12,0.4]]');
    $p2 = Orders::addPhoto($o, Images::store(make_jpeg(1800, 700)), 'b.jpg', '2025-01-02 03:04:05');
    $slot = App\Schedule::current(2)[0]['value'];
    $r = Orders::submit(Orders::find((int) $o['id']), ['lines' => [
        ['photo_id' => $p1['id'], 'size_id' => 3, 'qty' => 1, 'date' => true, 'filter' => 'sepia'],
        ['photo_id' => $p2['id'], 'size_id' => 3, 'qty' => 1, 'date' => true, 'rotate' => 270, 'border' => 3],
    ], 'method' => 'pickup', 'slot' => $slot, 'name' => 'Khách', 'phone' => '0905123456']);
    eq([], $r['errors']);
    [$a, $b] = Orders::items((int) $o['id']);
    eq(['rotate' => 0, 'landscape' => null, 'filter' => 'sepia', 'border' => 0, 'date' => false], Images::params($a['params']), 'ảnh không có ngày chụp → bỏ ghi ngày');
    eq(['rotate' => 270, 'landscape' => null, 'filter' => 'none', 'border' => 3, 'date' => true], Images::params($b['params']));
    // ảnh 1800×700 trên giấy 10×15 ngang (150×100): khung rộng 96.25% → mặt sát mép trái được giữ trọn
    ok((float) $a['crop_x'] <= 3 - 0.15 * 12 + 0.001, 'khung dịch sang trái giữ mặt: x=' . $a['crop_x']);
    Settings::set('smart_crop', '0');
    Settings::flush();
    $g = Images::lineGeometry(Db::one('SELECT * FROM order_photos WHERE id = ?', [$p1['id']]), 100, 150, [], 'fill', null, false);
    eq(Images::cropIn(1800, 700, 150, 100), $g['crop'], 'tắt cắt thông minh: đặt giữa');
    // khách sửa lại / admin sửa đơn giữ tham số
    eq('sepia', Orders::draftLines((int) $o['id'])[0]['filter']);
});

test('ảnh xem trước: đúng hướng giấy, 80 DPI, có cache, xoá cùng ảnh', function () {
    $ph = two_tone_photo();
    $it = ['photo' => $ph, 'fit' => 'fill', 'size' => ['w_mm' => 100, 'h_mm' => 150], 'params' => Images::params(['rotate' => 90, 'border' => 3]),
        'crop' => Images::lineGeometry($ph, 100, 150, ['rotate' => 90], 'fill', null, false)['crop']];
    $path = Images::preview($it);
    $info = getimagesize($path);
    eq([Images::pxF(100, 80), Images::pxF(150, 80)], [$info[0], $info[1]]);
    eq($path, Images::preview($it), 'lần hai dùng cache');
    Images::delete($ph['file']);
    ok(!is_file($path), 'xoá ảnh thì xoá luôn ảnh xem trước');
});
