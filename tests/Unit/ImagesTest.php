<?php
use App\HttpException;
use App\Images;

test('lưu ảnh JPEG, tạo thumbnail', function () {
    $r = Images::store(make_jpeg(3000, 2000));
    eq(3000, $r['w']);
    eq(2000, $r['h']);
    ok(Images::path('uploads', $r['file']) !== null);
    $t = getimagesize(Images::path('thumbs', $r['file']));
    eq(640, $t[0]);
});

test('ảnh quá 3600 px được thu nhỏ', function () {
    $r = Images::store(make_jpeg(4800, 3200));
    eq(3600, $r['w']);
    eq(2400, $r['h']);
});

test('PNG trong suốt → nền trắng, lưu thành JPEG', function () {
    $p = tempnam(sys_get_temp_dir(), 'png');
    $im = imagecreatetruecolor(400, 300);
    imagesavealpha($im, true);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    imagepng($im, $p);
    $r = Images::store($p);
    $j = imagecreatefromjpeg(Images::path('uploads', $r['file']));
    $c = imagecolorsforindex($j, imagecolorat($j, 10, 10));
    ok($c['red'] > 245 && $c['green'] > 245 && $c['blue'] > 245, 'nền trắng');
});

test('T14 · file PHP đổi đuôi .jpg bị từ chối', function () {
    $p = tempnam(sys_get_temp_dir(), 'x') . '.jpg';
    file_put_contents($p, "<?php echo 'hacked'; ?>");
    throws(HttpException::class, fn () => Images::store($p), 'not_an_image');
});

test('T14 · ảnh thật có chèn mã PHP: mã bị loại sau khi mã hoá lại', function () {
    $p = make_jpeg(400, 300);
    file_put_contents($p, file_get_contents($p) . "<?php system('id'); ?>");
    $r = Images::store($p);
    ok(!str_contains((string) file_get_contents(Images::path('uploads', $r['file'])), '<?php'));
});

test('file rỗng, quá nhỏ, quá nhiều điểm ảnh', function () {
    $e = tempnam(sys_get_temp_dir(), 'e');
    throws(HttpException::class, fn () => Images::store($e), 'empty_file');
    throws(HttpException::class, fn () => Images::store(make_jpeg(80, 80)), 'image_too_small');
    throws(HttpException::class, fn () => Images::store(make_jpeg(6000, 4500)), 'image_too_many_pixels');
});

test('T04 · ảnh xoay qua EXIF được dựng đúng chiều (đủ 8 hướng)', function () {
    // Ảnh mẫu tests/fixtures/exif/orientation-N.jpg: 600×300, dải ĐỎ ở cạnh TRÁI và dải XANH ở cạnh TRÊN của ảnh gốc,
    // gắn thẻ EXIF Orientation = N. Sau khi lưu, ảnh phải được xoay/lật đúng như máy ảnh muốn hiển thị.
    // [rộng, cao, dải đỏ nằm ở, dải xanh nằm ở]
    $expect = [
        1 => [600, 300, 'left', 'top'],
        2 => [600, 300, 'right', 'top'],
        3 => [600, 300, 'right', 'bottom'],
        4 => [600, 300, 'left', 'bottom'],
        5 => [300, 600, 'top', 'left'],
        6 => [300, 600, 'top', 'right'],
        7 => [300, 600, 'bottom', 'right'],
        8 => [300, 600, 'bottom', 'left'],
    ];
    $red = ['left' => [50, 150], 'right' => [550, 150], 'top' => [150, 50], 'bottom' => [150, 550]];
    $blue = ['top' => [300, 20], 'bottom' => [300, 280], 'left' => [20, 300], 'right' => [280, 300]];
    foreach ($expect as $o => [$w, $h, $redAt, $blueAt]) {
        $r = Images::store(APP_ROOT . "/tests/fixtures/exif/orientation-$o.jpg");
        eq([$w, $h], [$r['w'], $r['h']], "orientation $o: kích thước");
        $im = imagecreatefromjpeg(Images::path('uploads', $r['file']));
        $c = imagecolorsforindex($im, imagecolorat($im, ...$red[$redAt]));
        ok($c['red'] > 200 && $c['green'] < 80 && $c['blue'] < 80, "orientation $o: dải đỏ phải ở $redAt");
        $c = imagecolorsforindex($im, imagecolorat($im, ...$blue[$blueAt]));
        ok($c['blue'] > 200 && $c['red'] < 80, "orientation $o: dải xanh phải ở $blueAt");
        imagedestroy($im);
    }
});

test('khổ giấy xoay theo chiều ảnh', function () {
    eq([150, 100], Images::orientPaper(3000, 2000, 100, 150));
    eq([100, 150], Images::orientPaper(2000, 3000, 100, 150));
    eq([100, 150], Images::orientPaper(2000, 2000, 150, 100), 'ảnh vuông in giấy dọc');
});

test('khung mặc định phủ kín và đặt giữa', function () {
    $c = Images::defaultCrop(4000, 3000, 100, 150); // ảnh 4:3 ngang, giấy ngang 3:2
    near(100, $c['w'], 0.001);
    near(4000 / 1.5 / 3000 * 100, $c['h'], 0.001);
    near((100 - $c['h']) / 2, $c['y'], 0.001);
    $c2 = Images::defaultCrop(3000, 4000, 100, 150); // ảnh dọc 3:4, giấy dọc 2:3
    near(100, $c2['h'], 0.001);
    near(2 / 3 / 0.75 * 100, $c2['w'], 0.001);
});

