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

test('T04 · ảnh xoay qua EXIF được dựng đúng chiều', function () {
    $py = <<<'PY'
import sys
from PIL import Image
for o in (3, 6, 8):
    im = Image.new('RGB', (600, 300), (255, 255, 255))
    for x in range(0, 100):
        for y in range(0, 300):
            im.putpixel((x, y), (255, 0, 0))   # dải đỏ bên TRÁI ảnh gốc
    ex = im.getexif(); ex[0x0112] = o
    im.save(f'/tmp/exif{o}.jpg', exif=ex, quality=95)
PY;
    file_put_contents('/tmp/mkexif.py', $py);
    exec('python3 /tmp/mkexif.py 2>&1', $out, $code);
    if ($code !== 0) {
        throw new TestFail('cần Pillow để tạo ảnh EXIF: ' . implode(' ', $out));
    }
    // Orientation 6 = xoay 90° theo chiều kim đồng hồ khi hiển thị → dải đỏ nằm TRÊN, ảnh dọc 300×600
    $r6 = Images::store('/tmp/exif6.jpg');
    eq([300, 600], [$r6['w'], $r6['h']], 'orientation 6');
    $im = imagecreatefromjpeg(Images::path('uploads', $r6['file']));
    ok(imagecolorsforindex($im, imagecolorat($im, 150, 20))['red'] > 200 && imagecolorsforindex($im, imagecolorat($im, 150, 20))['green'] < 80, 'đỏ ở trên');
    // Orientation 8 = xoay 90° ngược chiều → dải đỏ nằm DƯỚI
    $r8 = Images::store('/tmp/exif8.jpg');
    eq([300, 600], [$r8['w'], $r8['h']]);
    $im = imagecreatefromjpeg(Images::path('uploads', $r8['file']));
    ok(imagecolorsforindex($im, imagecolorat($im, 150, 580))['green'] < 80, 'đỏ ở dưới');
    // Orientation 3 = xoay 180° → dải đỏ sang PHẢI
    $r3 = Images::store('/tmp/exif3.jpg');
    eq([600, 300], [$r3['w'], $r3['h']]);
    $im = imagecreatefromjpeg(Images::path('uploads', $r3['file']));
    ok(imagecolorsforindex($im, imagecolorat($im, 580, 150))['green'] < 80, 'đỏ ở phải');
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
        $order = ['id' => 999, 'size_w_mm' => $w, 'size_h_mm' => $h, 'fit_mode' => 'fit'];
        $path = Images::renderPrint($photo, $order);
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
    $path = Images::renderPrint(['id' => 2, 'file' => $r['file'], 'w_px' => 1800, 'h_px' => 1200, 'crop_x' => 0, 'crop_y' => 0, 'crop_w' => 100, 'crop_h' => 100], ['id' => 998, 'size_w_mm' => 100, 'size_h_mm' => 150, 'fit_mode' => 'fill']);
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
    $path = Images::renderPrint(['id' => 3, 'file' => $r['file'], 'w_px' => 3000, 'h_px' => 3000, 'crop_x' => 0, 'crop_y' => 0, 'crop_w' => 100, 'crop_h' => 100], ['id' => 997, 'size_w_mm' => 100, 'size_h_mm' => 150, 'fit_mode' => 'fit']);
    $im = imagecreatefromjpeg($path);
    $c = imagecolorsforindex($im, imagecolorat($im, 600, 5));
    ok($c['red'] > 245 && $c['green'] > 245 && $c['blue'] > 245, 'mép trên trắng');
    \App\Orders::removePrintDir(997);
});
