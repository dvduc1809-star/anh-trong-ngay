<?php
declare(strict_types=1);

namespace App;

/**
 * Ghép các tấm in lên tờ A4 (SPEC 8.2). Hàm thuần, không đọc CSDL.
 *
 * - Xếp kiểu cắt thẳng bằng bàn cắt (guillotine): mọi đường cắt chạy suốt tờ hoặc suốt một khối.
 * - Giữa hai tấm có khe cắt (gap). Mẹo tính: cộng khe vào mỗi tấm và vào vùng in, khi đó các tấm "chạm nhau".
 * - Thử cả hai hướng cho từng tấm. Mục tiêu: ít tờ nhất, sau đó ít đường cắt nhất.
 * - Chỉ ghép trong cùng một chất liệu (media). Tấm không vừa vùng in (vd A4) in một tấm mỗi tờ, không lề.
 *
 * Kết quả luôn bằng hoặc tốt hơn cách xếp lưới đơn giản (mỗi khổ một hướng, tờ riêng) vì cách đó cũng là một ứng viên.
 * Toạ độ trả về tính bằng mm, gốc ở góc trên trái của VÙNG IN (đã trừ lề và dải nhãn).
 */
final class Imposition
{
    /** Đơn vị nội bộ: 0,1 mm (số nguyên, tránh sai số số thực). */
    private const U = 10;

    /** @var array<string, array{n:int, place:list<array{0:int,1:int,2:bool}>}> */
    private static array $patternCache = [];

    /** @var array<string,int> */
    private static array $memo = [];
    /** @var array<string,array{0:string,1:int|bool}> */
    private static array $choice = [];
    /** @var list<int> */
    private static array $normW = [];
    /** @var list<int> */
    private static array $normH = [];
    private static int $pa = 0;
    private static int $pb = 0;

    /** Thông số mặc định (SPEC 8.1). */
    public static function defaultSpec(): array
    {
        return ['sheet_w' => 210, 'sheet_h' => 297, 'margin' => 3, 'label' => 5, 'gap' => 2, 'bleed' => 1];
    }

    /** Thông số theo cài đặt của tiệm. */
    public static function spec(): array
    {
        $d = self::defaultSpec();
        $get = function (string $k, float $def): float {
            $v = Settings::get($k);
            return is_numeric($v) ? (float) $v : $def;
        };
        return [
            'sheet_w' => 210, 'sheet_h' => 297,
            'margin' => $get('imp_margin_mm', $d['margin']), 'label' => $get('imp_label_mm', $d['label']),
            'gap' => $get('imp_gap_mm', $d['gap']), 'bleed' => $get('imp_bleed_mm', $d['bleed']),
        ];
    }

    /** Kích thước vùng in (mm). @return array{0:float,1:float} */
    public static function area(array $spec): array
    {
        return [$spec['sheet_w'] - 2 * $spec['margin'], $spec['sheet_h'] - 2 * $spec['margin'] - $spec['label']];
    }

    /** Tấm có vừa vùng in (một trong hai hướng) không. */
    public static function fitsArea(float $w, float $h, array $spec): bool
    {
        [$W, $H] = self::area($spec);
        return ($w <= $W && $h <= $H) || ($h <= $W && $w <= $H);
    }

    /**
     * @param list<array{key:mixed, w:int|float, h:int|float, qty?:int, media?:int}> $pieces
     * @return array{sheets: list<array{media:int, full:bool, items:list<array{key:mixed, x:float, y:float, w:float, h:float, rot:bool}>, cuts:int}>, count:int}
     */
    public static function pack(array $pieces, array $spec): array
    {
        $byMedia = [];
        foreach ($pieces as $p) {
            $n = (int) ($p['qty'] ?? 1);
            for ($i = 0; $i < $n; $i++) {
                $byMedia[(int) ($p['media'] ?? 1)][] = ['key' => $p['key'], 'w' => (float) $p['w'], 'h' => (float) $p['h']];
            }
        }
        ksort($byMedia);
        $sheets = [];
        foreach ($byMedia as $media => $list) {
            foreach (self::packMedia($list, $spec) as $s) {
                $s['media'] = $media;
                $sheets[] = $s;
            }
        }
        return ['sheets' => $sheets, 'count' => count($sheets)];
    }

