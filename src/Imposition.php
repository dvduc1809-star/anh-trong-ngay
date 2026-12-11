<?php
declare(strict_types=1);

namespace App;

/**
 * Ghép nhiều tấm ảnh lên tờ A4 kiểu cắt thẳng bằng bàn cắt (guillotine). Hàm thuần, không đọc CSDL.
 *
 * Cách làm (xem docs/IMPOSITION.md):
 * - Vùng đặt ảnh = tờ trừ lề không in được mỗi cạnh, trừ dải nhãn ở mép dưới.
 * - Giữa hai tấm có khe cắt `gutter`. Để tính gọn, mỗi tấm và cả vùng đặt được "nở" thêm một khe:
 *   tấm (w+g)×(h+g) xếp khít nhau trong vùng (W+g)×(H+g) thì giữa các tấm thật luôn cách đúng g.
 * - Mỗi tờ được lấp bằng đệ quy: đặt một khối lưới c×r tấm cùng khổ, cùng hướng ở góc trên-trái,
 *   phần còn lại chia làm hai hình chữ nhật (thử cả hai kiểu chia) và lấp tiếp. Mọi đường cắt vì vậy
 *   chạy suốt tờ hoặc suốt một khối. Chọn cách đặt được nhiều diện tích nhất, hoà thì ít khối (ít đường cắt) hơn.
 * - Lặp lại cho tới khi hết tấm. Kết quả luôn được so với cách xếp lưới đơn giản (mỗi khổ một hướng, tờ riêng)
 *   và lấy cách tốn ít tờ hơn.
 * - Tấm không vừa vùng đặt (ví dụ A4 nguyên tờ) thì mỗi tấm một tờ, đánh dấu `full` (in không lề).
 *
 * Đơn vị bên trong: 0,1 mm (số nguyên) để tránh sai số số thực.
 */
final class Imposition
{
    public const DEFAULTS = ['sheet_w' => 210.0, 'sheet_h' => 297.0, 'margin' => 3.0, 'label' => 5.0, 'gutter' => 2.0];

    /** Số nút đệ quy tối đa cho mỗi tờ trước khi chuyển sang chọn tham lam (giữ thời gian chạy ngắn trên shared hosting). */
    private const BUDGET = 40000;

    /** @var array<string, array{0:int,1:int,2:list<array{int,int,int,int,int,int}>,3:array<int,int>}> */
    private array $memo = [];
    private int $nodes = 0;
    private int $gu;
    /** @var list<array{w:int,h:int}> khổ đã "nở" thêm khe, theo chỉ số nhóm */
    private array $types = [];

    /**
     * @param array<string,float|int|string> $spec thông số (mm): sheet_w, sheet_h, margin, label, gutter
     * @return array{w:float,h:float,x:float,y:float} vùng đặt ảnh (mm), toạ độ góc trên-trái trên tờ
     */
    public static function area(array $spec): array
    {
        $s = self::spec($spec);
        return [
            'w' => max(0.0, $s['sheet_w'] - 2 * $s['margin']),
            'h' => max(0.0, $s['sheet_h'] - 2 * $s['margin'] - $s['label']),
            'x' => $s['margin'],
            'y' => $s['margin'],
        ];
    }

    /** @return array{sheet_w:float,sheet_h:float,margin:float,label:float,gutter:float} */
    public static function spec(array $spec): array
    {
        $out = [];
        foreach (self::DEFAULTS as $k => $v) {
            $x = isset($spec[$k]) && is_numeric($spec[$k]) ? (float) $spec[$k] : $v;
            $out[$k] = max(0.0, min(1000.0, $x));
        }
        return $out;
    }

