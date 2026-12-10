<?php
use App\Pricing;

test('T01 · 1 ảnh 10×15 lấy tại tiệm', function () {
    $q = Pricing::quote(5000, false, 2000, [1], null, 0);
    eq(['unit' => 5000, 'qty' => 1, 'subtotal' => 5000, 'ship_fee' => 0, 'total' => 5000], $q);
});

test('nhiều ảnh + ép plastic', function () {
    $q = Pricing::quote(5000, true, 2000, [2, 1, 1, 3, 1], null, 0);
    eq(7000, $q['unit']);
    eq(8, $q['qty']);
    eq(56000, $q['total']);
});

test('phí giao theo khu vực', function () {
    eq(55000, Pricing::quote(5000, false, 2000, [8], 15000, 0)['total']);
});

test('miễn phí giao khi đạt mức', function () {
    $q = Pricing::quote(5000, false, 2000, [60], 15000, 300000);
    eq(0, $q['ship_fee']);
    eq(300000, $q['total']);
    eq(15000, Pricing::quote(5000, false, 2000, [59], 15000, 300000)['ship_fee'], 'dưới mức vẫn tính phí');
});

test('số tấm âm hoặc quá 99 bị từ chối', function () {
    throws(InvalidArgumentException::class, fn () => Pricing::quote(5000, false, 0, [-1], null, 0));
    throws(InvalidArgumentException::class, fn () => Pricing::quote(5000, false, 0, [100], null, 0));
});

test('định dạng tiền VND', function () {
    eq('1.234.000đ', Pricing::vnd(1234000));
    eq('0đ', Pricing::vnd(0));
});
