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
