<?php
use App\Pricing;

/** Danh mục mẫu: 10×15 có bậc giá như seed (5.000 → 4.500 từ 20 tấm → 4.000 từ 50 tấm), ép plastic 2.000. */
function pcat(): array
{
    return [
        'sizes' => [
            3 => ['price' => 5000, 'tiers' => [['min' => 20, 'price' => 4500], ['min' => 50, 'price' => 4000]], 'type' => 'print'],
            4 => ['price' => 10000, 'tiers' => [], 'type' => 'print'],
            9 => ['price' => 30000, 'tiers' => [], 'type' => 'id_photo'],
        ],
        'addons' => [1 => ['price' => 2000]],
    ];
}

test('T01 · 1 ảnh 10×15 lấy tại tiệm', function () {
    $q = Pricing::compute([['size_id' => 3, 'qty' => 1]], pcat(), null, null, 0);
    eq(5000, $q['total']);
    eq(['unit' => 5000, 'addon_unit' => 0, 'qty' => 1, 'total' => 5000], $q['lines'][0]);
});

test('nhiều ảnh + ép plastic (giữ phép tính v1: 8 tấm × 7.000)', function () {
    $lines = array_map(fn ($n) => ['size_id' => 3, 'qty' => $n, 'addons' => [1]], [2, 1, 1, 3, 1]);
    $q = Pricing::compute($lines, pcat(), null, null, 0);
    eq(8, $q['qty']);
    eq(56000, $q['total']);
});

test('phí giao theo khu vực', function () {
    eq(55000, Pricing::compute([['size_id' => 3, 'qty' => 8]], pcat(), null, 15000, 0)['total']);
});

test('miễn phí giao khi đạt mức', function () {
    $q = Pricing::compute([['size_id' => 4, 'qty' => 30]], pcat(), null, 15000, 300000);
    eq(0, $q['ship_fee']);
    eq(300000, $q['total']);
    eq(15000, Pricing::compute([['size_id' => 4, 'qty' => 29]], pcat(), null, 15000, 300000)['ship_fee'], 'dưới mức vẫn tính phí');
});

test('số tấm âm, 0 hoặc quá 99 mỗi dòng bị từ chối; khổ / tuỳ chọn lạ bị từ chối', function () {
    throws(InvalidArgumentException::class, fn () => Pricing::compute([['size_id' => 3, 'qty' => -1]], pcat(), null, null, 0));
    throws(InvalidArgumentException::class, fn () => Pricing::compute([['size_id' => 3, 'qty' => 0]], pcat(), null, null, 0));
    throws(InvalidArgumentException::class, fn () => Pricing::compute([['size_id' => 3, 'qty' => 100]], pcat(), null, null, 0));
    throws(InvalidArgumentException::class, fn () => Pricing::compute([['size_id' => 77, 'qty' => 1]], pcat(), null, null, 0));
    throws(InvalidArgumentException::class, fn () => Pricing::compute([['size_id' => 3, 'qty' => 1, 'addons' => [5]]], pcat(), null, null, 0));
});

test('định dạng tiền VND', function () {
    eq('1.234.000đ', Pricing::vnd(1234000));
    eq('0đ', Pricing::vnd(0));
});

test('bảng ca · giá theo bậc tính theo tổng số tấm cùng khổ trong đơn', function () {
    $cases = [
        // [số tấm 10×15 theo từng dòng, đơn giá mong đợi, tạm tính]
        [[19], 5000, 95000],
        [[20], 4500, 90000],
        [[10, 10], 4500, 90000],      // hai ảnh 10 tấm: cộng lại 20 tấm → bậc 20
        [[49], 4500, 220500],
        [[25, 25], 4000, 200000],
        [[99, 99], 4000, 792000],
    ];
    foreach ($cases as [$qtys, $unit, $sub]) {
        $q = Pricing::compute(array_map(fn ($n) => ['size_id' => 3, 'qty' => $n], $qtys), pcat(), null, null, 0);
        eq($unit, $q['lines'][0]['unit'], json_encode($qtys));
        eq($sub, $q['subtotal'], json_encode($qtys));
    }
    // bậc không áp sang khổ khác: 19 tấm 10×15 + 5 tấm 13×18 vẫn giá cơ bản
    $q = Pricing::compute([['size_id' => 3, 'qty' => 19], ['size_id' => 4, 'qty' => 5]], pcat(), null, null, 0);
    eq(5000, $q['lines'][0]['unit']);
    eq([3 => 19, 4 => 5], $q['qty_by_size']);
    // tuỳ chọn thêm không giảm theo bậc
    $q = Pricing::compute([['size_id' => 3, 'qty' => 20, 'addons' => [1]]], pcat(), null, null, 0);
    eq(130000, $q['total']);
});

