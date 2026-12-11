<?php
use App\Calibration;
use App\Db;
use App\Images;
use App\Jobs;
use App\Pdf;

test('phần tràn lấy thêm ảnh quanh khung cắt, đúng tỉ lệ mm → điểm ảnh', function () {
    // ảnh 3000×2000, khung cắt ở giữa: 50% × 50% (1500×1000 px) cho giấy 150×100 mm → 10 px/mm
    $crop = ['x' => 25, 'y' => 25, 'w' => 50, 'h' => 50];
    [$x0, $y0, $x1, $y1] = Images::bleedSource(3000, 2000, $crop, 150, 100, [1, 1, 1, 1]);
    near(750 - 10, $x0, 1e-6);
    near(500 - 10, $y0, 1e-6);
    near(2250 + 10, $x1, 1e-6);
    near(1500 + 10, $y1, 1e-6);
    // phần tràn từng cạnh khác nhau
    [$x0, , $x1] = Images::bleedSource(3000, 2000, $crop, 150, 100, [0, 1, 2, 1]);
    near(750, $x0, 1e-6);
    near(2270, $x1, 1e-6);
});

test('khung cắt sát mép ảnh: phóng nhẹ quanh tâm, không lấy ra ngoài ảnh, giữ tỉ lệ', function () {
    $crop = ['x' => 0, 'y' => 0, 'w' => 100, 'h' => 100]; // ảnh 1500×1000 vừa khít giấy 150×100
    [$x0, $y0, $x1, $y1] = Images::bleedSource(1500, 1000, $crop, 150, 100, [1, 1, 1, 1]);
    ok($x0 >= -1e-9 && $y0 >= -1e-9 && $x1 <= 1500 + 1e-9 && $y1 <= 1000 + 1e-9, 'trong ảnh');
    near(152 / 102, ($x1 - $x0) / ($y1 - $y0), 1e-6, 'đúng tỉ lệ tấm có phần tràn');
    // khung cắt phần trên ảnh dọc: tràn trên bị giới hạn, các cạnh khác vẫn đúng tỉ lệ chung
    $crop = ['x' => 0, 'y' => 0, 'w' => 100, 'h' => 50];
    [$x0, $y0, $x1, $y1] = Images::bleedSource(1000, 3000, $crop, 100, 150, [1, 1, 1, 1]);
    ok($y0 >= -1e-9 && $x0 >= -1e-9 && $x1 <= 1000 + 1e-9);
    near(102 / 152, ($x1 - $x0) / ($y1 - $y0), 1e-6);
});

test('tấm in đúng 300 DPI, xoay theo ô trên tờ', function () {
    $tmp = make_jpeg(3000, 2000);
    $stored = Images::store($tmp);
    @unlink($tmp);
    $photo = ['file' => $stored['file'], 'w_px' => $stored['w'], 'h_px' => $stored['h']];
    $item = ['w_mm' => 100, 'h_mm' => 150, 'fit_mode' => 'fill', 'crop_x' => 0, 'crop_y' => 0, 'crop_w' => 100, 'crop_h' => 100];
    $crop = Images::defaultCrop($stored['w'], $stored['h'], 100, 150);
    $item = ['crop_x' => $crop['x'], 'crop_y' => $crop['y'], 'crop_w' => $crop['w'], 'crop_h' => $crop['h']] + $item;
    $dest = sys_get_temp_dir() . '/piece-test.jpg';
    // ô dọc 100×150, ảnh ngang → xoay; tràn trái 0, trên 1, phải 1, dưới 1
    Images::renderPiece($photo, $item, 100, 150, [0, 1, 1, 1], $dest);
    [$w, $h] = getimagesize($dest);
    eq(Images::pxF(101), $w);
    eq(Images::pxF(152), $h);
    Images::renderPiece($photo, $item, 150, 100, [1, 1, 1, 1], $dest);
    [$w, $h] = getimagesize($dest);
    eq([Images::pxF(152), Images::pxF(102)], [$w, $h], 'ô ngang, ảnh ngang: không xoay');
    $fit = ['fit_mode' => 'fit', 'w_mm' => 130, 'h_mm' => 180] + $item; // ảnh 3:2 trên giấy 18:13 → viền trắng hai bên
    Images::renderPiece($photo, $fit, 130, 180, [0, 0, 0, 0], $dest);
    $im = imagecreatefromjpeg($dest);
    eq([Images::pxF(130), Images::pxF(180)], [imagesx($im), imagesy($im)]);
    $c = imagecolorat($im, 5, 5);
    ok((($c >> 16) & 255) > 245 && (($c >> 8) & 255) > 245, 'giữ trọn: góc là viền trắng');
    @unlink($dest);
    Images::delete($stored['file']);
});

