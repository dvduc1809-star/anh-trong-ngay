<?php
use App\Imposition;

/** Kiểm một tờ: không chồng lấn, có khe cắt, nằm trong vùng xếp ảnh, đúng kích thước tấm. */
function imp_check_sheet(array $sheet, array $sizes, string $tag): void
{
    [$aw, $ah] = Imposition::area();
    $gap = Imposition::DEFAULTS['gap'] - 1e-6;
    $items = $sheet['items'];
    foreach ($items as $i => $a) {
        [$w, $h] = $sizes[$a['key']];
        $dims = $a['rot'] ? [$h, $w] : [$w, $h];
        eq([(float) $dims[0], (float) $dims[1]], [(float) $a['w'], (float) $a['h']], "$tag kích thước tấm");
        if ($sheet['oversize']) {
            continue;
        }
        ok($a['x'] >= -1e-6 && $a['y'] >= -1e-6 && $a['x'] + $a['w'] <= $aw + 1e-6 && $a['y'] + $a['h'] <= $ah + 1e-6, "$tag nằm trong vùng in");
        foreach ($items as $j => $b) {
            if ($j <= $i) {
                continue;
            }
            $sepX = $a['x'] + $a['w'] + $gap <= $b['x'] || $b['x'] + $b['w'] + $gap <= $a['x'];
            $sepY = $a['y'] + $a['h'] + $gap <= $b['y'] || $b['y'] + $b['h'] + $gap <= $a['y'];
            ok($sepX || $sepY, "$tag tấm $i và $j chồng nhau hoặc thiếu khe cắt");
        }
    }
    if (!$sheet['oversize']) {
        ok(imp_guillotine($items, 0, 0, $aw, $ah), "$tag phải cắt được bằng bàn cắt (mọi đường cắt chạy suốt)");
    }
}

/** Có cắt được tách các tấm bằng những đường cắt chạy suốt khối hay không (đệ quy). */
function imp_guillotine(array $items, float $x0, float $y0, float $x1, float $y1): bool
{
    if (count($items) <= 1) {
        return true;
    }
    foreach (['x', 'y'] as $ax) {
        $d = $ax === 'x' ? 'w' : 'h';
        $cuts = [];
        foreach ($items as $it) {
            $cuts[] = $it[$ax] + $it[$d];
        }
        foreach (array_unique($cuts) as $c) {
            $lo = array_values(array_filter($items, fn ($it) => $it[$ax] + $it[$d] <= $c + 1e-6));
            $hi = array_values(array_filter($items, fn ($it) => $it[$ax] >= $c - 1e-6));
            if ($lo && $hi && count($lo) + count($hi) === count($items)) {
                return $ax === 'x'
                    ? imp_guillotine($lo, $x0, $y0, $c, $y1) && imp_guillotine($hi, $c, $y0, $x1, $y1)
                    : imp_guillotine($lo, $x0, $y0, $x1, $c) && imp_guillotine($hi, $x0, $c, $x1, $y1);
            }
        }
    }
    return false;
}

test('SPEC 8.3 · đạt số tấm tối thiểu mỗi tờ với thông số mặc định', function () {
    $table = [
        '6×9' => [60, 90, 9], '9×12' => [90, 120, 4], '10×15' => [100, 150, 3], '13×18' => [130, 180, 2], '15×21' => [150, 210, 1],
        'Ảnh thẻ 3×4' => [30, 40, 42], 'Ảnh thẻ 4×6' => [40, 60, 18], 'Polaroid vuông' => [88, 107, 5], 'Polaroid mini' => [54, 86, 10],
    ];
    foreach ($table as $name => [$w, $h, $min]) {
        $n = Imposition::capacity($w, $h);
        ok($n >= $min, "$name: $n tấm/tờ, cần ≥ $min");
        $sheets = Imposition::pack([['key' => 'a', 'w' => $w, 'h' => $h, 'qty' => $n]]);
        eq(1, count($sheets), "$name: $n tấm vừa đúng 1 tờ");
        imp_check_sheet($sheets[0], ['a' => [$w, $h]], $name);
    }
});