    /** Số tờ cần cho danh sách tấm. */
    public static function count(array $pieces, array $spec): int
    {
        return self::pack($pieces, $spec)['count'];
    }

    /** Số tấm tối đa của một khổ trên một tờ theo thuật toán (để kiểm bảng SPEC 8.3). */
    public static function capacity(float $w, float $h, array $spec): int
    {
        if (!self::fitsArea($w, $h, $spec)) {
            return 1;
        }
        [$a, $b, $W, $H] = self::units($w, $h, $spec);
        return self::pattern($a, $b, $W, $H)['n'];
    }

    /** Số tấm mỗi tờ khi xếp lưới đơn giản (một hướng cho cả tờ). */
    public static function gridCapacity(float $w, float $h, array $spec): int
    {
        if (!self::fitsArea($w, $h, $spec)) {
            return 1;
        }
        [$a, $b, $W, $H] = self::units($w, $h, $spec);
        return max(intdiv($W, $a) * intdiv($H, $b), intdiv($W, $b) * intdiv($H, $a));
    }

    /** Số tờ khi xếp lưới đơn giản: mỗi khổ trên tờ riêng (ứng viên so sánh trong test). */
    public static function gridCount(array $pieces, array $spec): int
    {
        $groups = [];
        foreach ($pieces as $p) {
            $k = ((int) ($p['media'] ?? 1)) . ':' . min($p['w'], $p['h']) . 'x' . max($p['w'], $p['h']);
            $groups[$k] = ($groups[$k] ?? ['w' => $p['w'], 'h' => $p['h'], 'n' => 0]);
            $groups[$k]['n'] += (int) ($p['qty'] ?? 1);
        }
        $n = 0;
        foreach ($groups as $g) {
            $n += (int) ceil($g['n'] / self::gridCapacity((float) $g['w'], (float) $g['h'], $spec));
        }
        return $n;
    }

    // ------------------------------------------------------------------ bên trong

    /** @return array{0:int,1:int,2:int,3:int} kích thước tấm và vùng in (đã cộng khe) theo đơn vị 0,1 mm */
    private static function units(float $w, float $h, array $spec): array
    {
        [$W, $H] = self::area($spec);
        $g = $spec['gap'];
        return [
            (int) round(($w + $g) * self::U), (int) round(($h + $g) * self::U),
            (int) round(($W + $g) * self::U), (int) round(($H + $g) * self::U),
        ];
    }

    /**
     * @param list<array{key:mixed, w:float, h:float}> $list
     * @return list<array{full:bool, items:list<array>, cuts:int}>
     */
    private static function packMedia(array $list, array $spec): array
    {
        $full = [];
        $fit = [];
        foreach ($list as $p) {
            if (self::fitsArea($p['w'], $p['h'], $spec)) {
                $fit[] = $p;
            } elseif ((min($p['w'], $p['h']) <= $spec['sheet_w'] && max($p['w'], $p['h']) <= $spec['sheet_h'])) {
                // In một tấm mỗi tờ ở chế độ không lề (toạ độ theo tờ, không theo vùng in)
                $rot = $p['w'] > $p['h'];
                $w = $rot ? $p['h'] : $p['w'];
                $h = $rot ? $p['w'] : $p['h'];
                $full[] = ['full' => true, 'items' => [['key' => $p['key'], 'x' => 0.0, 'y' => 0.0, 'w' => $w, 'h' => $h, 'rot' => $rot]], 'cuts' => 0];
            } else {
                throw new \InvalidArgumentException('piece larger than sheet');
            }
        }
        if (!$fit) {
            return $full;
        }
        [, , $W, $H] = self::units(1, 1, $spec);
        $gU = (int) round($spec['gap'] * self::U);
        $items = [];
        foreach ($fit as $p) {
            $items[] = ['key' => $p['key'], 'a' => (int) round(($p['w'] + $spec['gap']) * self::U), 'b' => (int) round(($p['h'] + $spec['gap']) * self::U)];
        }

        $cands = [];
        $cands[] = self::strategyPattern($items, $W, $H);
        $cands[] = self::strategyGrid($items, $W, $H);
        if (count($items) <= 400) {
            $cands[] = self::bestFree($items, $W, $H);
        }
        $best = null;
        $bestScore = null;
        foreach ($cands as $c) {
            $score = [count($c), array_sum(array_map(fn ($s) => self::cutsOf($s, $gU), $c))];
            if ($bestScore === null || $score < $bestScore) {
                $best = $c;
                $bestScore = $score;
            }
        }
        $out = [];
        foreach ((array) $best as $s) {
            $items2 = [];
            foreach ($s as [$key, $x, $y, $pw, $ph, $rot]) {
                $items2[] = ['key' => $key, 'x' => $x / self::U, 'y' => $y / self::U, 'w' => ($pw - $gU) / self::U, 'h' => ($ph - $gU) / self::U, 'rot' => $rot];
            }
            usort($items2, fn ($p, $q) => [$p['y'], $p['x']] <=> [$q['y'], $q['x']]);
            $out[] = ['full' => false, 'items' => $items2, 'cuts' => self::cutsOf($s, $gU)];
        }
        return array_merge($out, $full);
    }