test('PDF: trang đúng mm, ảnh nhúng một lần, chữ thoát ký tự, qpdf đọc được', function () {
    $jpg = make_jpeg(300, 200);
    $path = sys_get_temp_dir() . '/t.pdf';
    $pdf = new Pdf($path, 'Thử (1)');
    $pdf->page(210, 297);
    $pdf->jpeg($jpg, 10, 10, 30, 20);
    $pdf->jpeg($jpg, 50, 10, 30, 20);
    $pdf->line(0, 0, 210, 297);
    $pdf->text(10, 290, 'A (b) \\ c', 8);
    $pdf->page(100, 50);
    $pdf->jpeg($jpg, 0, 0, 100, 50);
    eq(2, $pdf->close());
    $raw = (string) file_get_contents($path);
    eq(1, substr_count($raw, '/Subtype /Image'), 'ảnh dùng lại chỉ nhúng 1 lần');
    ok(str_contains($raw, '/MediaBox [0 0 595.2756 841.8898]') && str_contains($raw, '/MediaBox [0 0 283.4646 141.7323]'));
    preg_match_all('#stream\n(.*?)\nendstream#s', $raw, $m);
    $all = implode("\n", array_filter(array_map(fn ($s) => @gzuncompress($s), $m[1])));
    ok(str_contains($all, '(A \\(b\\) \\\\ c) Tj'), 'chữ đã thoát ( ) \\');
    ok(str_contains($all, 'cm /Im'), 'có lệnh đặt ảnh');
    near(Pdf::textWidth('Hello', 10), (722 + 556 + 222 + 222 + 556) / 1000 * 10 / (72 / 25.4), 1e-9);
    if (trim((string) shell_exec('command -v qpdf 2>/dev/null')) !== '') {
        exec('qpdf --check ' . escapeshellarg($path) . ' 2>&1', $out, $code);
        eq(0, $code, implode(' ', $out));
    }
    @unlink($path);
    @unlink($jpg);
});

test('canh chỉnh: tính hệ số từ số đo; áp hệ số thì điểm in ra đúng chỗ', function () {
    $m = ['a' => 100.6, 'b' => 99.5, 'c' => 15.8, 'd' => 14.4];
    $c = Calibration::compute($m);
    near(100 / 100.6, $c['scale_x'], 1e-12);
    near(100 / 99.5, $c['scale_y'], 1e-12);
    $printer = ['scale_x' => $c['scale_x'], 'scale_y' => $c['scale_y'], 'offset_x' => $c['offset_x'], 'offset_y' => $c['offset_y']];
    // mô phỏng máy in: in thực = k·p + c
    $kx = 1.006;
    $cx = 15.8 - 1.006 * 15;
    $ky = 0.995;
    $cy = 14.4 - 0.995 * 15;
    foreach ([[15, 15], [105, 148.5], [195, 282], [3, 3]] as [$x, $y]) {
        [$px, $py] = Calibration::apply($printer, $x, $y);
        near($x, $kx * $px + $cx, 1e-9, "x=$x in đúng chỗ");
        near($y, $ky * $py + $cy, 1e-9, "y=$y in đúng chỗ");
    }
    $id = ['scale_x' => 1, 'scale_y' => 1, 'offset_x' => 0, 'offset_y' => 0] + Calibration::compute(['a' => 100, 'b' => 100, 'c' => 15, 'd' => 15]);
    near(1.0, $id['scale_x'], 1e-12);
    near(0.0, $id['offset_x'], 1e-12, 'máy chuẩn: không dời');
});

test('canh chỉnh: số đo nhập kiểu Việt Nam, chặn số đo vô lý, mô tả dễ hiểu', function () {
    [$m, $err] = Calibration::parse(['a' => '100,5', 'b' => '99.5', 'c' => '15', 'd' => ' 14,5 ']);
    eq([], $err);
    eq(['a' => 100.5, 'b' => 99.5, 'c' => 15.0, 'd' => 14.5], $m);
    [, $err] = Calibration::parse(['a' => '120', 'b' => 'abc', 'c' => '2', 'd' => '']);
    eq(['a', 'b', 'c', 'd'], array_keys($err));
    $p = ['calibrated_at' => '2026-12-10 10:00:00', 'cal_a_mm' => 100.5, 'cal_b_mm' => 100, 'cal_c_mm' => 15.6, 'cal_d_mm' => 15]
        + array_combine(['scale_x', 'scale_y', 'offset_x', 'offset_y'], array_values(Calibration::compute(['a' => 100.5, 'b' => 100, 'c' => 15.6, 'd' => 15])));
    $d = Calibration::describe($p);
    ok(str_contains($d, 'In to hơn 0,5% theo chiều ngang') && str_contains($d, 'lệch sang phải 0,5 mm') && str_contains($d, 'đúng tỉ lệ theo chiều dọc'), $d);
    eq('Chưa canh chỉnh.', Calibration::describe(['calibrated_at' => null]));
});

