<?php
// Ghép khổ lên A4 (SPEC 8.2, 8.3). Giai đoạn 2 dùng để tính công suất theo tờ; giai đoạn 3 dựng file PDF từ cùng thuật toán.
use App\Imposition;

/** Kiểm một tờ: trong vùng đặt, không chồng nhau, cách nhau ít nhất một khe cắt, cắt được bằng bàn cắt. */
function imp_check_sheet(array $sheet, array $spec, string $label): void
{
    $a = Imposition::area($spec);
    $g = Imposition::spec($spec)['gutter'];
    $items = $sheet['items'];
    foreach ($items as $i => $p) {
        ok($p['x'] >= $a['x'] - 1e-6 && $p['y'] >= $a['y'] - 1e-6 && $p['x'] + $p['w'] <= $a['x'] + $a['w'] + 1e-6 && $p['y'] + $p['h'] <= $a['y'] + $a['h'] + 1e-6, "$label: tấm $i nằm ngoài vùng in");
        foreach ($items as $j => $q) {
            if ($j <= $i) {
                continue;
            }
            $sepX = $p['x'] + $p['w'] + $g <= $q['x'] + 1e-6 || $q['x'] + $q['w'] + $g <= $p['x'] + 1e-6;
            $sepY = $p['y'] + $p['h'] + $g <= $q['y'] + 1e-6 || $q['y'] + $q['h'] + $g <= $p['y'] + 1e-6;
            ok($sepX || $sepY, "$label: tấm $i và $j chồng nhau hoặc sát hơn khe cắt");
        }
    }
    ok(imp_guillotine($items), "$label: không cắt được bằng các nhát cắt thẳng suốt");
}

/** Có một đường thẳng dọc hoặc ngang chia nhóm tấm làm hai mà không cắt qua tấm nào, và đệ quy được (guillotine). */
function imp_guillotine(array $items): bool
{
    if (count($items) <= 1) {
        return true;
    }
    foreach (['x' => 'w', 'y' => 'h'] as $k => $d) {
        foreach ($items as $p) {
            $line = $p[$k] + $p[$d];
            $left = array_values(array_filter($items, fn ($q) => $q[$k] + $q[$d] <= $line + 1e-6));
            $right = array_values(array_filter($items, fn ($q) => $q[$k] >= $line - 1e-6));
            if ($left && $right && count($left) + count($right) === count($items)) {
                return imp_guillotine($left) && imp_guillotine($right);
            }
        }
    }
    return false;
}

test('bảng 8.3: số tấm tối thiểu mỗi tờ A4 với thông số mặc định', function () {
    $table = [[60, 90, 9], [90, 120, 4], [100, 150, 3], [130, 180, 2], [150, 210, 1], [30, 40, 42], [40, 60, 18], [88, 107, 5], [54, 86, 10]];
    foreach ($table as [$w, $h, $min]) {
        $n = Imposition::perSheet($w, $h);
        ok($n >= $min, "{$w}×{$h}: $n tấm/tờ, cần ít nhất $min");
        $r = Imposition::layout([['key' => 'k', 'w' => $w, 'h' => $h, 'qty' => $n]]);
        eq(1, $r['count'], "{$w}×{$h}: $n tấm vừa 1 tờ");
        imp_check_sheet($r['sheets'][0], [], "{$w}×{$h}");
    }
});

test('vùng in: A4 trừ lề 3 mm mỗi cạnh và dải nhãn 5 mm', function () {
    eq(['w' => 204.0, 'h' => 286.0, 'x' => 3.0, 'y' => 3.0], Imposition::area([]));
    eq(['w' => 200.0, 'h' => 277.0, 'x' => 5.0, 'y' => 5.0], Imposition::area(['margin' => 5, 'label' => 10]));
    eq(2.0, Imposition::spec(['gutter' => 'abc'])['gutter'], 'giá trị sai → mặc định');
});

