<?php
declare(strict_types=1);

namespace App;

/**
 * Bố cục một tờ A4 để in (SPEC 8.1, 8.4). Hàm thuần, không đọc CSDL, không vẽ.
 *
 * Toạ độ mm tính từ góc trên trái TỜ (x sang phải, y xuống dưới). Một tờ:
 *   ['full' => bool, 'items' => [['key', 'x', 'y', 'w', 'h', 'rot', 'bleed' => bool]], 'spec' => thông số]
 * - 'w','h' là kích thước tấm khi đã đặt lên tờ (đã xoay nếu rot); đây là KHUNG CẮT.
 * - 'bleed' = true: tấm in tràn, ảnh lấn ra ngoài khung cắt một đoạn bằng phần tràn (không quá nửa khe cắt,
 *   không lấn xuống dải nhãn) để lệch dao không lộ viền trắng.
 * - Vạch cắt: đoạn ngắn ở mép vùng in, thẳng hàng với mọi đường cắt, chỉ vẽ ở chỗ trống (không đè lên ảnh).
 *   Đường cắt dọc luôn có vạch ở dải nhãn; đường cắt ngang có vạch khi mép trái hoặc phải còn chỗ (xem docs/IMPOSITION.md).
 */
final class SheetLayout
{
    /** Độ dài tối đa / tối thiểu của vạch cắt, khoảng hở tới ảnh (mm). */
    public const MARK_MAX = 4.0;
    public const MARK_MIN = 1.0;
    public const MARK_CLEAR = 0.5;
    /** Dịch cả khối tấm vào trong tối đa chừng này (mm) để vạch cắt có chỗ. */
    public const MAX_SHIFT = 5.0;
    /** Cỡ chữ dải nhãn (pt) và vị trí đường chân chữ tính từ mép dưới vùng in (mm). */
    public const LABEL_PT = 6.0;
    public const LABEL_BASE = 0.8;
    /** Làn vạch cắt trong dải nhãn: từ mép trên dải nhãn + LANE_TOP tới + LANE_BOTTOM. */
    public const LANE_TOP = 0.5;
    public const LANE_BOTTOM = 2.0;
    /** Dải nhãn đủ cao cho cả làn vạch cắt và dòng chữ. */
    public const LANE_MIN_LABEL = 4.0;

    private const EPS = 1e-6;

    /**
     * Chuyển kết quả Imposition::pack() (toạ độ theo vùng in) sang toạ độ tờ.
     * @param list<array> $packSheets
     * @param callable(mixed):bool $isBleed khoá tấm → có in tràn không
     * @return list<array>
     */
    public static function fromPack(array $packSheets, array $spec, callable $isBleed): array
    {
        $out = [];
        foreach ($packSheets as $s) {
            $out[] = self::sheet($s, $spec, $isBleed);
        }
        return $out;
    }