    /** Số đường cắt ước tính của một tờ: số toạ độ mép tấm khác nhau theo hai chiều. */
    private static function cutsOf(array $sheet, int $gU): int
    {
        $xs = [];
        $ys = [];
        foreach ($sheet as [, $x, $y, $pw, $ph]) {
            $xs[$x] = 1;
            $xs[$x + $pw - $gU] = 1;
            $ys[$y] = 1;
            $ys[$y + $ph - $gU] = 1;
        }
        return count($xs) + count($ys);
    }

    /** Nhóm tấm theo kích thước (không phân biệt hướng), giữ thứ tự xuất hiện. */
    private static function groups(array $items): array
    {
        $g = [];
        foreach ($items as $it) {
            $k = min($it['a'], $it['b']) . 'x' . max($it['a'], $it['b']);
            $g[$k][] = $it;
        }
        // khổ lớn trước
        uasort($g, fn ($p, $q) => $q[0]['a'] * $q[0]['b'] <=> $p[0]['a'] * $p[0]['b']);
        return $g;
    }

    /**
     * Ứng viên 1: mỗi khổ dùng mẫu xếp tốt nhất (quy hoạch động) cho các tờ đầy; phần lẻ của mọi khổ
     * được ghép chung bằng thuật toán vùng trống (hoặc mỗi khổ một tờ theo mẫu, chọn cách ít tờ hơn).
     */
    private static function strategyPattern(array $items, int $W, int $H): array
    {
        $sheets = [];
        $rest = [];
        $restSheets = [];
        foreach (self::groups($items) as $group) {
            $a = $group[0]['a'];
            $b = $group[0]['b'];
            $pat = self::pattern($a, $b, $W, $H);
            $cap = max(1, $pat['n']);
            $chunks = array_chunk($group, $cap);
            foreach ($chunks as $chunk) {
                if (count($chunk) < $cap) {
                    $rest = array_merge($rest, $chunk);
                    $restSheets[] = self::fromPattern($chunk, $pat['place'], $a, $b);
                    continue;
                }
                $sheets[] = self::fromPattern($chunk, $pat['place'], $a, $b);
            }
        }
        if ($rest) {
            $free = self::bestFree($rest, $W, $H);
            $sheets = array_merge($sheets, count($free) <= count($restSheets) ? $free : $restSheets);
        }
        return $sheets;
    }

    private static function fromPattern(array $chunk, array $place, int $a, int $b): array
    {
        usort($place, fn ($p, $q) => [$p[1], $p[0]] <=> [$q[1], $q[0]]);
        $s = [];
        foreach (array_values($chunk) as $i => $it) {
            [$x, $y, $rot] = $place[$i];
            $s[] = [$it['key'], $x, $y, $rot ? $b : $a, $rot ? $a : $b, $rot];
        }
        return $s;
    }

    /** Ứng viên 2 (mốc so sánh): xếp lưới đơn giản, mỗi khổ một hướng, tờ riêng. */
    private static function strategyGrid(array $items, int $W, int $H): array
    {
        $sheets = [];
        foreach (self::groups($items) as $group) {
            $a = $group[0]['a'];
            $b = $group[0]['b'];
            $n1 = intdiv($W, $a) * intdiv($H, $b);
            $n2 = intdiv($W, $b) * intdiv($H, $a);
            [$p, $q, $rot] = $n1 >= $n2 ? [$a, $b, false] : [$b, $a, true];
            $cols = intdiv($W, $p);
            $cap = max(1, $cols * intdiv($H, $q));
            foreach (array_chunk($group, $cap) as $chunk) {
                $s = [];
                foreach ($chunk as $i => $it) {
                    $s[] = [$it['key'], ($i % $cols) * $p, intdiv($i, $cols) * $q, $p, $q, $rot];
                }
                $sheets[] = $s;
            }
        }
        return $sheets;
    }

