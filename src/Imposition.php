<?php
declare(strict_types=1);

namespace App;

/**
 * Ghép nhiều tấm ảnh lên tờ A4 theo kiểu cắt thẳng được bằng bàn cắt (guillotine). Hàm thuần, không đọc CSDL.
 *
 * Vùng xếp ảnh = tờ trừ lề không in được mỗi cạnh, trừ dải nhãn ở mép dưới.
 * Giữa hai tấm có khe cắt `gap` mm (phần tràn của tấm in tràn lấn vào khe này).
 * Mọi kích thước được đổi sang đơn vị 0,1 mm (số nguyên) để không sai số làm tròn.
 *
 * Thuật toán cho mỗi tờ: đặt một "khối" lưới các tấm cùng khổ, cùng hướng vào góc trên-trái của vùng trống,
 * rồi chia phần còn lại thành hai dải bằng một đường cắt suốt (2 cách chia), xếp tiếp đệ quy trên từng dải.
 * Thử mọi khổ, cả hai hướng, nhiều kích thước khối; chọn cách xếp được nhiều diện tích nhất, hoà thì ít khối hơn
 * (ít đường cắt hơn). Lặp tờ này sang tờ khác tới khi hết tấm. Cuối cùng so với cách xếp lưới đơn giản
 * và lấy cách tốn ít tờ hơn.
 */
final class Imposition
{
    public const DEFAULTS = [
        'sheet_w' => 210.0, 'sheet_h' => 297.0, 'margin' => 3.0, 'label' => 5.0, 'gap' => 2.0, 'bleed' => 1.0,
    ];

    /** Giới hạn số lần thử cho một tờ, để đơn rất nhiều khổ khác nhau vẫn tính nhanh. */
    private const BUDGET = 40000;

    /** @var array<string, array{0:int,1:int,2:list<array>}> */
    private array $memo = [];
    private int $calls = 0;
    /** @var array<string, array{w:int,h:int}> */
    private array $types = [];
    private int $gap;

    /** @param array<string,float> $params */
    private function __construct(private array $params)
    {
        $this->gap = self::u($params['gap']);
    }

    /** @param array<string,float|int|string> $params */
    public static function params(array $params = []): array
    {
        $p = self::DEFAULTS;
        foreach ($params as $k => $v) {
            if (isset($p[$k]) && is_numeric($v)) {
                $p[$k] = max(0.0, (float) $v);
            }
        }
        return $p;
    }

    /** @return array{0:float,1:float} rộng × cao vùng xếp ảnh (mm) */
    public static function area(array $params = []): array
    {
        $p = self::params($params);
        return [$p['sheet_w'] - 2 * $p['margin'], $p['sheet_h'] - 2 * $p['margin'] - $p['label']];
    }

    /** Tấm không vừa vùng xếp ảnh theo hướng nào (vd A4 nguyên tờ): in một tấm mỗi tờ, không lề. */
    public static function isOversize(float $w, float $h, array $params = []): bool
    {
        [$aw, $ah] = self::area($params);
        $a = self::u($aw);
        $b = self::u($ah);
        $x = self::u($w);
        $y = self::u($h);
        return !(($x <= $a && $y <= $b) || ($y <= $a && $x <= $b));
    }

    /** Số tấm tối đa cùng khổ trên một tờ. */
    public static function capacity(float $w, float $h, array $params = []): int
    {
        if (self::isOversize($w, $h, $params)) {
            return 1;
        }
        $sheets = self::pack([['key' => 'x', 'w' => $w, 'h' => $h, 'qty' => 500]], $params);
        return count($sheets[0]['items']);
    }

    /**
     * Xếp các tấm (cùng một chất liệu) lên các tờ.
     * @param list<array{key:string,w:float|int,h:float|int,qty:int}> $pieces
     * @return list<array{oversize:bool, items:list<array{key:string,x:float,y:float,w:float,h:float,rot:bool}>}>
     *         toạ độ (mm) tính từ góc trên-trái vùng xếp ảnh; rot = tấm được xoay 90°
     */
    public static function pack(array $pieces, array $params = []): array
    {
        $p = self::params($params);
        [$aw, $ah] = self::area($p);
        $sheets = [];
        $normal = [];
        foreach ($pieces as $pc) {
            $qty = (int) $pc['qty'];
            if ($qty <= 0) {
                continue;
            }
            $w = (float) $pc['w'];
            $h = (float) $pc['h'];
            if ($w <= 0 || $h <= 0 || max($w, $h) > max($p['sheet_w'], $p['sheet_h']) || min($w, $h) > min($p['sheet_w'], $p['sheet_h'])) {
                throw new \InvalidArgumentException('piece too large: ' . $pc['key']);
            }
            if (self::isOversize($w, $h, $p)) {
                $rot = $w > $h; // tờ A4 dọc: tấm ngang được xoay
                for ($i = 0; $i < $qty; $i++) {
                    $sheets[] = ['oversize' => true, 'items' => [['key' => (string) $pc['key'], 'x' => 0.0, 'y' => 0.0, 'w' => $w, 'h' => $h, 'rot' => $rot]]];
                }
                continue;
            }
            $k = (string) $pc['key'];
            if (isset($normal[$k])) {
                $normal[$k]['qty'] += $qty;
            } else {
                $normal[$k] = ['w' => $w, 'h' => $h, 'qty' => $qty];
            }
        }
        if (!$normal) {
            return $sheets;
        }
        $smart = (new self($p))->run($normal, self::u($aw), self::u($ah));
        $simple = self::grid($normal, $p);
        return array_merge($sheets, count($simple) < count($smart) ? $simple : $smart);
    }

