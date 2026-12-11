<?php
// Bộ ca mẫu dùng chung với JavaScript (e2e/calc.spec.js kiểm phía trình duyệt bằng đúng các file này).
use App\Images;
use App\Pricing;

test('hình học: khung cắt mặc định, hướng giấy, DPI khớp bộ ca chung geometry.json', function () {
    $cases = json_decode((string) file_get_contents(APP_ROOT . '/tests/fixtures/geometry.json'), true);
    ok(count($cases) >= 50, 'đủ ca');
    foreach ($cases as $c) {
        [$iw, $ih] = $c['img'];
        [$pw, $ph] = $c['paper'];
        $tag = "ảnh {$iw}×{$ih} giấy {$pw}×{$ph}";
        eq($c['orient'], Images::orientPaper($iw, $ih, $pw, $ph), $tag);
        $crop = Images::defaultCrop($iw, $ih, $pw, $ph);
        foreach (['x', 'y', 'w', 'h'] as $k) {
            near((float) $c['crop'][$k], $crop[$k], 1e-5, "$tag $k");
        }
        near((float) $c['dpi'], Images::dpi($iw, $ih, $crop, $pw, $ph), 1e-3, $tag);
        eq($c['low'], Images::isLowRes($iw, $ih, $crop, $pw, $ph), $tag);
        // khung mặc định luôn đúng tỉ lệ giấy nên qua được bước kiểm của máy chủ
        $san = Images::sanitizeCrop($crop, $iw, $ih, $pw, $ph, 'fill');
        foreach (['x', 'y', 'w', 'h'] as $k) {
            near((float) $crop[$k], (float) $san[$k], 1e-9, "$tag giữ nguyên khung $k");
        }
    }
});

test('tính tiền khớp bộ ca chung pricing.json', function () {
    $f = json_decode((string) file_get_contents(APP_ROOT . '/tests/fixtures/pricing.json'), true);
    $cat = [
        'sizes' => array_combine(array_map('intval', array_keys($f['catalog']['sizes'])), array_values($f['catalog']['sizes'])),
        'addons' => array_combine(array_map('intval', array_keys($f['catalog']['addons'])), array_values($f['catalog']['addons'])),
    ];
    foreach ($f['cases'] as $i => $c) {
        $r = Pricing::compute($c['lines'], $cat, $c['coupon'], $c['zone_fee'], (int) $c['free_ship_from']);
        foreach ($c['expect'] as $k => $v) {
            eq($v, $r[$k], "ca $i · $k");
        }
    }
});