    /** Thử nhiều cách sắp thứ tự và cách chia vùng trống, lấy kết quả tốt nhất. */
    private static function bestFree(array $items, int $W, int $H): array
    {
        $best = null;
        $bestScore = null;
        $sorts = [
            fn ($p, $q) => [$q['a'] * $q['b'], max($q['a'], $q['b'])] <=> [$p['a'] * $p['b'], max($p['a'], $p['b'])],
            fn ($p, $q) => [max($q['a'], $q['b']), min($q['a'], $q['b'])] <=> [max($p['a'], $p['b']), min($p['a'], $p['b'])],
            fn ($p, $q) => [min($q['a'], $q['b']), max($q['a'], $q['b'])] <=> [min($p['a'], $p['b']), max($p['a'], $p['b'])],
        ];
        foreach ($sorts as $sort) {
            $list = $items;
            usort($list, $sort);
            foreach (['short', 'long', 'area'] as $split) {
                $r = self::packFree($list, $W, $H, $split);
                $score = [count($r), array_sum(array_map(fn ($s) => self::cutsOf($s, 0), $r))];
                if ($bestScore === null || $score < $bestScore) {
                    $best = $r;
                    $bestScore = $score;
                }
            }
        }
        return (array) $best;
    }

    /**
     * Xếp theo danh sách vùng trống (guillotine): đặt mỗi tấm vào vùng trống vừa khít nhất (cạnh dư ngắn nhất),
     * rồi cắt phần còn lại thành hai vùng bằng một nhát cắt thẳng.
     */
    private static function packFree(array $list, int $W, int $H, string $split): array
    {
        $sheets = [];
        $free = [];
        $minSide = PHP_INT_MAX;
        foreach ($list as $it) {
            $minSide = min($minSide, $it['a'], $it['b']);
        }
        foreach ($list as $it) {
            $placed = false;
            foreach ($free as $si => $rects) {
                $bi = -1;
                $bs = null;
                $brot = false;
                foreach ($rects as $ri => [$rx, $ry, $rw, $rh]) {
                    foreach ([[$it['a'], $it['b'], false], [$it['b'], $it['a'], true]] as [$p, $q, $rot]) {
                        if ($p <= $rw && $q <= $rh) {
                            $score = [min($rw - $p, $rh - $q), max($rw - $p, $rh - $q)];
                            if ($bs === null || $score < $bs) {
                                $bs = $score;
                                $bi = $ri;
                                $brot = $rot;
                            }
                        }
                    }
                }
                if ($bi >= 0) {
                    $free[$si] = self::place($sheets[$si], $rects, $bi, $it, $brot, $split, $minSide);
                    $placed = true;
                    break;
                }
            }
            if (!$placed) {
                $sheets[] = [];
                $si = count($sheets) - 1;
                $free[$si] = self::place($sheets[$si], [[0, 0, $W, $H]], 0, $it, $it['a'] > $W || $it['b'] > $H, $split, $minSide);
            }
        }
        return $sheets;
    }

    private static function place(array &$sheet, array $rects, int $ri, array $it, bool $rot, string $split, int $minSide): array
    {
        [$x, $y, $w, $h] = $rects[$ri];
        $p = $rot ? $it['b'] : $it['a'];
        $q = $rot ? $it['a'] : $it['b'];
        $sheet[] = [$it['key'], $x, $y, $p, $q, $rot];
        unset($rects[$ri]);
        $lw = $w - $p;
        $lh = $h - $q;
        $horizontal = match ($split) {
            'short' => $lw <= $lh,               // nhát cắt ngang suốt chiều rộng: phần dưới giữ trọn bề rộng
            'long' => $lw > $lh,
            default => max($lw * $q, $w * $lh) >= max($lw * $h, $p * $lh), // giữ vùng trống lớn nhất
        };
        if ($horizontal) {
            $new = [[$x + $p, $y, $lw, $q], [$x, $y + $q, $w, $lh]];
        } else {
            $new = [[$x + $p, $y, $lw, $h], [$x, $y + $q, $p, $lh]];
        }
        foreach ($new as $r) {
            if ($r[2] >= $minSide && $r[3] >= $minSide) {
                $rects[] = $r;
            }
        }
        return array_values($rects);
    }

