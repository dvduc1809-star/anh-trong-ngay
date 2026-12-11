<?php
use App\Images;

test('bảng ca mẫu hình học dùng chung với JavaScript (tests/fixtures/geometry.json)', function () {
    $fx = json_decode((string) file_get_contents(APP_ROOT . '/tests/fixtures/geometry.json'), true);
    ok(count($fx['cases']) >= 40);
    foreach ($fx['cases'] as $c) {
        [$iw, $ih] = $c['img'];
        [$pw, $ph] = $c['paper'];
        $name = "{$iw}×{$ih} lên {$pw}×{$ph}";
        eq($c['orient'], Images::orientPaper($iw, $ih, $pw, $ph), $name);
        $crop = Images::defaultCrop($iw, $ih, $pw, $ph);
        foreach (['x', 'y', 'w', 'h'] as $k) {
            near((float) $c['crop'][$k], $crop[$k], 1e-5, "$name · $k");
        }
        eq($c['low'], Images::isLowRes($iw, $ih, $crop, $pw, $ph), $name . ' · cảnh báo mờ');
    }
});

test('giai đoạn 4 · dòng có xoay / hướng giấy / khung khách gửi / cắt thông minh khớp ca mẫu (JS cùng đọc)', function () {
    $fx = json_decode((string) file_get_contents(APP_ROOT . '/tests/fixtures/geometry.json'), true);
    ok(count($fx['lines']) >= 150);
    foreach ($fx['lines'] as $c) {
        $g = Images::lineGeometry(['w_px' => $c['img'][0], 'h_px' => $c['img'][1], 'faces' => json_encode($c['faces'])], $c['paper'][0], $c['paper'][1], $c['params'], $c['fit'], $c['crop_in'], true);
        eq([$c['out']['rw'], $c['out']['rh']], [$g['rw'], $g['rh']]);
        near((float) $c['out']['pw'], $g['pw'], 1e-9);
        foreach (['x', 'y', 'w', 'h'] as $k) {
            near((float) $c['out']['crop'][$k], $g['crop'][$k], 1e-5, json_encode($c['params']) . " $k");
        }
        eq($c['out']['low'], $g['low']);
    }
});

test('cắt thông minh: giữ trọn khuôn mặt lệch mép; không có mặt thì đặt giữa', function () {
    // ảnh ngang 1800×700, mặt ở bên trái; giấy dọc 10×15 → khung hẹp phải dịch sang trái
    $face = [[0.06, 0.2, 0.18, 0.4]];
    $c = Images::smartCrop(1800, 700, 100, 150, $face);
    $center = Images::cropIn(1800, 700, 100, 150);
    ok($center['x'] > 30, 'khung giữa cắt mất mặt');
    ok($c['x'] <= 0.06 * 100 - 0.15 * 18 + 1e-9 && $c['x'] + $c['w'] >= (0.06 + 0.18 * 1.15) * 100 - 1e-9, 'giữ trọn mặt');
    eq($center, Images::smartCrop(1800, 700, 100, 150, []));
    // nhiều mặt rộng hơn khung: canh giữa nhóm, khung vẫn nằm trong ảnh
    $wide = Images::smartCrop(3000, 1000, 100, 150, [[0.05, 0.3, 0.1, 0.2], [0.85, 0.3, 0.1, 0.2]]);
    ok($wide['x'] >= 0 && $wide['x'] + $wide['w'] <= 100.0000001);
    // xoay 90°: hộp mặt đổi theo
    eq([[0.6, 0.06, 0.4, 0.18]], array_map(fn ($f) => array_map(fn ($v) => round($v, 6), $f), Images::rotateFaces([[0.06, 0.0, 0.18, 0.4]], 90)));
});

test('khuôn mặt khách gửi được kiểm: bỏ hộp sai, tối đa 20', function () {
    eq('[[0.1,0.2,0.3,0.4]]', Images::sanitizeFaces('[[0.1,0.2,0.3,0.4],[1.2,0,0.1,0.1],["a",0,0.1,0.1],[0.9,0.9,0.5,0.5]]'));
    eq(null, Images::sanitizeFaces('xx'));
    eq(null, Images::sanitizeFaces('[]'));
    eq(20, count(json_decode((string) Images::sanitizeFaces(json_encode(array_fill(0, 30, [0.1, 0.1, 0.1, 0.1]))), true)));
});

test('tham số chỉnh ảnh: giá trị lạ bị bỏ, mặc định không lưu', function () {
    eq(['rotate' => 0, 'landscape' => null, 'filter' => 'none', 'border' => 0, 'date' => false], Images::params(['rotate' => 45, 'filter' => 'neon', 'border' => 7]));
    eq(null, Images::paramsJson([]));
    eq(['rotate' => 270, 'landscape' => true, 'filter' => 'sepia', 'border' => 5, 'date' => true], Images::params(Images::paramsJson(['rotate' => 270, 'landscape' => 1, 'filter' => 'sepia', 'border' => 5, 'date' => 1])));
});