test('vùng xếp ảnh theo thông số: lề 3, nhãn 5', function () {
    eq([204.0, 286.0], Imposition::area());
    eq([200.0, 282.0], Imposition::area(['margin' => 5, 'label' => 5]));
    ok(Imposition::isOversize(210, 297));
    ok(!Imposition::isOversize(150, 210));
    ok(!Imposition::isOversize(210, 150), 'xoay được thì không quá khổ');
    eq(1, Imposition::capacity(210, 297));
});

test('A4 nguyên tờ: một tấm mỗi tờ, không ghép chung với khổ khác', function () {
    $s = Imposition::pack([['key' => 'a4', 'w' => 210, 'h' => 297, 'qty' => 2], ['key' => 'x', 'w' => 100, 'h' => 150, 'qty' => 3]]);
    eq(3, count($s));
    eq(2, count(array_filter($s, fn ($x) => $x['oversize'])));
    throws(InvalidArgumentException::class, fn () => Imposition::pack([['key' => 'big', 'w' => 300, 'h' => 400, 'qty' => 1]]));
});

test('khổ trộn: ghép chung tờ, không chồng lấn, cắt thẳng được, luôn ≤ cách xếp lưới đơn giản', function () {
    $sizes = ['6×9' => [60, 90], '9×12' => [90, 120], '10×15' => [100, 150], '13×18' => [130, 180], '15×21' => [150, 210], '3×4' => [30, 40], '4×6' => [40, 60]];
    mt_srand(20261211);
    $keys = array_keys($sizes);
    for ($t = 0; $t < 40; $t++) {
        $pieces = [];
        $normal = [];
        foreach ((array) array_rand(array_flip($keys), mt_rand(1, 4)) as $k) {
            $q = mt_rand(1, 25);
            $pieces[] = ['key' => $k, 'w' => $sizes[$k][0], 'h' => $sizes[$k][1], 'qty' => $q];
            $normal[$k] = ['w' => (float) $sizes[$k][0], 'h' => (float) $sizes[$k][1], 'qty' => $q];
        }
        $sheets = Imposition::pack($pieces);
        $placed = [];
        foreach ($sheets as $i => $sh) {
            imp_check_sheet($sh, $sizes, "tổ hợp $t tờ $i");
            foreach ($sh['items'] as $it) {
                $placed[$it['key']] = ($placed[$it['key']] ?? 0) + 1;
            }
        }
        foreach ($pieces as $p) {
            eq($p['qty'], $placed[$p['key']] ?? 0, "tổ hợp $t: đủ số tấm {$p['key']}");
        }
        ok(count($sheets) <= count(Imposition::grid($normal)), "tổ hợp $t: không tốn tờ hơn lưới đơn giản");
    }
});

test('khổ trộn tận dụng chỗ trống: 2 tấm 10×15 + 6 tấm 3×4 vừa 1 tờ', function () {
    $s = Imposition::pack([['key' => 'a', 'w' => 100, 'h' => 150, 'qty' => 2], ['key' => 'b', 'w' => 30, 'h' => 40, 'qty' => 6]]);
    eq(1, count($s));
});

test('đơn lớn tính nhanh (200 tấm, 5 khổ) và đếm đường cắt', function () {
    $t = microtime(true);
    $s = Imposition::pack([
        ['key' => 'a', 'w' => 100, 'h' => 150, 'qty' => 120], ['key' => 'b', 'w' => 130, 'h' => 180, 'qty' => 30],
        ['key' => 'c', 'w' => 60, 'h' => 90, 'qty' => 30], ['key' => 'd', 'w' => 90, 'h' => 120, 'qty' => 15], ['key' => 'e', 'w' => 150, 'h' => 210, 'qty' => 5],
    ]);
    ok(microtime(true) - $t < 5, 'dưới 5 giây');
    ok(count($s) <= 64);
    eq(6, Imposition::cutCount(['items' => [['x' => 0, 'y' => 0, 'w' => 100, 'h' => 150], ['x' => 102, 'y' => 0, 'w' => 100, 'h' => 150]]]), '2 tấm cạnh nhau: 4 đường dọc + 2 đường ngang');
});
