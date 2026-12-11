<?php
use App\Imposition;
use App\SheetLayout;

/** Ghép rồi chuyển sang toạ độ tờ; $fill: mọi tấm in tràn. */
function layout_sheets(array $pieces, ?array $spec = null, bool $fill = true): array
{
    $spec ??= Imposition::defaultSpec() + ['borderless' => true];
    return SheetLayout::fromPack(Imposition::pack($pieces, $spec)['sheets'], $spec, fn () => $fill);
}

/** Kiểm mọi tính chất bắt buộc của một tờ (SPEC 8.1, 8.4). */
function assert_sheet(array $s, string $name): void
{
    $spec = $s['spec'];
    [$x0, $y0, $x1, $y1, $y2] = SheetLayout::bounds($spec);
    $e = 1e-6;
    if ($s['full']) {
        eq([], SheetLayout::marks($s), "$name: tờ một tấm A4 không có vạch cắt");
        return;
    }
    $rects = [];
    foreach ($s['items'] as $i => $it) {
        ok($it['x'] >= $x0 - $e && $it['y'] >= $y0 - $e && $it['x'] + $it['w'] <= $x1 + $e && $it['y'] + $it['h'] <= $y1 + $e, "$name: khung cắt tấm $i nằm trong vùng in, trên dải nhãn");
        $r = SheetLayout::imageRect($it, $spec);
        ok($r[3] <= $y1 + $e, "$name: ảnh tấm $i không lấn xuống dải nhãn");
        [$l, $t, $rr, $b] = SheetLayout::bleedOf($it, $spec);
        foreach ([$l, $t, $rr, $b] as $v) {
            ok($v >= 0 && $v <= $spec['gap'] / 2 + $e, "$name: phần tràn ≤ nửa khe cắt");
        }
        if (!$it['bleed']) {
            eq([0.0, 0.0, 0.0, 0.0], [$l, $t, $rr, $b], "$name: tấm giữ trọn không có phần tràn");
        }
        $rects[] = $r;
    }
    // ảnh hai tấm không chồng nhau (kể cả phần tràn)
    foreach ($rects as $i => $a) {
        foreach ($rects as $j => $b) {
            if ($j > $i) {
                ok($a[2] <= $b[0] + $e || $b[2] <= $a[0] + $e || $a[3] <= $b[1] + $e || $b[3] <= $a[1] + $e, "$name: ảnh tấm $i và $j chồng nhau");
            }
        }
    }
    $cuts = SheetLayout::cutLines($s);
    foreach (SheetLayout::marks($s) as $k => $m) {
        [$ax, $ay, $bx, $by] = $m;
        // trong vùng in (gồm dải nhãn), ở mép vùng in hoặc trong làn của dải nhãn
        ok(min($ax, $bx) >= $x0 - $e && max($ax, $bx) <= $x1 + $e && min($ay, $by) >= $y0 - $e && max($ay, $by) <= $y2 + $e, "$name: vạch $k trong vùng in");
        $len = hypot($bx - $ax, $by - $ay);
        ok($len >= SheetLayout::MARK_MIN - $e && $len <= SheetLayout::MARK_MAX + $e, "$name: vạch $k dài $len mm");
        // thẳng hàng với một đường cắt
        if ($m['line'][0] === 'x') {
            ok(abs($ax - $bx) < $e && in_array($ax, $cuts['x'], true), "$name: vạch dọc $k thẳng hàng đường cắt");
            ok(abs($ay - $y0) < $e || $ay >= $y1 - $e, "$name: vạch dọc $k ở mép trên hoặc trong dải nhãn");
        } else {
            ok(abs($ay - $by) < $e && in_array($ay, $cuts['y'], true), "$name: vạch ngang $k thẳng hàng đường cắt");
            ok(abs($ax - $x0) < $e || abs($bx - $x1) < $e, "$name: vạch ngang $k ở mép trái hoặc phải");
        }
        // không đè lên ảnh
        foreach ($rects as $i => $r) {
            $hit = max($ax, $bx) > $r[0] + $e && min($ax, $bx) < $r[2] - $e && max($ay, $by) > $r[1] + $e && min($ay, $by) < $r[3] - $e;
            $touch = $m['line'][0] === 'x'
                ? ($ax > $r[0] - $e && $ax < $r[2] + $e && max($ay, $by) > $r[1] - SheetLayout::MARK_CLEAR + $e && min($ay, $by) < $r[3] + SheetLayout::MARK_CLEAR - $e)
                : ($ay > $r[1] - $e && $ay < $r[3] + $e && max($ax, $bx) > $r[0] - SheetLayout::MARK_CLEAR + $e && min($ax, $bx) < $r[2] + SheetLayout::MARK_CLEAR - $e);
            ok(!$hit && !$touch, "$name: vạch $k đè lên / sát ảnh tấm $i");
        }
    }
}

test('SPEC 8.3 · mọi khổ trong bảng: tờ đúng tính chất, mọi đường cắt đều có vạch', function () {
    foreach ([[60, 90, 9], [90, 120, 4], [100, 150, 3], [130, 180, 2], [150, 210, 1], [30, 40, 42], [40, 60, 18], [88, 107, 5], [54, 86, 10]] as [$w, $h, $n]) {
        foreach ([true, false] as $fill) {
            $sheets = layout_sheets([['key' => 'a', 'w' => $w, 'h' => $h, 'qty' => $n]], null, $fill);
            eq(1, count($sheets));
            assert_sheet($sheets[0], "{$w}×{$h}" . ($fill ? '' : ' giữ trọn'));
            eq([], SheetLayout::unmarked($sheets[0]), "{$w}×{$h}: đường cắt thiếu vạch");
        }
    }
});