    public static function sheet(array $packSheet, array $spec, callable $isBleed): array
    {
        $spec = self::normSpec($spec);
        $items = [];
        if ($packSheet['full']) {
            $it = $packSheet['items'][0];
            [$x, $y, $w, $h] = self::fullBox((float) $it['w'], (float) $it['h'], $spec);
            $items[] = ['key' => $it['key'], 'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h, 'rot' => (bool) $it['rot'], 'bleed' => false];
            return ['full' => true, 'media' => (int) ($packSheet['media'] ?? 1), 'items' => $items, 'spec' => $spec];
        }
        [$W, $H] = Imposition::area($spec);
        $maxX = 0.0;
        $maxY = 0.0;
        foreach ($packSheet['items'] as $it) {
            $maxX = max($maxX, $it['x'] + $it['w']);
            $maxY = max($maxY, $it['y'] + $it['h']);
        }
        $dx = self::r(self::shift(max(0.0, $W - $maxX), (float) $spec['bleed']));
        $dy = self::r(min(self::MAX_SHIFT, max(0.0, $H - $maxY)));
        foreach ($packSheet['items'] as $it) {
            $items[] = [
                'key' => $it['key'],
                'x' => self::r($spec['margin'] + $dx + $it['x']), 'y' => self::r($spec['margin'] + $dy + $it['y']),
                'w' => self::r((float) $it['w']), 'h' => self::r((float) $it['h']),
                'rot' => (bool) $it['rot'], 'bleed' => $isBleed($it['key']),
            ];
        }
        return ['full' => false, 'media' => (int) ($packSheet['media'] ?? 1), 'items' => $items, 'spec' => $spec];
    }

    /**
     * Khung đặt tấm không vừa vùng in (A4 nguyên tờ). Không lề: phủ cả tờ.
     * Tắt không lề: thu nhỏ giữ tỉ lệ cho vừa tờ trừ lề, đặt giữa (lề trắng ≥ lề không in được).
     * @return array{0:float,1:float,2:float,3:float}
     */
    public static function fullBox(float $w, float $h, array $spec): array
    {
        $sw = (float) $spec['sheet_w'];
        $sh = (float) $spec['sheet_h'];
        if (!empty($spec['borderless'])) {
            return [0.0, 0.0, $sw, $sh];
        }
        $m = (float) $spec['margin'];
        $k = min(($sw - 2 * $m) / $w, ($sh - 2 * $m) / $h, 1.0);
        $bw = self::r($w * $k);
        $bh = self::r($h * $k);
        return [self::r(($sw - $bw) / 2), self::r(($sh - $bh) / 2), $bw, $bh];
    }

    /**

     * Biên vùng in (mm): [x0, y0, x1, y1 (đáy vùng đặt tấm), y2 (đáy dải nhãn)].

     * @return array{0:float,1:float,2:float,3:float,4:float}

     */
    public static function bounds(array $spec): array
    {
        $m = (float) $spec['margin'];
        $sh = (float) $spec['sheet_h'];
        return [$m, $m, (float) $spec['sheet_w'] - $m, $sh - $m - (float) $spec['label'], $sh - $m];
    }

    /**
     * Dịch ngang cả khối tấm: chia đều phần thừa (tối đa MAX_SHIFT mỗi bên) nếu mỗi bên đủ chỗ cho phần tràn + vạch cắt;
     * nếu không, dồn hết phần thừa sang trái để ít nhất mép trái có chỗ vẽ vạch cho đường cắt ngang.
     */
    public static function shift(float $leftover, float $bleed): float
    {
        if ($leftover / 2 >= $bleed + self::MARK_CLEAR + self::MARK_MIN) {
            return min(self::MAX_SHIFT, $leftover / 2);
        }
        return min(self::MAX_SHIFT, $leftover);
    }

    /**
     * Phần tràn thực tế mỗi phía của một tấm [trái, trên, phải, dưới] (mm).
     * - Không lấn xuống dải nhãn (giữ làn vạch cắt).
     * - Cạnh ngoài sát mép vùng in mà bỏ phần tràn thì vẽ được vạch cắt (còn 1,5–… mm) → bỏ phần tràn cạnh đó,
     *   vì vạch cắt đúng chỗ quan trọng hơn 1 mm dự phòng lệch dao ở một cạnh.
     * @return array{0:float,1:float,2:float,3:float}
     */
    public static function bleedOf(array $item, array $spec): array
    {
        if (empty($item['bleed'])) {
            return [0.0, 0.0, 0.0, 0.0];
        }
        $b = min((float) $spec['bleed'], (float) $spec['gap'] / 2);
        [$x0, $y0, $x1, $y1] = self::bounds($spec);
        $out = function (float $room) use ($b): float {
            $need = self::MARK_CLEAR + self::MARK_MIN - self::EPS;
            return ($room < $b + $need && $room >= $need) ? 0.0 : $b;
        };
        $bottom = max(0.0, min($b, $y1 - ($item['y'] + $item['h'])));
        return [
            $out($item['x'] - $x0), $out($item['y'] - $y0),
            $out($x1 - ($item['x'] + $item['w'])), self::r($bottom),
        ];
    }

    /**

     * Vùng ảnh in ra của tấm (khung cắt + phần tràn).

     * @return array{0:float,1:float,2:float,3:float} x0,y0,x1,y1

     */
    public static function imageRect(array $item, array $spec): array
    {
        [$l, $t, $r, $b] = self::bleedOf($item, $spec);
        return [$item['x'] - $l, $item['y'] - $t, $item['x'] + $item['w'] + $r, $item['y'] + $item['h'] + $b];
    }

    /**
     * Các đường cắt: toạ độ x của đường dọc, y của đường ngang (mép khung cắt của mọi tấm).
     * @return array{x:list<float>, y:list<float>}
     */
    public static function cutLines(array $sheet): array
    {
        $xs = [];
        $ys = [];
        foreach ($sheet['items'] as $it) {
            $xs[self::k($it['x'])] = self::r($it['x']);
            $xs[self::k($it['x'] + $it['w'])] = self::r($it['x'] + $it['w']);
            $ys[self::k($it['y'])] = self::r($it['y']);
            $ys[self::k($it['y'] + $it['h'])] = self::r($it['y'] + $it['h']);
        }
        ksort($xs);
        ksort($ys);
        return ['x' => array_values($xs), 'y' => array_values($ys)];
    }

    /**
     * Vạch cắt: list các đoạn [x1, y1, x2, y2] (mm). Tờ in không lề / thu nhỏ một tấm thì không có vạch.
     * Mỗi đoạn kèm 'line' => ['x', toạ độ] hoặc ['y', toạ độ] để test kiểm thẳng hàng.
     * @return list<array{0:float,1:float,2:float,3:float,line:array{0:string,1:float}}>
     */
    public static function marks(array $sheet): array
    {
        if ($sheet['full']) {
            return [];
        }
        $spec = $sheet['spec'];
        [$x0, $y0, $x1, $y1, $y2] = self::bounds($spec);
        $rects = array_map(fn ($it) => self::imageRect($it, $spec), $sheet['items']);
        $cuts = self::cutLines($sheet);
        $lane = (float) $spec['label'] >= self::LANE_MIN_LABEL;
        $out = [];
        foreach ($cuts['x'] as $x) {
            // mép trên: đi xuống tới ảnh gần nhất cắt qua đường này
            $stop = $y1;
            foreach ($rects as [$rx0, $ry0, $rx1]) {
                if ($x >= $rx0 - self::EPS && $x <= $rx1 + self::EPS) {
                    $stop = min($stop, $ry0);
                }
            }
            $len = min(self::MARK_MAX, $stop - self::MARK_CLEAR - $y0);
            if ($len >= self::MARK_MIN - self::EPS) {
                $out[] = [$x, $y0, $x, self::r($y0 + $len), 'line' => ['x', $x]];
            }
            // mép dưới: làn vạch cắt trong dải nhãn, hoặc chỗ trống phía trên mép dưới vùng in
            if ($lane) {
                $out[] = [$x, self::r($y1 + self::LANE_TOP), $x, self::r($y1 + self::LANE_BOTTOM), 'line' => ['x', $x]];
            } else {
                $stop = $y0;
                foreach ($rects as [$rx0, , $rx1, $ry1]) {
                    if ($x >= $rx0 - self::EPS && $x <= $rx1 + self::EPS) {
                        $stop = max($stop, $ry1);
                    }
                }
                $len = min(self::MARK_MAX, $y2 - $stop - self::MARK_CLEAR);
                if ($len >= self::MARK_MIN - self::EPS) {
                    $out[] = [$x, self::r($y2 - $len), $x, $y2, 'line' => ['x', $x]];
                }
            }
        }
        foreach ($cuts['y'] as $y) {
            $left = $x1;
            $right = $x0;
            foreach ($rects as [$rx0, $ry0, $rx1, $ry1]) {
                if ($y >= $ry0 - self::EPS && $y <= $ry1 + self::EPS) {
                    $left = min($left, $rx0);
                    $right = max($right, $rx1);
                }
            }
            $len = min(self::MARK_MAX, $left - self::MARK_CLEAR - $x0);
            if ($len >= self::MARK_MIN - self::EPS) {
                $out[] = [$x0, $y, self::r($x0 + $len), $y, 'line' => ['y', $y]];
            }
            $len = min(self::MARK_MAX, $x1 - $right - self::MARK_CLEAR);
            if ($len >= self::MARK_MIN - self::EPS) {
                $out[] = [self::r($x1 - $len), $y, $x1, $y, 'line' => ['y', $y]];
            }
        }
        return $out;
    }

    /**

     * Đường cắt không có vạch nào (để báo trong admin/IMPOSITION.md).

     * @return list<array{0:string,1:float}>

     */
    public static function unmarked(array $sheet): array
    {
        if ($sheet['full']) {
            return [];
        }
        $have = [];
        foreach (self::marks($sheet) as $m) {
            $have[$m['line'][0] . self::k($m['line'][1])] = true;
        }
        $miss = [];
        $cuts = self::cutLines($sheet);
        foreach (['x', 'y'] as $axis) {
            foreach ($cuts[$axis] as $v) {
                if (!isset($have[$axis . self::k($v)])) {
                    $miss[] = [$axis, $v];
                }
            }
        }
        return $miss;
    }

    /**

     * Vị trí chữ dải nhãn: [x, y đường chân chữ] (mm) hoặc null nếu dải nhãn quá hẹp.

     * @return array{0:float,1:float}|null

     */
    public static function labelAt(array $spec): ?array
    {
        if ((float) $spec['label'] < 2.5) {
            return null;
        }
        [$x0, , , , $y2] = self::bounds($spec);
        return [$x0, self::r($y2 - self::LABEL_BASE)];
    }

    /**
     * Nội dung dải nhãn (chữ không dấu vì chữ PDF dùng phông chuẩn Helvetica, xem DECISIONS D-024).
     * @param array{code:string, no:int, total:int, media:string, sizes:string, reprint?:bool} $m
     */
    public static function labelText(array $m): string
    {
        $parts = [$m['code'], !empty($m['reprint']) ? 'IN LAI #' . $m['no'] : 'To ' . $m['no'] . '/' . $m['total'], $m['media'], $m['sizes']];
        $s = Text::ascii(implode('  |  ', array_filter($parts, fn ($p) => $p !== '')));
        $s = (string) preg_replace('/[^\x20-\x7E]/', '', str_replace('×', 'x', $s));
        return mb_substr($s, 0, 160);
    }

    /** Chuẩn hoá thông số: phần tràn không quá nửa khe cắt. */
    public static function normSpec(array $spec): array
    {
        $spec += ['borderless' => true, 'sheet_w' => 210, 'sheet_h' => 297];
        $spec['bleed'] = min((float) $spec['bleed'], (float) $spec['gap'] / 2);
        return $spec;
    }

    private static function r(float $v): float
    {
        return round($v, 3);
    }

    private static function k(float $v): string
    {
        return number_format($v, 2, '.', '');
    }
}