    /**
     * Ghép các nhóm tấm lên tờ.
     *
     * @param list<array{key:string,w:float|int,h:float|int,qty:int}> $groups mỗi nhóm là một khổ (mm), số tấm
     * @param array<string,float|int|string> $spec
     * @return array{
     *   sheets: list<array{full:bool, items: list<array{key:string,x:float,y:float,w:float,h:float,rotated:bool}>}>,
     *   count:int, grid:int
     * } toạ độ (mm) tính trên tờ; `rotated` = tấm được xoay 90° so với khổ khai báo (w×h)
     */
    public static function layout(array $groups, array $spec = []): array
    {
        $s = self::spec($spec);
        $area = self::area($s);
        $self = new self();
        $self->gu = self::u($s['gutter']);
        $W = self::u($area['w']) + $self->gu;
        $H = self::u($area['h']) + $self->gu;

        $keys = [];
        $counts = [];
        $full = [];
        foreach ($groups as $g) {
            $q = max(0, (int) $g['qty']);
            $w = self::u((float) $g['w']);
            $h = self::u((float) $g['h']);
            if ($q === 0 || $w <= 0 || $h <= 0) {
                continue;
            }
            $fits = ($w + $self->gu <= $W && $h + $self->gu <= $H) || ($h + $self->gu <= $W && $w + $self->gu <= $H);
            if (!$fits) {
                for ($i = 0; $i < $q; $i++) {
                    $full[] = (string) $g['key'];
                }
                continue;
            }
            $idx = array_search((string) $g['key'], $keys, true);
            if ($idx === false) {
                $keys[] = (string) $g['key'];
                $self->types[] = ['w' => $w + $self->gu, 'h' => $h + $self->gu];
                $counts[] = $q;
            } else {
                $counts[$idx] += $q;
            }
        }

        $sheets = [];
        $left = $counts;
        while (array_sum($left) > 0) {
            $self->nodes = 0;
            [, , $blocks, $used] = $self->fill($W, $H, $left);
            if (array_sum($used) === 0) {
                throw new \RuntimeException('imposition_stuck');
            }
            foreach ($used as $i => $n) {
                $left[$i] -= $n;
            }
            $sheets[] = ['full' => false, 'items' => $self->expand($blocks, $keys, $area)];
        }
        $packed = count($sheets);
        $grid = self::gridSheets($self->types, $counts, $W, $H);
        if ($grid < $packed) {
            // Không xảy ra với các khổ đã thử, nhưng vẫn giữ lời hứa "không tệ hơn xếp lưới".
            $sheets = self::gridLayout($self->types, $counts, $keys, $W, $H, $area, $self->gu);
        }
        foreach ($full as $k) {
            $sheets[] = ['full' => true, 'items' => [['key' => $k, 'x' => 0.0, 'y' => 0.0, 'w' => $s['sheet_w'], 'h' => $s['sheet_h'], 'rotated' => false]]];
        }
        return ['sheets' => $sheets, 'count' => count($sheets), 'grid' => $grid + count($full)];
    }

    /** Chỉ đếm số tờ. @param list<array{key:string,w:float|int,h:float|int,qty:int}> $groups */
    public static function sheetCount(array $groups, array $spec = []): int
    {
        return self::layout($groups, $spec)['count'];
    }

    /** Số tấm tối đa của một khổ trên một tờ. */
    public static function perSheet(float $w, float $h, array $spec = []): int
    {
        $r = self::layout([['key' => 'x', 'w' => $w, 'h' => $h, 'qty' => 1000]], $spec);
        return $r['sheets'] && !$r['sheets'][0]['full'] ? count($r['sheets'][0]['items']) : 1;
    }

    private static function u(float $mm): int
    {
        return (int) round($mm * 10);
    }

    /**
     * Lấp hình chữ nhật W×H (đã nở khe) bằng các tấm còn lại.
     * @param array<int,int> $counts
     * @return array{0:int,1:int,2:list<array{int,int,int,int,int,int}>,3:array<int,int>}
     *   [diện tích, số khối, các khối [x, y, loại, xoay, số cột, số hàng], số tấm dùng theo loại]
     */
    private function fill(int $W, int $H, array $counts): array
    {
        $capped = [];
        $any = false;
        foreach ($counts as $i => $n) {
            $t = $this->types[$i];
            $cap = 0;
            if ($n > 0 && min($t['w'], $t['h']) <= min($W, $H) && max($t['w'], $t['h']) <= max($W, $H)) {
                $cap = min($n, intdiv($W * $H, $t['w'] * $t['h']));
            }
            $capped[$i] = $cap;
            $any = $any || $cap > 0;
        }
        $none = [0, 0, [], array_fill_keys(array_keys($counts), 0)];
        if (!$any) {
            return $none;
        }
        $key = $W . 'x' . $H . ':' . implode(',', $capped);
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $this->nodes++;
        $greedy = $this->nodes > self::BUDGET;

        $options = [];
        foreach ($capped as $i => $n) {
            if ($n === 0) {
                continue;
            }
            $t = $this->types[$i];
            foreach ([0, 1] as $rot) {
                [$pw, $ph] = $rot ? [$t['h'], $t['w']] : [$t['w'], $t['h']];
                if ($rot && $pw === $ph) {
                    continue;
                }
                $C = intdiv($W, $pw);
                $R = intdiv($H, $ph);
                if ($C < 1 || $R < 1) {
                    continue;
                }
                $m = min($n, $C * $R);
                $c1 = min($C, $m);
                $shapes = [[$c1, max(1, min($R, intdiv($m, $c1)))]];
                $r2 = min($R, $m);
                $shapes[] = [max(1, min($C, intdiv($m, $r2))), $r2];
                foreach ($shapes as [$c, $r]) {
                    $options[$i . ':' . $rot . ':' . $c . ':' . $r] = [$i, $rot, $c, $r, $pw * $c, $ph * $r];
                }
            }
        }
        if ($greedy) {
            uasort($options, fn ($a, $b) => $b[4] * $b[5] <=> $a[4] * $a[5]);
            $options = array_slice($options, 0, 1, true);
        }

        $best = $none;
        foreach ($options as [$i, $rot, $c, $r, $bw, $bh]) {
            $after = $counts;
            $after[$i] -= $c * $r;
            $blockArea = $bw * $bh;
            // Hai kiểu chia phần còn lại: cắt ngang trước (dải dưới rộng hết) hoặc cắt dọc trước (dải phải cao hết)
            foreach ([[[$W - $bw, $bh], [$W, $H - $bh]], [[$W - $bw, $H], [$bw, $H - $bh]]] as $split) {
                [$rw, $rh] = $split[0];
                [$dw, $dh] = $split[1];
                $right = $this->fill($rw, $rh, $after);
                $after2 = $after;
                foreach ($right[3] as $k => $n) {
                    $after2[$k] -= $n;
                }
                $down = $this->fill($dw, $dh, $after2);
                $area = $blockArea + $right[0] + $down[0];
                $nb = 1 + $right[1] + $down[1];
                if ($area > $best[0] || ($area === $best[0] && $nb < $best[1])) {
                    $blocks = [[0, 0, $i, $rot, $c, $r]];
                    foreach ($right[2] as $b) {
                        $blocks[] = [$b[0] + $bw, $b[1], $b[2], $b[3], $b[4], $b[5]];
                    }
                    $oy = $bh;
                    foreach ($down[2] as $b) {
                        $blocks[] = [$b[0], $b[1] + $oy, $b[2], $b[3], $b[4], $b[5]];
                    }
                    $used = array_fill_keys(array_keys($counts), 0);
                    $used[$i] += $c * $r;
                    foreach ([$right[3], $down[3]] as $u) {
                        foreach ($u as $k => $n) {
                            $used[$k] += $n;
                        }
                    }
                    $best = [$area, $nb, $blocks, $used];
                }
            }
        }
        // Chỉ ghi nhớ khi số tấm còn lại không làm thay đổi kết quả (đã bị chặn bởi sức chứa)
        return $this->memo[$key] = $best;
    }