    /** @param list<array{key:string,w:float|int,h:float|int,qty:int}> $pieces */
    public static function sheetCount(array $pieces, array $params = []): int
    {
        return count(self::pack($pieces, $params));
    }

    /**
     * Cách xếp lưới đơn giản (để so sánh): mỗi khổ in trên tờ riêng, lưới đều một hướng tốt nhất.
     * @param array<string, array{w:float,h:float,qty:int}> $normal
     */
    public static function grid(array $normal, array $params = []): array
    {
        $p = self::params($params);
        [$aw, $ah] = self::area($p);
        $g = $p['gap'];
        $out = [];
        foreach ($normal as $key => $t) {
            $best = null;
            foreach ([[$t['w'], $t['h'], false], [$t['h'], $t['w'], true]] as [$w, $h, $rot]) {
                $c = (int) floor(self::u($aw + $g) / self::u($w + $g));
                $r = (int) floor(self::u($ah + $g) / self::u($h + $g));
                if ($c * $r > 0 && ($best === null || $c * $r > $best[0] * $best[1])) {
                    $best = [$c, $r, $w, $h, $rot];
                }
            }
            if ($best === null) {
                continue;
            }
            [$c, $r, $w, $h, $rot] = $best;
            $left = $t['qty'];
            while ($left > 0) {
                $items = [];
                for ($i = 0; $i < $c * $r && $left > 0; $i++, $left--) {
                    $items[] = ['key' => (string) $key, 'x' => ($i % $c) * ($w + $g), 'y' => intdiv($i, $c) * ($h + $g), 'w' => $w, 'h' => $h, 'rot' => $rot];
                }
                $out[] = ['oversize' => false, 'items' => $items];
            }
        }
        return $out;
    }

    /** Số đường cắt thẳng cần cho một tờ (mỗi mép tấm là một đường; mép trùng nhau chỉ tính một lần). */
    public static function cutCount(array $sheet): int
    {
        $xs = [];
        $ys = [];
        foreach ($sheet['items'] as $it) {
            $xs[self::u($it['x'])] = true;
            $xs[self::u($it['x'] + $it['w'])] = true;
            $ys[self::u($it['y'])] = true;
            $ys[self::u($it['y'] + $it['h'])] = true;
        }
        return count($xs) + count($ys);
    }

    // ---------------------------------------------------------------- bên trong

    private static function u(float $mm): int
    {
        return (int) round($mm * 10);
    }

    /**
     * @param array<string, array{w:float,h:float,qty:int}> $normal
     * @return list<array{oversize:bool, items:list<array>}>
     */
    private function run(array $normal, int $W, int $H): array
    {
        // Khổ lớn trước: khi hoà điểm, khối khổ lớn được đặt trước
        uasort($normal, fn ($a, $b) => $b['w'] * $b['h'] <=> $a['w'] * $a['h']);
        $counts = [];
        foreach ($normal as $k => $t) {
            $this->types[$k] = ['w' => self::u($t['w']), 'h' => self::u($t['h'])];
            $counts[$k] = $t['qty'];
        }
        $sheets = [];
        while (array_sum($counts) > 0) {
            $this->calls = 0;
            [, , $placed] = $this->fill($W, $H, $counts);
            if (!$placed) {
                throw new \LogicException('imposition made no progress');
            }
            $items = [];
            foreach ($placed as $pl) {
                $counts[$pl['key']]--;
                $items[] = ['key' => $pl['key'], 'x' => $pl['x'] / 10, 'y' => $pl['y'] / 10, 'w' => $pl['w'] / 10, 'h' => $pl['h'] / 10, 'rot' => $pl['rot']];
            }
            $sheets[] = ['oversize' => false, 'items' => $items];
        }
        return $sheets;
    }

