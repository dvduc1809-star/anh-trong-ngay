<?php
use App\Pricing;

/** Danh mục mẫu cho hàm tính tiền thuần (giống seed: 10×15 có bậc 20 → 4.500, 50 → 4.000). */
function cat(): array
{
    return [
        'sizes' => [
            3 => ['price' => 5000, 'tiers' => [[20, 4500], [50, 4000]], 'type' => 'print'],
            4 => ['price' => 10000, 'tiers' => [], 'type' => 'print'],
            9 => ['price' => 20000, 'tiers' => [], 'type' => 'id_photo'],
        ],
        'addons' => [1 => ['price' => 2000]],
    ];
}
function coupon(array $over = []): array
{
    return $over + ['code' => 'GIAM', 'kind' => 'percent', 'value' => 10, 'max_discount' => 0, 'min_subtotal' => 0, 'product_types' => '', 'size_ids' => ''];
}

test('T01 · 1 ảnh 10×15 lấy tại tiệm', function () {
    $q = Pricing::quote([['size_id' => 3, 'qty' => 1]], cat(), null, null, 0);
    eq([5000, 1, 5000, 0, 5000], [$q['subtotal'], $q['qty'], $q['lines'][0]['unit'], $q['ship_fee'], $q['total']]);
});

test('nhiều dòng + ép plastic (tuỳ chọn thêm tính theo tấm)', function () {
    $q = Pricing::quote([['size_id' => 3, 'qty' => 2, 'addon_ids' => [1]], ['size_id' => 4, 'qty' => 3]], cat(), null, null, 0);
    eq(['unit' => 5000, 'addon_unit' => 2000, 'line_total' => 14000], $q['lines'][0]);
    eq(30000, $q['lines'][1]['line_total']);
    eq(44000, $q['total']);
    eq([3 => 2, 4 => 3], $q['qty_by_size']);
});

test('SPEC 1.5 · giá bậc: tính trên tổng số tấm cùng khổ, đúng ngưỡng 19/20/49/50', function () {
    foreach ([19 => 5000, 20 => 4500, 49 => 4500, 50 => 4000, 99 => 4000] as $n => $unit) {
        eq($unit, Pricing::quote([['size_id' => 3, 'qty' => $n]], cat(), null, null, 0)['lines'][0]['unit'], "$n tấm");
    }
    $q = Pricing::quote([['size_id' => 3, 'qty' => 15], ['size_id' => 3, 'qty' => 5], ['size_id' => 4, 'qty' => 30]], cat(), null, null, 0);
    eq([4500, 4500, 10000], array_column($q['lines'], 'unit'), 'hai dòng 10×15 cộng lại đủ 20 tấm');
    eq(5000, Pricing::tierPrice(5000, [], 100));
    eq(4000, Pricing::tierPrice(5000, [[50, 4000], [20, 4500]], 60), 'bậc không cần sắp sẵn');
});

test('gợi ý bậc giá gần nhất', function () {
    eq(['size_id' => 3, 'need' => 3, 'price' => 4500], Pricing::nextTier([3 => 17, 4 => 1], cat()['sizes']));
    eq(['size_id' => 3, 'need' => 25, 'price' => 4000], Pricing::nextTier([3 => 25], cat()['sizes']));
    eq(null, Pricing::nextTier([3 => 60, 4 => 2], cat()['sizes']));
});

test('phí giao theo khu vực; miễn phí giao so với số tiền SAU giảm giá', function () {
    eq(55000, Pricing::quote([['size_id' => 4, 'qty' => 4]], cat(), null, 15000, 0)['total']);
    $q = Pricing::quote([['size_id' => 4, 'qty' => 30]], cat(), null, 15000, 300000);
    eq([0, 300000], [$q['ship_fee'], $q['total']]);
    $q = Pricing::quote([['size_id' => 4, 'qty' => 30]], cat(), coupon(), 15000, 300000);
    eq([30000, 15000, 285000], [$q['discount'], $q['ship_fee'], $q['total']], 'sau giảm còn 270.000 < 300.000 → tính phí giao');
});