    /**
     * Đổi các khối thành toạ độ từng tấm (mm, trên tờ).
     * @param list<array{int,int,int,int,int,int}> $blocks
     * @param list<string> $keys
     * @param array{w:float,h:float,x:float,y:float} $area
     * @return list<array{key:string,x:float,y:float,w:float,h:float,rotated:bool}>
     */
    private function expand(array $blocks, array $keys, array $area): array
    {
        $out = [];
        foreach ($blocks as [$x, $y, $i, $rot, $c, $r]) {
            $t = $this->types[$i];
            [$pw, $ph] = $rot ? [$t['h'], $t['w']] : [$t['w'], $t['h']];
            for ($row = 0; $row < $r; $row++) {
                for ($col = 0; $col < $c; $col++) {
                    $out[] = [
                        'key' => $keys[$i],
                        'x' => (float) ($area['x'] + ($x + $col * $pw) / 10),
                        'y' => (float) ($area['y'] + ($y + $row * $ph) / 10),
                        'w' => (float) (($pw - $this->gu) / 10),
                        'h' => (float) (($ph - $this->gu) / 10),
                        'rotated' => (bool) $rot,
                    ];
                }
            }
        }
        usort($out, fn ($a, $b) => [$a['y'], $a['x']] <=> [$b['y'], $b['x']]);
        return $out;
    }

    /** Số tờ nếu xếp lưới đơn giản: mỗi khổ một hướng tốt nhất, mỗi khổ dùng tờ riêng. */
    private static function gridSheets(array $types, array $counts, int $W, int $H): int
    {
        $n = 0;
        foreach ($counts as $i => $q) {
            $n += (int) ceil($q / self::gridPer($types[$i], $W, $H)[0]);
        }
        return $n;
    }

    /** @param array{w:int,h:int} $t  @return array{0:int,1:int,2:int,3:int} [số tấm, xoay, số cột, số hàng] */
    private static function gridPer(array $t, int $W, int $H): array
    {
        $a = [intdiv($W, $t['w']) * intdiv($H, $t['h']), 0, intdiv($W, $t['w']), intdiv($H, $t['h'])];
        $b = [intdiv($W, $t['h']) * intdiv($H, $t['w']), 1, intdiv($W, $t['h']), intdiv($H, $t['w'])];
        return $b[0] > $a[0] ? $b : $a;
    }

    /** @return list<array{full:bool, items: list<array{key:string,x:float,y:float,w:float,h:float,rotated:bool}>}> */
    private static function gridLayout(array $types, array $counts, array $keys, int $W, int $H, array $area, int $gu): array
    {
        $sheets = [];
        foreach ($counts as $i => $q) {
            [$per, $rot, $C] = self::gridPer($types[$i], $W, $H);
            [$pw, $ph] = $rot ? [$types[$i]['h'], $types[$i]['w']] : [$types[$i]['w'], $types[$i]['h']];
            while ($q > 0) {
                $items = [];
                for ($k = 0; $k < min($per, $q); $k++) {
                    $items[] = [
                        'key' => $keys[$i], 'x' => (float) ($area['x'] + ($k % $C) * $pw / 10), 'y' => (float) ($area['y'] + intdiv($k, $C) * $ph / 10),
                        'w' => (float) (($pw - $gu) / 10), 'h' => (float) (($ph - $gu) / 10), 'rotated' => (bool) $rot,
                    ];
                }
                $q -= $per;
                $sheets[] = ['full' => false, 'items' => $items];
            }
        }
        return $sheets;
    }
}
