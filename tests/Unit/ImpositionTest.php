<?php
use App\Imposition;

/** Kiểm từng tờ: tấm nằm trong vùng in, không chồng nhau, khe giữa hai tấm ≥ khe cắt. */
function assert_layout(array $r, array $spec): void
{
    [$W, $H] = Imposition::area($spec);
    foreach ($r['sheets'] as $si => $s) {
        if ($s['full']) {
            eq(1, count($s['items']), "tờ $si in không lề chỉ có 1 tấm");
            continue;
        }
        foreach ($s['items'] as $i => $a) {
            ok($a['x'] >= -1e-9 && $a['y'] >= -1e-9 && $a['x'] + $a['w'] <= $W + 1e-9 && $a['y'] + $a['h'] <= $H + 1e-9, "tờ $si tấm $i nằm trong vùng in");
            foreach ($s['items'] as $j => $b) {
                if ($j <= $i) {
                    continue;
                }
                $apart = $a['x'] + $a['w'] + $spec['gap'] <= $b['x'] + 1e-9 || $b['x'] + $b['w'] + $spec['gap'] <= $a['x'] + 1e-9
                    || $a['y'] + $a['h'] + $spec['gap'] <= $b['y'] + 1e-9 || $b['y'] + $b['h'] + $spec['gap'] <= $a['y'] + 1e-9;
                ok($apart, "tờ $si: tấm $i và $j chồng nhau hoặc thiếu khe cắt");
            }
        }
    }
}

test('SPEC 8.3 · đạt số tấm tối thiểu mỗi tờ với thông số mặc định', function () {
    $spec = Imposition::defaultSpec();
    $table = [[60, 90, 9], [90, 120, 4], [100, 150, 3], [130, 180, 2], [150, 210, 1], [30, 40, 42], [40, 60, 18], [88, 107, 5], [54, 86, 10]];
    foreach ($table as [$w, $h, $min]) {
        $cap = Imposition::capacity($w, $h, $spec);
        ok($cap >= $min, "{$w}×{$h}: $cap tấm/tờ, cần ≥ $min");
        $r = Imposition::pack([['key' => 'x', 'w' => $w, 'h' => $h, 'qty' => $min]], $spec);
        eq(1, $r['count'], "{$w}×{$h}: $min tấm vừa 1 tờ");
        eq($min, count($r['sheets'][0]['items']));
        assert_layout($r, $spec);
    }
});

test('SPEC 8.2 · luôn ít tờ bằng hoặc hơn cách xếp lưới đơn giản (mọi tổ hợp khổ thử)', function () {
    $spec = Imposition::defaultSpec();
    $sizes = [[60, 90], [90, 120], [100, 150], [130, 180], [150, 210], [30, 40], [40, 60], [88, 107], [54, 86], [100, 100]];
    mt_srand(20261210);
    for ($t = 0; $t < 60; $t++) {
        $pieces = [];
        $k = mt_rand(1, 4);
        for ($i = 0; $i < $k; $i++) {
            [$w, $h] = $sizes[mt_rand(0, count($sizes) - 1)];
            $pieces[] = ['key' => "p$t-$i", 'w' => $w, 'h' => $h, 'qty' => mt_rand(1, 25)];
        }
        $r = Imposition::pack($pieces, $spec);
        $grid = Imposition::gridCount($pieces, $spec);
        ok($r['count'] <= $grid, "ca $t: " . $r['count'] . " tờ > lưới $grid · " . json_encode($pieces));
        eq(array_sum(array_column($pieces, 'qty')), array_sum(array_map(fn ($s) => count($s['items']), $r['sheets'])), "ca $t: đủ số tấm");
        assert_layout($r, $spec);
    }
});

test('khổ khác nhau trong cùng đơn được ghép chung tờ để tận dụng chỗ trống', function () {
    $spec = Imposition::defaultSpec();
    // 2 tấm 10×15 dọc + 1 tấm 9×12 vừa một tờ; xếp lưới từng khổ riêng thì cần 2 tờ
    $pieces = [['key' => 'a', 'w' => 100, 'h' => 150, 'qty' => 2], ['key' => 'b', 'w' => 90, 'h' => 120, 'qty' => 1]];
    eq(1, Imposition::count($pieces, $spec));
    eq(2, Imposition::gridCount($pieces, $spec));
});

test('A4 nguyên tờ: một tấm mỗi tờ, in không lề; tấm lớn hơn A4 bị từ chối', function () {
    $spec = Imposition::defaultSpec();
    $r = Imposition::pack([['key' => 'a4', 'w' => 210, 'h' => 297, 'qty' => 2], ['key' => 's', 'w' => 100, 'h' => 150, 'qty' => 1]], $spec);
    eq(3, $r['count']);
    eq([false, true, true], array_column($r['sheets'], 'full'));
    throws(InvalidArgumentException::class, fn () => Imposition::pack([['key' => 'x', 'w' => 300, 'h' => 300]], $spec));
});

test('chỉ ghép cùng chất liệu', function () {
    $spec = Imposition::defaultSpec();
    $r = Imposition::pack([['key' => 'a', 'w' => 60, 'h' => 90, 'qty' => 2, 'media' => 1], ['key' => 'b', 'w' => 60, 'h' => 90, 'qty' => 2, 'media' => 2]], $spec);
    eq(2, $r['count']);
    eq([1, 2], array_column($r['sheets'], 'media'));
    foreach ($r['sheets'] as $s) {
        eq(1, count(array_unique(array_column($s['items'], 'key'))));
    }
});

test('đổi thông số (lề, khe, dải nhãn) thì vùng in đổi theo', function () {
    $spec = ['margin' => 5, 'label' => 10, 'gap' => 4] + Imposition::defaultSpec();
    eq([200, 277], Imposition::area($spec));
    ok(Imposition::capacity(100, 150, $spec) < 3, 'lề rộng hơn: 10×15 không còn được 3 tấm/tờ');
    assert_layout(Imposition::pack([['key' => 'a', 'w' => 60, 'h' => 90, 'qty' => 20]], $spec), $spec);
});

test('đơn lớn vẫn nhanh (999 tấm nhiều khổ < 2 giây)', function () {
    $t0 = microtime(true);
    $r = Imposition::pack([
        ['key' => 'a', 'w' => 100, 'h' => 150, 'qty' => 400], ['key' => 'b', 'w' => 60, 'h' => 90, 'qty' => 300],
        ['key' => 'c', 'w' => 130, 'h' => 180, 'qty' => 200], ['key' => 'd', 'w' => 30, 'h' => 40, 'qty' => 99],
    ], Imposition::defaultSpec());
    ok(microtime(true) - $t0 < 2.0, 'mất ' . round(microtime(true) - $t0, 2) . 's');
    ok($r['count'] <= Imposition::gridCount([
        ['w' => 100, 'h' => 150, 'qty' => 400], ['w' => 60, 'h' => 90, 'qty' => 300], ['w' => 130, 'h' => 180, 'qty' => 200], ['w' => 30, 'h' => 40, 'qty' => 99],
    ], Imposition::defaultSpec()));
});