test('unitFor / nextTier / percentOff', function () {
    $t = [['min' => 50, 'price' => 4000], ['min' => 20, 'price' => 4500]]; // thứ tự bất kỳ
    eq(5000, Pricing::unitFor(5000, $t, 1));
    eq(4500, Pricing::unitFor(5000, $t, 20));
    eq(4000, Pricing::unitFor(5000, $t, 51));
    eq(['more' => 3, 'price' => 4500], Pricing::nextTier(5000, $t, 17));
    eq(['more' => 30, 'price' => 4000], Pricing::nextTier(5000, $t, 20));
    eq(null, Pricing::nextTier(5000, $t, 50));
    eq(null, Pricing::nextTier(5000, [], 3));
    eq(4500, Pricing::percentOff(5000, 10));
    eq(4000, Pricing::percentOff(5000, 20));
    eq(4500, Pricing::percentOff(5500, 10), '4.950 làm tròn xuống 4.500');
});

test('bảng ca · mã giảm giá theo đúng thứ tự: tạm tính → giảm → so ngưỡng miễn phí giao → phí giao', function () {
    $c = fn (string $kind, int $value, int $max = 0, array $types = [], array $sizes = []) => ['kind' => $kind, 'value' => $value, 'max_discount' => $max, 'types' => $types, 'sizes' => $sizes];
    $l = [['size_id' => 3, 'qty' => 10], ['size_id' => 4, 'qty' => 2]]; // 50.000 + 20.000 = 70.000
    $cases = [
        // [mã, phí giao, ngưỡng miễn phí, giảm, phí giao sau cùng, tổng]
        [$c('percent', 10), null, 0, 7000, 0, 63000],
        [$c('percent', 10, 5000), null, 0, 5000, 0, 65000],
        [$c('amount', 20000), 15000, 0, 20000, 15000, 65000],
        [$c('amount', 999999), null, 0, 70000, 0, 0],
        [$c('percent', 10, 0, [], [4]), null, 0, 2000, 0, 68000],           // chỉ khổ 13×18
        [$c('percent', 50, 0, ['id_photo']), null, 0, 0, 0, 70000],          // không dòng nào thuộc loại mã
        [$c('free_ship', 0), 15000, 0, 0, 0, 70000],
        [$c('free_ship', 0, 10000), 15000, 0, 0, 5000, 75000],                // miễn tối đa 10.000
        [$c('percent', 10), 15000, 70000, 7000, 15000, 78000],                // sau giảm 63.000 < ngưỡng 70.000 → vẫn tính phí
        [$c('percent', 10), 15000, 63000, 7000, 0, 63000],                    // sau giảm vừa đủ ngưỡng
    ];
    foreach ($cases as $i => [$coupon, $fee, $free, $disc, $ship, $total]) {
        $q = Pricing::compute($l, pcat(), $coupon, $fee, $free);
        eq(70000, $q['subtotal'], "ca $i tạm tính");
        eq($disc, $q['discount'], "ca $i giảm");
        eq($ship, $q['ship_fee'], "ca $i phí giao");
        eq($total, $q['total'], "ca $i tổng");
        eq($q['subtotal'] - $q['discount'] + $q['ship_fee'], $q['total'], "ca $i cộng đúng");
    }
    eq(20000, Pricing::compute($l, pcat(), $c('percent', 10, 0, [], [4]), null, 0)['eligible']);
});

test('mọi số tiền là số nguyên', function () {
    $q = Pricing::compute([['size_id' => 3, 'qty' => 7, 'addons' => [1]]], pcat(), ['kind' => 'percent', 'value' => 33, 'max_discount' => 0, 'types' => [], 'sizes' => []], 15000, 0);
    foreach (['subtotal', 'discount', 'ship_fee', 'total'] as $k) {
        ok(is_int($q[$k]), $k);
    }
    eq(16170, $q['discount'], 'giảm 33% của 49.000 làm tròn xuống');
});
