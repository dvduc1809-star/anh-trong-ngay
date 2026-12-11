<?php
// Sinh lại các bộ ca mẫu dùng chung PHP ↔ JavaScript: php scripts/gen-fixtures.php
// tests/fixtures/pricing.json (App\Pricing ↔ pricing.js), tests/fixtures/geometry.json (App\Images ↔ geometry.js).
// Chỉ chạy lại khi cố ý đổi công thức; test PHP và JS đều so với file này.
declare(strict_types=1);
$root = dirname(__DIR__);
require $root . '/src/Pricing.php';
require $root . '/src/Catalog.php';
require $root . '/src/Images.php';
require $root . '/src/Settings.php';
require $root . '/src/IdPhoto.php';
require $root . '/src/Seed.php';
require $root . '/src/Design.php';
use App\Images;
use App\Pricing;
$catalog = ['sizes' => ['1' => ['price' => 3000, 'tiers' => []], '3' => ['price' => 5000, 'tiers' => [[20, 4500], [50, 4000]]], '4' => ['price' => 10000, 'tiers' => [[10, 9000]]]], 'addons' => ['1' => ['price' => 2000], '2' => ['price' => 3500]]];
$cases = [
 ['name' => '1 tấm 10×15', 'lines' => [['size_id' => 3, 'qty' => 1]], 'zoneFee' => null, 'freeShipFrom' => 0],
 ['name' => '19 tấm 10×15 chia hai dòng', 'lines' => [['size_id' => 3, 'qty' => 10], ['size_id' => 3, 'qty' => 9]], 'zoneFee' => null, 'freeShipFrom' => 0],
 ['name' => '20 tấm 10×15 chia hai dòng', 'lines' => [['size_id' => 3, 'qty' => 10], ['size_id' => 3, 'qty' => 10, 'addon_ids' => [1]]], 'zoneFee' => null, 'freeShipFrom' => 0],
 ['name' => '50 tấm + ép + giao', 'lines' => [['size_id' => 3, 'qty' => 50, 'addon_ids' => [1, 2]]], 'zoneFee' => 15000, 'freeShipFrom' => 300000],
 ['name' => 'nhiều khổ, gần bậc', 'lines' => [['size_id' => 4, 'qty' => 8], ['size_id' => 3, 'qty' => 18], ['size_id' => 1, 'qty' => 2]], 'zoneFee' => 25000, 'freeShipFrom' => 0],
 ['name' => 'miễn phí giao đúng ngưỡng', 'lines' => [['size_id' => 4, 'qty' => 10]], 'zoneFee' => 15000, 'freeShipFrom' => 90000],
 ['name' => 'dưới ngưỡng miễn phí giao 1 đồng', 'lines' => [['size_id' => 1, 'qty' => 29]], 'zoneFee' => 15000, 'freeShipFrom' => 87001],
 ['name' => 'hai khổ cùng cần 2 tấm nữa: chọn khổ có số nhỏ hơn', 'lines' => [['size_id' => 4, 'qty' => 8], ['size_id' => 3, 'qty' => 18]], 'zoneFee' => null, 'freeShipFrom' => 0],
 ['name' => '99 tấm một dòng', 'lines' => [['size_id' => 3, 'qty' => 99, 'addon_ids' => [2]]], 'zoneFee' => 0, 'freeShipFrom' => 0],
];
$pc = ['sizes' => [], 'addons' => []];
foreach ($catalog['sizes'] as $k => $s) $pc['sizes'][(int)$k] = $s + ['type' => 'print'];
foreach ($catalog['addons'] as $k => $a) $pc['addons'][(int)$k] = $a;
foreach ($cases as &$c) {
  $q = Pricing::quote($c['lines'], $pc, null, $c['zoneFee'], $c['freeShipFrom']);
  $c['expect'] = ['subtotal' => $q['subtotal'], 'ship_fee' => $q['ship_fee'], 'total' => $q['total'], 'units' => array_column($q['lines'], 'unit'), 'hint' => Pricing::nextTier($q['qty_by_size'], $pc['sizes'])];
}
file_put_contents($root . "/tests/fixtures/pricing.json", json_encode(['_note' => 'Ca mẫu tính tiền dùng chung cho App\\Pricing (PHP) và public/assets/js/pricing.js. Sinh lại: php scripts/gen-fixtures.php', 'catalog' => $catalog, 'cases' => $cases], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

$g = [];
$imgs = [[4032, 3024], [3024, 4032], [3000, 3000], [1200, 900], [600, 800], [5000, 1000], [1000, 5000], [1800, 1200]];
$papers = [[60, 90], [100, 150], [130, 180], [210, 297], [30, 40], [88, 107], [100, 100]];
foreach ($imgs as [$iw, $ih]) {
    foreach ($papers as [$pw, $ph]) {
        $c = Images::defaultCrop($iw, $ih, $pw, $ph);
        $g[] = ['img' => [$iw, $ih], 'paper' => [$pw, $ph], 'orient' => Images::orientPaper($iw, $ih, $pw, $ph),
            'crop' => array_map(fn ($v) => round($v, 6), $c), 'low' => Images::isLowRes($iw, $ih, $c, $pw, $ph)];
    }
}
// Giai đoạn 4: dòng có chỉnh ảnh (xoay, hướng giấy, khung khách gửi) + cắt thông minh theo khuôn mặt
$lines = [];
$faceSets = [[], [[0.05, 0.2, 0.15, 0.2]], [[0.7, 0.05, 0.1, 0.12], [0.82, 0.1, 0.1, 0.12]], [[0.4, 0.75, 0.2, 0.2]], [[0.0, 0.0, 0.9, 0.9]]];
$crops = [null, ['x' => 0, 'y' => 0, 'w' => 100, 'h' => 100], ['x' => 10, 'y' => 0, 'w' => 44.4444, 'h' => 100], ['x' => 0, 'y' => 20, 'w' => 100, 'h' => 50]];
$k = 0;
foreach ([[4032, 3024], [3024, 4032], [1800, 700], [600, 800]] as [$iw, $ih]) {
    foreach ([[100, 150], [210, 297], [30, 40], [100, 100]] as [$pw, $ph]) {
        foreach ([0, 90, 180, 270] as $rot) {
            foreach ([null, true, false] as $land) {
                $faces = $faceSets[$k % count($faceSets)];
                $crop = $crops[$k % count($crops)];
                $fit = $k % 7 === 0 ? 'fit' : 'fill';
                $k++;
                $g2 = Images::lineGeometry(['w_px' => $iw, 'h_px' => $ih, 'faces' => json_encode($faces)], $pw, $ph, ['rotate' => $rot, 'landscape' => $land], $fit, $crop, true);
                $lines[] = ['img' => [$iw, $ih], 'paper' => [$pw, $ph], 'faces' => $faces, 'params' => ['rotate' => $rot, 'landscape' => $land], 'fit' => $fit, 'crop_in' => $crop,
                    'out' => ['rw' => $g2['rw'], 'rh' => $g2['rh'], 'pw' => $g2['pw'], 'ph' => $g2['ph'], 'crop' => array_map(fn ($v) => round($v, 6), $g2['crop']), 'dpi' => round($g2['dpi'], 4), 'low' => $g2['low']]];
            }
        }
    }
}
// Giai đoạn 6: ảnh thẻ (App\IdPhoto ↔ idgeo.js) — mẫu lấy từ Seed::ID_PRESETS, điểm mốc theo tỉ lệ ảnh
$ids = [];
$ptSets = [
    ['eyeL' => [0.42, 0.40], 'eyeR' => [0.58, 0.40], 'chin' => [0.50, 0.62], 'crown' => [0.50, 0.18]],
    ['eyeL' => [0.30, 0.36], 'eyeR' => [0.44, 0.39], 'chin' => [0.36, 0.58], 'crown' => [0.38, 0.17]],
    ['eyeL' => [0.55, 0.30], 'eyeR' => [0.66, 0.27], 'chin' => [0.62, 0.45], 'crown' => [0.59, 0.12]],
    ['eyeL' => [0.47, 0.52], 'eyeR' => [0.53, 0.52], 'chin' => [0.50, 0.60], 'crown' => [0.50, 0.44]],
];
$k = 0;
foreach ([[3024, 4032], [4032, 3024], [1200, 1600], [640, 480]] as [$iw, $ih]) {
    foreach (App\Seed::ID_PRESETS as [$name, , $w, $h, , , $head, $top]) {
        $pr = ['w' => $w, 'h' => $h, 'head' => $head, 'top' => $top];
        $pts = $ptSets[$k++ % count($ptSets)];
        $t = App\IdPhoto::autoLayout($iw, $ih, $pts, $pr);
        $moved = ['cx' => $t['cx'] + 0.013, 'cy' => $t['cy'] - 0.02, 's' => $t['s'] * 1.17, 'a' => $t['a'] + 2.5];
        $ids[] = ['img' => [$iw, $ih], 'preset' => $pr, 'pts' => $pts, 'out' => [
            'auto' => $t, 'default' => App\IdPhoto::defaultTransform($iw, $ih, $pr), 'guides' => App\IdPhoto::guides($pr),
            'px' => App\IdPhoto::outPx($pr), 'measure' => App\IdPhoto::measure($t, $iw, $ih, $pts, $pr),
            'checks' => App\IdPhoto::geometryChecks($t, $iw, $ih, $pts, $pr), 'dpi' => round(App\IdPhoto::dpi($t, $ih, $pr), 4),
            'moved' => $moved, 'moved_measure' => App\IdPhoto::measure($moved, $iw, $ih, $pts, $pr),
            'moved_checks' => App\IdPhoto::geometryChecks($moved, $iw, $ih, $pts, $pr),
            'corner' => array_map(fn ($v) => round($v, 6), App\IdPhoto::fromOutput($moved, $iw, $ih, $pr, [0, 0])),
        ]];
    }
}
// Giai đoạn 7: polaroid / collage / sticker (App\Design ↔ designgeo.js) — bố cục lấy từ Seed::LAYOUTS
$design = ['cells' => [], 'paper' => [], 'frames' => [], 'round' => []];
$k = 0;
foreach (App\Seed::LAYOUTS as [, , $cells]) {
    foreach ([[100, 150], [150, 100], [210, 297], [130, 180]] as [$W, $H]) {
        foreach ([0, 1.5, 5] as $gap) {
            $band = $k++ % 2 ? App\Design::collageBand($W, $H) : 0.0;
            $design['cells'][] = ['cells' => $cells, 'size' => [$W, $H], 'gap' => $gap, 'band' => $band, 'out' => App\Design::cellRects($cells, $W, $H, $gap, $band)];
        }
    }
}
foreach (['polaroid', 'collage', 'sticker'] as $type) {
    foreach ([[88, 107], [50, 70], [100, 150], [30, 30]] as [$w, $h]) {
        foreach ([false, true] as $land) {
            $design['paper'][] = ['type' => $type, 'size' => [$w, $h], 'land' => $land, 'out' => App\Design::paper($type, $w, $h, ['land' => $land])];
        }
    }
}
foreach ([[30, 30], [50, 70], [79, 79], [46, 62], [123.5, 87.25]] as [$w, $h]) {
    $design['round'][] = ['size' => [$w, $h], 'out' => App\Design::roundRadius($w, $h)];
}
$k = 0;
foreach ([[4032, 3024], [3024, 4032], [1600, 1600], [900, 600]] as [$iw, $ih]) {
    foreach ([[79, 79], [46, 62], [43.5, 64.25], [50, 70], [70, 50]] as [$fw, $fh]) {
        $faces = $faceSets[$k % count($faceSets)];
        $crop = [null, ['x' => 5, 'y' => 0, 'w' => 60, 'h' => 80], ['x' => 0, 'y' => 0, 'w' => 100, 'h' => 100]][$k % 3];
        $k++;
        $f = App\Design::frame(['w_px' => $iw, 'h_px' => $ih, 'faces' => json_encode($faces)], $fw, $fh, $crop, true);
        $design['frames'][] = ['img' => [$iw, $ih], 'frame' => [$fw, $fh], 'faces' => $faces, 'crop_in' => $crop,
            'out' => ['crop' => array_map(fn ($v) => round($v, 6), $f['crop']), 'dpi' => round($f['dpi'], 4), 'low' => $f['low']]];
    }
}
file_put_contents($root . '/tests/fixtures/geometry.json', json_encode(['_note' => 'Ca mẫu hình học dùng chung cho App\\Images, App\\IdPhoto, App\\Design (PHP) và public/assets/js/geometry.js, idgeo.js, designgeo.js. Sinh lại: php scripts/gen-fixtures.php', 'cases' => $g, 'lines' => $lines, 'id_photo' => $ids, 'design' => $design], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
echo "Đã ghi tests/fixtures/pricing.json và tests/fixtures/geometry.json\n";