    /**
     * Xếp tốt nhất vào ô W×H (0,1 mm) với số tấm còn lại $counts.
     * @param array<string,int> $counts
     * @return array{0:int,1:int,2:list<array{key:string,x:int,y:int,w:int,h:int,rot:bool}>} [diện tích, số khối, vị trí]
     */
    private function fill(int $W, int $H, array $counts): array
    {
        if ($W <= 0 || $H <= 0) {
            return [0, 0, []];
        }
        $g = $this->gap;
        // Giới hạn số đếm theo sức chứa của ô để các tờ giống nhau dùng lại kết quả đã tính
        $key = $W . 'x' . $H;
        $fits = false;
        foreach ($counts as $k => $n) {
            if ($n <= 0) {
                continue;
            }
            $t = $this->types[$k];
            if (!$this->fitsAny($t, $W, $H)) {
                continue;
            }
            // Cận trên theo diện tích: mỗi tấm chiếm (w+khe)×(h+khe) trong ô mở rộng thêm một khe
            $cap = intdiv(($W + $g) * ($H + $g), ($t['w'] + $g) * ($t['h'] + $g));
            $fits = true;
            $key .= '|' . $k . ':' . min($n, $cap);
        }
        if (!$fits) {
            return [0, 0, []];
        }
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }
        $this->calls++;
        $exhausted = $this->calls > self::BUDGET;

        $best = [0, 0, []];
        foreach ($counts as $k => $n) {
            if ($n <= 0) {
                continue;
            }
            $t = $this->types[$k];
            $orients = $t['w'] === $t['h'] ? [[$t['w'], $t['h'], false]] : [[$t['w'], $t['h'], false], [$t['h'], $t['w'], true]];
            foreach ($orients as [$w, $h, $rot]) {
                $maxC = intdiv($W + $g, $w + $g);
                $maxR = intdiv($H + $g, $h + $g);
                if ($maxC < 1 || $maxR < 1) {
                    continue;
                }
                foreach ($this->blocks($maxC, $maxR, $n, $exhausted) as [$c, $r]) {
                    $placed = min($n, $c * $r);
                    $bw = $c * ($w + $g) - $g;
                    $bh = intdiv($placed + $c - 1, $c) * ($h + $g) - $g;
                    $rest = $counts;
                    $rest[$k] -= $placed;
                    $blockItems = [];
                    for ($i = 0; $i < $placed; $i++) {
                        $blockItems[] = ['key' => (string) $k, 'x' => ($i % $c) * ($w + $g), 'y' => intdiv($i, $c) * ($h + $g), 'w' => $w, 'h' => $h, 'rot' => $rot];
                    }
                    $area0 = $placed * $w * $h;
                    // Hai cách cắt phần còn lại: cắt dọc suốt trước, hoặc cắt ngang suốt trước
                    $splits = [
                        [[$bw + $g, 0, $W - $bw - $g, $H], [0, $bh + $g, $bw, $H - $bh - $g]],
                        [[0, $bh + $g, $W, $H - $bh - $g], [$bw + $g, 0, $W - $bw - $g, $bh]],
                    ];
                    foreach ($splits as $split) {
                        $area = $area0;
                        $nBlocks = 1;
                        $items = $blockItems;
                        $left = $rest;
                        foreach ($split as [$ox, $oy, $sw, $sh]) {
                            if ($sw <= 0 || $sh <= 0 || array_sum($left) === 0) {
                                continue;
                            }
                            [$a2, $b2, $it2] = $this->fill($sw, $sh, $left);
                            $area += $a2;
                            $nBlocks += $b2;
                            foreach ($it2 as $it) {
                                $left[$it['key']]--;
                                $it['x'] += $ox;
                                $it['y'] += $oy;
                                $items[] = $it;
                            }
                        }
                        if ($area > $best[0] || ($area === $best[0] && $nBlocks < $best[1])) {
                            $best = [$area, $nBlocks, $items];
                        }
                    }
                }
            }
        }
        return $this->memo[$key] = $best;
    }

    /** @param array{w:int,h:int} $t */
    private function fitsAny(array $t, int $W, int $H): bool
    {
        return ($t['w'] <= $W && $t['h'] <= $H) || ($t['h'] <= $W && $t['w'] <= $H);
    }

    /**
     * Các kích thước khối (cột × hàng) cần thử: khối đủ rộng với số hàng 1..max và khối đủ cao với số cột 1..max.
     * @return list<array{0:int,1:int}>
     */
    private function blocks(int $maxC, int $maxR, int $n, bool $exhausted): array
    {
        $out = [];
        $seen = [];
        $add = function (int $c, int $r) use (&$out, &$seen, $n): void {
            // Bỏ khối có hàng trống hoàn toàn (không đủ tấm để lấp)
            if ($c < 1 || $r < 1 || ($r - 1) * $c >= $n) {
                return;
            }
            $k = $c . ',' . $r;
            if (!isset($seen[$k])) {
                $seen[$k] = true;
                $out[] = [$c, $r];
            }
        };
        $add($maxC, $maxR);
        $add($maxC, min($maxR, intdiv($n + $maxC - 1, $maxC)));
        $add(min($maxC, intdiv($n + $maxR - 1, $maxR)), $maxR);
        if (!$exhausted) {
            for ($r = $maxR - 1; $r >= 1; $r--) {
                $add($maxC, $r);
            }
            for ($c = $maxC - 1; $c >= 1; $c--) {
                $add($c, $maxR);
            }
        }
        return $out;
    }
}