test('đường cắt dọc luôn có vạch trong làn của dải nhãn', function () {
    $s = layout_sheets([['key' => 'a', 'w' => 30, 'h' => 40, 'qty' => 42]])[0];
    [, , , $y1] = SheetLayout::bounds($s['spec']);
    $lane = array_filter(SheetLayout::marks($s), fn ($m) => $m['line'][0] === 'x' && $m[1] >= $y1);
    eq(count(SheetLayout::cutLines($s)['x']), count($lane));
    foreach ($lane as $m) {
        near($y1 + SheetLayout::LANE_TOP, $m[1], 1e-9);
        near($y1 + SheetLayout::LANE_BOTTOM, $m[3], 1e-9);
    }
    // chữ dải nhãn nằm dưới làn vạch cắt
    [, $base] = SheetLayout::labelAt($s['spec']);
    ok($base - SheetLayout::LABEL_PT * 0.75 * 25.4 / 72 > $y1 + SheetLayout::LANE_BOTTOM, 'chữ không đè vạch cắt');
});

test('khổ trộn ngẫu nhiên: tờ luôn đúng tính chất; ≥ 97% đường cắt có vạch', function () {
    $sizes = [[60, 90], [90, 120], [100, 150], [130, 180], [150, 210], [30, 40], [40, 60], [88, 107], [54, 86], [100, 100]];
    mt_srand(20261211);
    $cuts = 0;
    $miss = 0;
    for ($t = 0; $t < 40; $t++) {
        $pieces = [];
        for ($i = 0, $k = mt_rand(1, 4); $i < $k; $i++) {
            [$w, $h] = $sizes[mt_rand(0, count($sizes) - 1)];
            $pieces[] = ['key' => "p$t-$i", 'w' => $w, 'h' => $h, 'qty' => mt_rand(1, 12)];
        }
        foreach (layout_sheets($pieces, null, (bool) ($t % 2)) as $si => $s) {
            assert_sheet($s, "ca $t tờ $si");
            $c = SheetLayout::cutLines($s);
            $cuts += count($c['x']) + count($c['y']);
            $miss += count(SheetLayout::unmarked($s));
        }
    }
    ok($miss / max(1, $cuts) <= 0.03, "thiếu vạch $miss / $cuts đường cắt");
});

test('phần tràn: không quá nửa khe cắt, bỏ ở cạnh ngoài khi cần chỗ cho vạch cắt', function () {
    $spec = ['bleed' => 3.0] + Imposition::defaultSpec() + ['borderless' => true];
    eq(1.0, SheetLayout::normSpec($spec)['bleed'], 'tràn 3 mm với khe 2 mm → 1 mm');
    // 10×15 ×3: hai tấm dọc chiếm 202/204 mm → dồn phần thừa sang trái, bỏ phần tràn cạnh trái để có vạch
    $s = layout_sheets([['key' => 'a', 'w' => 100, 'h' => 150, 'qty' => 3]])[0];
    $left = array_values(array_filter($s['items'], fn ($it) => abs($it['x'] - 5.0) < 1e-6));
    ok(count($left) >= 1, 'có tấm sát trái (lề 3 + dồn 2 mm)');
    foreach ($left as $it) {
        eq(0.0, SheetLayout::bleedOf($it, $s['spec'])[0], 'tấm sát trái không tràn sang trái');
    }
    eq(1.5, SheetLayout::shift(1.5, 1.0), 'phần thừa nhỏ: dồn hết sang trái');
    eq(5.0, SheetLayout::shift(20, 1.0), 'phần thừa lớn: dịch tối đa 5 mm');
    eq(2.5, SheetLayout::shift(5, 1.0), 'đủ chỗ hai bên: chia đều');
});

test('A4 nguyên tờ: không lề phủ cả tờ; tắt không lề thì thu nhỏ giữ tỉ lệ, lề trắng ≥ lề máy', function () {
    $spec = Imposition::defaultSpec() + ['borderless' => true];
    eq([0.0, 0.0, 210.0, 297.0], SheetLayout::fullBox(210, 297, $spec));
    $spec['borderless'] = false;
    [$x, $y, $w, $h] = SheetLayout::fullBox(210, 297, $spec);
    near(210 / 297, $w / $h, 1e-3, 'giữ tỉ lệ');
    ok($x >= 3 - 1e-9 && $y >= 3 - 1e-9 && $x + $w <= 207 + 1e-9 && $y + $h <= 294 + 1e-9, 'trong lề 3 mm');
    near(3.0, $x, 1e-6, 'sát lề trái/phải');
    $s = layout_sheets([['key' => 'a4', 'w' => 210, 'h' => 297, 'qty' => 1]], $spec)[0];
    ok($s['full'] && !$s['items'][0]['bleed']);
    assert_sheet($s, 'A4 thu nhỏ');
});

test('dải nhãn: chữ không dấu, chỉ ASCII, có mã đơn / số tờ / chất liệu / khổ', function () {
    $t = SheetLayout::labelText(['code' => 'IA-0012', 'no' => 2, 'total' => 5, 'media' => 'Giấy ảnh bóng A4', 'sizes' => '10×15 x3, 6×9 x2']);
    eq('IA-0012  |  To 2/5  |  Giay anh bong A4  |  10x15 x3, 6x9 x2', $t);
    eq('IA-0012  |  IN LAI #1  |  Decal in phun A4  |  9x12 x1',
        SheetLayout::labelText(['code' => 'IA-0012', 'no' => 1, 'total' => 5, 'media' => 'Decal in phun A4', 'sizes' => '9×12 x1', 'reprint' => true]));
    eq(null, SheetLayout::labelAt(['label' => 2.0] + Imposition::defaultSpec()), 'dải nhãn hẹp quá thì không ghi chữ');
});
