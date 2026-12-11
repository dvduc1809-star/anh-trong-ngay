<?php
// Sinh lại các bộ ca mẫu dùng chung PHP ↔ JavaScript: php scripts/gen-fixtures.php
// tests/fixtures/pricing.json (App\Pricing ↔ pricing.js), tests/fixtures/geometry.json (App\Images ↔ geometry.js).
// Chỉ chạy lại khi cố ý đổi công thức; test PHP và JS đều so với file này.
declare(strict_types=1);
$root = dirname(__DIR__);
require $root . '/src/Pricing.php';
require $root . '/src/Catalog.php';
require $root . '/src/Images.php';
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
file_put_contents($root . '/tests/fixtures/geometry.json', json_encode(['_note' => 'Ca mẫu hình học dùng chung cho App\\Images (PHP) và public/assets/js/geometry.js. Sinh lại: php scripts/gen-fixtures.php', 'cases' => $g], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
echo "Đã ghi tests/fixtures/pricing.json và tests/fixtures/geometry.json\n";