test('trang canh chỉnh: A4, thước đúng 100 mm, 4 dấu chữ thập, khối hướng dẫn 5 ngôn ngữ', function () {
    $path = sys_get_temp_dir() . '/cal.pdf';
    Calibration::writePdf($path, 'Epson L8050');
    $raw = (string) file_get_contents($path);
    ok(str_contains($raw, '/MediaBox [0 0 595.2756 841.8898]'));
    ok(str_contains($raw, '/ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode'), 'khối chữ hướng dẫn');
    preg_match_all('#stream\n(.*?)\nendstream#s', $raw, $m);
    $c = implode("\n", array_filter(array_map(fn ($s) => @gzuncompress($s), $m[1]), fn ($s) => is_string($s) && str_contains($s, ' Tf ')));
    $k = 72 / 25.4;
    [$ay, $ax] = Calibration::RULER_A;
    $fmt = fn (float $v) => rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    ok(str_contains($c, $fmt($ax * $k) . ' ' . $fmt((297 - $ay) * $k) . ' m ' . $fmt(($ax + 100) * $k) . ' ' . $fmt((297 - $ay) * $k) . ' l S'), 'thước ngang dài đúng 100 mm');
    eq(4 * 2 + 1 + 1 + 101 * 2, substr_count($c, ' l S'), '4 chữ thập (8 nét) + 2 thước + 202 vạch chia');
    eq(4, substr_count($c, ' c S'), '4 vòng tròn');
    $meta = json_decode((string) file_get_contents(APP_ROOT . '/resources/calibration/instructions.meta.json'), true);
    eq($meta['px_w'] * $meta['px_h'], strlen((string) gzuncompress((string) file_get_contents(APP_ROOT . '/resources/calibration/instructions.gray.zlib'))), 'đủ điểm ảnh khối chữ');
    if (trim((string) shell_exec('command -v qpdf 2>/dev/null')) !== '') {
        exec('qpdf --check ' . escapeshellarg($path) . ' 2>&1', $out, $code);
        eq(0, $code, implode(' ', $out));
    }
    @unlink($path);
});

test('hàng đợi: không xếp trùng việc đang chờ; khoá chung chặn chạy chồng; hết hạn thuê thì làm lại', function () {
    $ran = [];
    Jobs::$handlers['t'] = function (int $ref) use (&$ran): bool {
        $ran[] = $ref;
        return true;
    };
    Jobs::enqueue('t', 7);
    Jobs::enqueue('t', 7);
    eq(1, (int) Db::value("SELECT COUNT(*) FROM jobs WHERE type = 't' AND open = 1"));
    $other = new PDO((string) App\Config::get('db.dsn'), (string) App\Config::get('db.user'), (string) App\Config::get('db.pass'));
    $other->query("SELECT GET_LOCK('inanh_jobs', 0)");
    ok(Jobs::run(microtime(true) + 5)['skipped'], 'đang có lượt khác chạy');
    $other->query("SELECT RELEASE_LOCK('inanh_jobs')");
    eq(1, Jobs::run(microtime(true) + 5)['done']);
    eq([7], $ran);
    Jobs::enqueue('t', 7);
    eq(2, (int) Db::value("SELECT COUNT(*) FROM jobs WHERE type = 't'"), 'việc đã xong được giữ lịch sử; xếp lại được');
    // việc đang được "thuê" bởi tiến trình đã chết: chưa hết hạn thì không chạy, hết hạn thì chạy lại
    Db::run("UPDATE jobs SET status = 'running', lease_until = ? WHERE type = 't' AND open = 1", [App\Clock::sql(App\Clock::now()->modify('+5 minutes'))]);
    eq(0, Jobs::run(microtime(true) + 5)['done']);
    App\Clock::fix(App\Clock::now()->modify('+11 minutes'));
    eq(1, Jobs::run(microtime(true) + 5)['done']);
    eq([7, 7], $ran);
});

test('hàng đợi: việc làm dở chạy tiếp ở lượt sau; không chạy lại trong cùng lượt', function () {
    $n = 0;
    Jobs::$handlers['t'] = function () use (&$n): bool {
        return ++$n >= 3;
    };
    Jobs::enqueue('t', 1);
    eq(['done' => 0, 'partial' => 1, 'failed' => 0, 'skipped' => false], Jobs::run(microtime(true) + 5));
    Jobs::run(microtime(true) + 5);
    eq(1, Jobs::run(microtime(true) + 5)['done']);
    eq(3, $n);
});
