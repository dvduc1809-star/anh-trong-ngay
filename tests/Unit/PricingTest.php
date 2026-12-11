<?php
use App\Pricing;

/** @return array{catalog: array, cases: list<array>} */
function pricing_fixture(): array
{
    $f = json_decode((string) file_get_contents(APP_ROOT . '/tests/fixtures/pricing.json'), true);
    $cat = ['sizes' => [], 'addons' => []];
    foreach ($f['catalog']['sizes'] as $id => $s) {
        $cat['sizes'][(int) $id] = $s;
    }
    foreach ($f['catalog']['addons'] as $id => $a) {
        $cat['addons'][(int) $id] = $a;
    }
    return ['catalog' => $cat, 'cases' => $f['cases']];
}

test('bảng ca tính tiền dùng chung PHP–JS (tests/fixtures/pricing.json)', function () {
    $f = pricing_fixture();
    ok(count($f['cases']) >= 15);
    foreach ($f['cases'] as $c) {
        $q = Pricing::quote($c['lines'], $f['catalog'], $c['coupon'], $c['zone'], $c['free']);
        foreach ($c['expect'] as $k => $v) {
            $got = match ($k) {
                'units' => array_column($q['lines'], 'unit'),
                'totals' => array_column($q['lines'], 'total'),
                'hints' => array_map(fn ($h) => $h, $q['hints']),
                default => $q[$k],
            };
            if ($k === 'hints') {
                $v = array_combine(array_map('intval', array_keys($v)), array_values($v)) ?: [];
            }
            eq($v, $got, $c['name'] . ' › ' . $k);
        }
        eq($q['subtotal'] - $q['discount'] + $q['ship_fee'], $q['total'], $c['name'] . ' › tổng = tạm tính − giảm + giao');
    }
});

test('số tấm âm, quá 99, khổ hay tuỳ chọn lạ bị từ chối', function () {
    $cat = pricing_fixture()['catalog'];
    throws(InvalidArgumentException::class, fn () => Pricing::quote([['size_id' => 3, 'qty' => -1]], $cat, null, null, 0));
    throws(InvalidArgumentException::class, fn () => Pricing::quote([['size_id' => 3, 'qty' => 100]], $cat, null, null, 0));
    throws(InvalidArgumentException::class, fn () => Pricing::quote([['size_id' => 77, 'qty' => 1]], $cat, null, null, 0));
    throws(InvalidArgumentException::class, fn () => Pricing::quote([['size_id' => 3, 'qty' => 1, 'addons' => [9]]], $cat, null, null, 0));
});

test('đơn giá theo bậc: chọn bậc cao nhất đã đạt, bỏ bậc sai', function () {
    $tiers = [['min_qty' => 50, 'unit_price' => 4000], ['min_qty' => 20, 'unit_price' => 4500], ['min_qty' => 0, 'unit_price' => 1]];
    eq(5000, Pricing::unitPrice(5000, $tiers, 19));
    eq(4500, Pricing::unitPrice(5000, $tiers, 20));
    eq(4500, Pricing::unitPrice(5000, $tiers, 49));
    eq(4000, Pricing::unitPrice(5000, $tiers, 51));
    eq(null, Pricing::nextTier(5000, $tiers, 50));
});

test('định dạng tiền VND', function () {
    eq('1.234.000đ', Pricing::vnd(1234000));
    eq('0đ', Pricing::vnd(0));
    eq('1,234,000₫', Pricing::vnd(1234000, 'en'));
});