    /**
     * Mẫu xếp nhiều tấm cùng khổ nhất trên một vùng (quy hoạch động trên các "vị trí cắt chuẩn":
     * tổ hợp i·a + j·b). Kết quả được nhớ lại cho lần gọi sau.
     * @return array{n:int, place:list<array{0:int,1:int,2:bool}>}
     */
    private static function pattern(int $a, int $b, int $W, int $H): array
    {
        $key = "$a,$b,$W,$H";
        if (isset(self::$patternCache[$key])) {
            return self::$patternCache[$key];
        }
        self::$pa = $a;
        self::$pb = $b;
        self::$memo = [];
        self::$choice = [];
        self::$normW = self::normals($a, $b, $W);
        self::$normH = self::normals($a, $b, $H);
        $n = self::dp($W, $H);
        $place = [];
        if ($n > 0) {
            self::build($W, $H, 0, 0, $place);
        }
        return self::$patternCache[$key] = ['n' => $n, 'place' => $place];
    }

    /** @return list<int> */
    private static function normals(int $a, int $b, int $max): array
    {
        $out = [];
        for ($i = 0; $i * $a <= $max; $i++) {
            for ($j = 0; $i * $a + $j * $b <= $max; $j++) {
                $v = $i * $a + $j * $b;
                if ($v > 0) {
                    $out[$v] = $v;
                }
            }
        }
        sort($out);
        return $out;
    }

    private static function dp(int $w, int $h): int
    {
        $key = $w . ',' . $h;
        if (isset(self::$memo[$key])) {
            return self::$memo[$key];
        }
        $a = self::$pa;
        $b = self::$pb;
        $best = 0;
        $choice = ['g', false];
        foreach ([[$a, $b, false], [$b, $a, true]] as [$p, $q, $rot]) {
            if ($p <= $w && $q <= $h) {
                $n = intdiv($w, $p) * intdiv($h, $q);
                if ($n > $best) {
                    $best = $n;
                    $choice = ['g', $rot];
                }
            }
        }
        $mind = min($a, $b);
        $ub = intdiv($w * $h, $a * $b);
        if ($best > 0 && $best < $ub) {
            foreach (self::$normW as $x) {
                if ($x >= $w || $best >= $ub) {
                    break;
                }
                if ($w - $x < $mind) {
                    continue;
                }
                $v = self::dp($x, $h) + self::dp($w - $x, $h);
                if ($v > $best) {
                    $best = $v;
                    $choice = ['v', $x];
                }
            }
            foreach (self::$normH as $y) {
                if ($y >= $h || $best >= $ub) {
                    break;
                }
                if ($h - $y < $mind) {
                    continue;
                }
                $v = self::dp($w, $y) + self::dp($w, $h - $y);
                if ($v > $best) {
                    $best = $v;
                    $choice = ['h', $y];
                }
            }
        }
        self::$choice[$key] = $choice;
        return self::$memo[$key] = $best;
    }

    /** @param list<array{0:int,1:int,2:bool}> $out */
    private static function build(int $w, int $h, int $ox, int $oy, array &$out): void
    {
        $key = $w . ',' . $h;
        if (!isset(self::$memo[$key]) || self::$memo[$key] === 0) {
            return;
        }
        [$kind, $v] = self::$choice[$key];
        if ($kind === 'g') {
            $rot = (bool) $v;
            $p = $rot ? self::$pb : self::$pa;
            $q = $rot ? self::$pa : self::$pb;
            for ($j = 0; $j < intdiv($h, $q); $j++) {
                for ($i = 0; $i < intdiv($w, $p); $i++) {
                    $out[] = [$ox + $i * $p, $oy + $j * $q, $rot];
                }
            }
        } elseif ($kind === 'v') {
            self::build((int) $v, $h, $ox, $oy, $out);
            self::build($w - (int) $v, $h, $ox + (int) $v, $oy, $out);
        } else {
            self::build($w, (int) $v, $ox, $oy, $out);
            self::build($w, $h - (int) $v, $ox, $oy + (int) $v, $out);
        }
    }
}