test('khung sai tỉ lệ hoặc vượt mép bị thay bằng khung mặc định', function () {
    $def = Images::defaultCrop(3000, 2000, 100, 150);
    eq($def, Images::sanitizeCrop(['x' => 0, 'y' => 0, 'w' => 50, 'h' => 80], 3000, 2000, 100, 150, 'fill'));
    eq($def, Images::sanitizeCrop(['x' => 60, 'y' => 0, 'w' => 50, 'h' => 50], 3000, 2000, 100, 150, 'fill'));
    eq($def, Images::sanitizeCrop(['x' => 'a'], 3000, 2000, 100, 150, 'fill'));
    $good = ['x' => 10.0, 'y' => 10.0, 'w' => 50.0, 'h' => 50.0]; // 1500×1000 = 3:2 ✓
    eq($good, Images::sanitizeCrop($good, 3000, 2000, 100, 150, 'fill'));
    eq(['x' => 0.0, 'y' => 0.0, 'w' => 100.0, 'h' => 100.0], Images::sanitizeCrop($good, 3000, 2000, 100, 150, 'fit'));
});

test('T03 · ảnh 600×800 in A4 bị cảnh báo mờ, in 6×9 thì không', function () {
    $c = Images::defaultCrop(600, 800, 210, 297);
    ok(Images::isLowRes(600, 800, $c, 210, 297));
    $c2 = Images::defaultCrop(600, 800, 60, 90);
    ok(!Images::isLowRes(600, 800, $c2, 60, 90));
});

test('T16 · tệp in đúng số điểm ảnh của từng khổ ở 300 DPI', function () {
    $r = Images::store(make_jpeg(3600, 2400));
    $photo = ['id' => 1, 'file' => $r['file'], 'w_px' => 3600, 'h_px' => 2400, 'crop_x' => 0, 'crop_y' => 0, 'crop_w' => 100, 'crop_h' => 100];
    $expect = ['6×9' => [60, 90], '9×12' => [90, 120], '10×15' => [100, 150], '13×18' => [130, 180], '15×21' => [150, 210], 'A4' => [210, 297]];
    foreach ($expect as $name => [$w, $h]) {
        $path = Images::renderPrint($photo + ['w_mm' => $w, 'h_mm' => $h, 'fit_mode' => 'fit'], 999);
        $i = getimagesize($path);
        eq([Images::px($h), Images::px($w)], [$i[0], $i[1]], "khổ $name (giấy ngang theo ảnh ngang)");
        // đo kích thước thật khi in ở 300 DPI, sai số ≤ 1 mm
        near($h, $i[0] / 300 * 25.4, 1.0, "$name chiều dài mm");
        near($w, $i[1] / 300 * 25.4, 1.0, "$name chiều rộng mm");
    }
    \App\Orders::removePrintDir(999);
});

test('tệp in có ghi 300 DPI trong file', function () {
    $r = Images::store(make_jpeg(1800, 1200));
    $path = Images::renderPrint(['id' => 2, 'file' => $r['file'], 'w_px' => 1800, 'h_px' => 1200, 'crop_x' => 0, 'crop_y' => 0, 'crop_w' => 100, 'crop_h' => 100, 'w_mm' => 100, 'h_mm' => 150, 'fit_mode' => 'fill'], 998);
    $bytes = file_get_contents($path);
    // JFIF APP0: đơn vị 1 (DPI), 300×300
    $pos = strpos($bytes, 'JFIF');
    ok($pos !== false);
    eq(1, ord($bytes[$pos + 7]));
    eq(300, unpack('n', substr($bytes, $pos + 8, 2))[1]);
    \App\Orders::removePrintDir(998);
});

test('giữ trọn ảnh: có viền trắng, không cắt', function () {
    $r = Images::store(make_jpeg(3000, 3000));
    $path = Images::renderPrint(['id' => 3, 'file' => $r['file'], 'w_px' => 3000, 'h_px' => 3000, 'crop_x' => 0, 'crop_y' => 0, 'crop_w' => 100, 'crop_h' => 100, 'w_mm' => 100, 'h_mm' => 150, 'fit_mode' => 'fit'], 997);
    $im = imagecreatefromjpeg($path);
    $c = imagecolorsforindex($im, imagecolorat($im, 600, 5));
    ok($c['red'] > 245 && $c['green'] > 245 && $c['blue'] > 245, 'mép trên trắng');
    \App\Orders::removePrintDir(997);
});

test('hình học khớp bộ ca dùng chung với JavaScript (tests/fixtures/geometry.json)', function () {
    $f = json_decode((string) file_get_contents(APP_ROOT . '/tests/fixtures/geometry.json'), true);
    foreach ($f['orient'] as $c) {
        eq($c['expect'], Images::orientPaper($c['img'][0], $c['img'][1], $c['paper'][0], $c['paper'][1]), 'orient ' . json_encode($c));
    }
    foreach ($f['defaultCrop'] as $c) {
        $got = Images::defaultCrop($c['img'][0], $c['img'][1], $c['paper'][0], $c['paper'][1]);
        foreach (['x', 'y', 'w', 'h'] as $k) {
            near((float) $c['expect'][$k], $got[$k], 0.0001, 'defaultCrop ' . json_encode($c) . " $k");
        }
    }
    foreach ($f['lowRes'] as $c) {
        eq($c['expect'], Images::isLowRes($c['img'][0], $c['img'][1], $c['crop'], $c['paper'][0], $c['paper'][1]), 'lowRes ' . json_encode($c));
    }
});