test('khổ không vừa vùng in (A4 nguyên tờ) in mỗi tấm một tờ, đánh dấu không lề', function () {
    $r = Imposition::layout([['key' => 'A4', 'w' => 210, 'h' => 297, 'qty' => 3], ['key' => '10x15', 'w' => 100, 'h' => 150, 'qty' => 3]]);
    eq(4, $r['count']);
    eq(3, count(array_filter($r['sheets'], fn ($s) => $s['full'])));
    eq([0.0, 0.0, 210.0, 297.0], [$r['sheets'][3]['items'][0]['x'], $r['sheets'][3]['items'][0]['y'], $r['sheets'][3]['items'][0]['w'], $r['sheets'][3]['items'][0]['h']]);
});

test('khổ trộn trong một đơn được ghép chung tờ; đủ số tấm, đúng kích thước từng khổ', function () {
    $groups = [['key' => '10x15', 'w' => 100, 'h' => 150, 'qty' => 2], ['key' => '13x18', 'w' => 130, 'h' => 180, 'qty' => 1]];
    $r = Imposition::layout($groups);
    eq(1, $r['count'], 'hai 10×15 + một 13×18 vừa một tờ');
    $by = [];
    foreach ($r['sheets'][0]['items'] as $p) {
        $by[$p['key']][] = $p['rotated'] ? [$p['h'], $p['w']] : [$p['w'], $p['h']];
    }
    eq([[100.0, 150.0], [100.0, 150.0]], $by['10x15']);
    eq([[130.0, 180.0]], $by['13x18']);
    imp_check_sheet($r['sheets'][0], [], 'trộn');
});

test('ngẫu nhiên 300 tổ hợp khổ: không chồng lấn, trong vùng in, cắt thẳng được, không tệ hơn xếp lưới', function () {
    mt_srand(20261211);
    $sizes = [[60, 90], [90, 120], [100, 150], [130, 180], [150, 210], [30, 40], [40, 60], [88, 107], [54, 86], [100, 100], [127, 178]];
    $specs = [[], ['gutter' => 0], ['margin' => 5, 'label' => 8, 'gutter' => 3]];
    for ($t = 0; $t < 300; $t++) {
        $spec = $specs[$t % 3];
        $groups = [];
        $total = 0;
        foreach ((array) array_rand($sizes, mt_rand(1, 4)) as $k) {
            $q = mt_rand(1, 25);
            $total += $q;
            $groups[] = ['key' => 'k' . $k, 'w' => $sizes[$k][0], 'h' => $sizes[$k][1], 'qty' => $q];
        }
        $r = Imposition::layout($groups, $spec);
        ok($r['count'] <= $r['grid'], "ca $t: {$r['count']} tờ, xếp lưới {$r['grid']} tờ");
        $placed = 0;
        foreach ($r['sheets'] as $i => $sh) {
            $placed += count($sh['items']);
            if ($t % 10 === 0) {
                imp_check_sheet($sh, $spec, "ca $t tờ $i");
            }
        }
        eq($total, $placed, "ca $t: đủ số tấm");
    }
});

test('nhanh: đơn 200 tấm nhiều khổ ghép xong dưới 2 giây (shared hosting)', function () {
    $t0 = microtime(true);
    $r = Imposition::layout([
        ['key' => 'a', 'w' => 100, 'h' => 150, 'qty' => 120], ['key' => 'b', 'w' => 60, 'h' => 90, 'qty' => 40],
        ['key' => 'c', 'w' => 130, 'h' => 180, 'qty' => 15], ['key' => 'd', 'w' => 90, 'h' => 120, 'qty' => 15], ['key' => 'e', 'w' => 30, 'h' => 40, 'qty' => 10],
    ]);
    ok(microtime(true) - $t0 < 2.0, 'mất ' . round(microtime(true) - $t0, 2) . ' giây');
    ok($r['count'] < $r['grid']);
});