test('SPEC 1.6 · mã giảm %: giới hạn mức giảm tối đa, chỉ trên dòng thuộc loại/khổ áp dụng', function () {
    $lines = [['size_id' => 3, 'qty' => 10], ['size_id' => 4, 'qty' => 2], ['size_id' => 9, 'qty' => 1]];
    eq(9000, Pricing::quote($lines, cat(), coupon(), null, 0)['discount']);
    eq(5000, Pricing::quote($lines, cat(), coupon(['max_discount' => 5000]), null, 0)['discount']);
    eq(7000, Pricing::quote($lines, cat(), coupon(['product_types' => 'print']), null, 0)['discount']);
    eq(2000, Pricing::quote($lines, cat(), coupon(['size_ids' => '4']), null, 0)['discount']);
    $q = Pricing::quote($lines, cat(), coupon(['size_ids' => '77']), null, 0);
    eq([0, false, 'not_applicable'], [$q['discount'], $q['coupon']['ok'], $q['coupon']['reason']]);
});

test('mã giảm số tiền không vượt giá trị dòng áp dụng; đơn tối thiểu', function () {
    $q = Pricing::quote([['size_id' => 3, 'qty' => 2]], cat(), coupon(['kind' => 'amount', 'value' => 50000]), null, 0);
    eq([10000, 0], [$q['discount'], $q['total']]);
    $q = Pricing::quote([['size_id' => 3, 'qty' => 2]], cat(), coupon(['kind' => 'amount', 'value' => 5000, 'min_subtotal' => 50000]), null, 0);
    eq([0, 'min_subtotal', 40000], [$q['discount'], $q['coupon']['reason'], $q['coupon']['need']]);
});

test('mã miễn phí giao: chỉ khi giao tận nơi', function () {
    $q = Pricing::quote([['size_id' => 3, 'qty' => 2]], cat(), coupon(['kind' => 'free_ship']), 25000, 0);
    eq([0, 25000, 10000, true], [$q['ship_fee'], $q['ship_discount'], $q['total'], $q['coupon']['ok']]);
    $q = Pricing::quote([['size_id' => 3, 'qty' => 2]], cat(), coupon(['kind' => 'free_ship']), null, 0);
    eq([false, 'needs_ship'], [$q['coupon']['ok'], $q['coupon']['reason']]);
});

test('số tấm âm hoặc quá 99, khổ lạ, tuỳ chọn lạ bị từ chối', function () {
    throws(InvalidArgumentException::class, fn () => Pricing::quote([['size_id' => 3, 'qty' => 0]], cat(), null, null, 0));
    throws(InvalidArgumentException::class, fn () => Pricing::quote([['size_id' => 3, 'qty' => 100]], cat(), null, null, 0));
    throws(InvalidArgumentException::class, fn () => Pricing::quote([['size_id' => 5, 'qty' => 1]], cat(), null, null, 0));
    throws(InvalidArgumentException::class, fn () => Pricing::quote([['size_id' => 3, 'qty' => 1, 'addon_ids' => [8]]], cat(), null, null, 0));
});

test('bảng ca mẫu dùng chung với JavaScript (tests/fixtures/pricing.json)', function () {
    $fx = json_decode((string) file_get_contents(APP_ROOT . '/tests/fixtures/pricing.json'), true);
    ok(count($fx['cases']) >= 8);
    foreach ($fx['cases'] as $c) {
        $q = Pricing::quote($c['lines'], ['sizes' => array_map(fn ($s) => $s + ['type' => 'print'], $fx['catalog']['sizes']), 'addons' => $fx['catalog']['addons']], null, $c['zoneFee'], $c['freeShipFrom']);
        eq($c['expect']['subtotal'], $q['subtotal'], $c['name']);
        eq($c['expect']['ship_fee'], $q['ship_fee'], $c['name']);
        eq($c['expect']['total'], $q['total'], $c['name']);
        eq($c['expect']['units'], array_column($q['lines'], 'unit'), $c['name']);
        eq($c['expect']['hint'], Pricing::nextTier($q['qty_by_size'], $fx['catalog']['sizes']), $c['name'] . ' (gợi ý)');
    }
});

test('định dạng tiền VND', function () {
    // SPEC 11: mọi ngôn ngữ cùng kiểu "1.500.000 ₫" (khoảng trắng không ngắt dòng)
    eq("1.234.000\u{a0}₫", Pricing::vnd(1234000));
    eq("0\u{a0}₫", Pricing::vnd(0));
    eq("1.234.000\u{a0}₫", Pricing::vnd(1234000, 'en'));
    eq("−5.000\u{a0}₫", App\I18n::vnd(-5000));
});
