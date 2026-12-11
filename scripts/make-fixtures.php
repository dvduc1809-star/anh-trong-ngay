<?php
// Sinh lại bộ ca mẫu dùng chung PHP ↔ JavaScript (tests/fixtures/geometry.json, tests/fixtures/pricing.json).
// Kết quả mong đợi lấy từ code PHP (nguồn chuẩn). Chỉ chạy lại khi cố ý đổi công thức; test PHP và test trình duyệt
// đều so với các file này.  Chạy: php scripts/make-fixtures.php
declare(strict_types=1);

require __DIR__ . '/../src/Images.php';
require __DIR__ . '/../src/Pricing.php';

use App\Images;
use App\Pricing;

$imgs = [[4032, 3024], [3024, 4032], [3000, 3000], [1200, 1800], [640, 480], [6000, 1000], [1000, 6000], [2048, 1365]];
$papers = [[60, 90], [90, 120], [100, 150], [130, 180], [150, 210], [210, 297], [30, 40], [100, 100]];
$geo = [];
foreach ($imgs as [$iw, $ih]) {
    foreach ($papers as [$pw, $ph]) {
        $c = Images::defaultCrop($iw, $ih, $pw, $ph);
        $geo[] = [
            'img' => [$iw, $ih], 'paper' => [$pw, $ph],
            'orient' => Images::orientPaper($iw, $ih, $pw, $ph),
            'crop' => array_map(fn ($v) => round($v, 6), $c),
            'dpi' => round(Images::dpi($iw, $ih, $c, $pw, $ph), 4),
            'low' => Images::isLowRes($iw, $ih, $c, $pw, $ph),
        ];
    }
}
file_put_contents(__DIR__ . '/../tests/fixtures/geometry.json', json_encode($geo, JSON_PRETTY_PRINT) . "\n");

$catalog = [
    'sizes' => [
        '1' => ['price' => 3000, 'tiers' => [], 'type' => 'print'],
        '3' => ['price' => 5000, 'tiers' => [['min' => 20, 'price' => 4500], ['min' => 50, 'price' => 4000]], 'type' => 'print'],
        '4' => ['price' => 10000, 'tiers' => [['min' => 10, 'price' => 9000]], 'type' => 'print'],
        '9' => ['price' => 30000, 'tiers' => [], 'type' => 'id_photo'],
    ],
    'addons' => ['1' => ['price' => 2000], '2' => ['price' => 1500]],
];
$c = fn (string $kind, int $value, int $max = 0, array $types = [], array $sizes = []) => ['kind' => $kind, 'value' => $value, 'max_discount' => $max, 'types' => $types, 'sizes' => $sizes];
$inputs = [
    [[['size_id' => 3, 'qty' => 1]], null, null, 0],
    [[['size_id' => 3, 'qty' => 10], ['size_id' => 3, 'qty' => 10, 'addons' => [1]]], null, null, 0],
    [[['size_id' => 3, 'qty' => 30], ['size_id' => 4, 'qty' => 9], ['size_id' => 4, 'qty' => 1, 'addons' => [1, 2]]], null, 15000, 300000],
    [[['size_id' => 3, 'qty' => 12], ['size_id' => 1, 'qty' => 5]], $c('percent', 15), 25000, 0],
    [[['size_id' => 3, 'qty' => 12], ['size_id' => 1, 'qty' => 5]], $c('percent', 15, 5000), null, 0],
    [[['size_id' => 3, 'qty' => 12], ['size_id' => 4, 'qty' => 2]], $c('amount', 10000, 0, [], [4]), 15000, 70000],
    [[['size_id' => 3, 'qty' => 2]], $c('free_ship', 0), 25000, 0],
    [[['size_id' => 3, 'qty' => 2]], $c('free_ship', 0, 10000), 25000, 0],
    [[['size_id' => 3, 'qty' => 2], ['size_id' => 9, 'qty' => 1, 'type' => 'id_photo']], $c('percent', 50, 0, ['id_photo']), null, 0],
    [[['size_id' => 3, 'qty' => 99], ['size_id' => 3, 'qty' => 99, 'addons' => [2]]], $c('amount', 999999), 40000, 0],
];
$pricing = ['catalog' => $catalog, 'cases' => []];
$intCat = ['sizes' => array_combine(array_map('intval', array_keys($catalog['sizes'])), array_values($catalog['sizes'])), 'addons' => array_combine(array_map('intval', array_keys($catalog['addons'])), array_values($catalog['addons']))];
foreach ($inputs as [$lines, $coupon, $fee, $free]) {
    $r = Pricing::compute($lines, $intCat, $coupon, $fee, $free);
    $pricing['cases'][] = ['lines' => $lines, 'coupon' => $coupon, 'zone_fee' => $fee, 'free_ship_from' => $free, 'expect' => [
        'lines' => $r['lines'], 'qty' => $r['qty'], 'subtotal' => $r['subtotal'], 'eligible' => $r['eligible'], 'discount' => $r['discount'],
        'ship_fee' => $r['ship_fee'], 'ship_discount' => $r['ship_discount'], 'total' => $r['total'],
    ]];
}
file_put_contents(__DIR__ . '/../tests/fixtures/pricing.json', json_encode($pricing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
echo 'geometry: ' . count($geo) . ' ca · pricing: ' . count($pricing['cases']) . " ca\n";
