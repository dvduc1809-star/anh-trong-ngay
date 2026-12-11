<?php
declare(strict_types=1);

namespace App;

/**
 * Trang canh chỉnh máy in (SPEC 8.4).
 *
 * Trang A4 có thước ngang A và thước dọc B dài đúng 100 mm, dấu chữ thập ở 4 góc (tâm cách mép tờ 15 mm).
 * Chủ tiệm in ở chế độ thường, tỉ lệ 100%, rồi đo:
 *   A, B = chiều dài thực của hai thước;  C, D = khoảng cách từ mép trái / mép trên tờ tới tâm chữ thập trên-trái.
 *
 * Mô hình máy in (mỗi trục): vị trí in thực = k·p + c, với p là vị trí trên file (mm, tính từ góc trên trái tờ).
 *   k = A/100;  c = C − k·15.
 * Để in đúng chỗ, agent vẽ mỗi điểm p tại p' sao cho k·p' + c = p  ⇒  p' = p·scale + offset,
 *   scale = 1/k = 100/A,  offset = −c/k.
 */
final class Calibration
{
    public const RULER = 100.0;
    public const CROSS = 15.0;
    /** Tâm 4 dấu chữ thập (mm). */
    public const CROSSES = [[15.0, 15.0], [195.0, 15.0], [15.0, 282.0], [195.0, 282.0]];
    /** Thước ngang A: y, x bắt đầu; thước dọc B: x, y bắt đầu. */
    public const RULER_A = [48.0, 55.0];
    public const RULER_B = [24.0, 75.0];
    /** Giới hạn số đo hợp lệ (mm): ngoài khoảng này gần như chắc chắn đo nhầm hoặc in sai tỉ lệ. */
    public const RANGE_AB = [95.0, 105.0];
    public const RANGE_CD = [8.0, 22.0];

    /**
     * Chuẩn hoá số đo nhập từ form ("100,5" hoặc "100.5").
     * @return array{0:array{a:float,b:float,c:float,d:float},1:array<string,string>}
     */
    public static function parse(array $in): array
    {
        $m = [];
        $err = [];
        foreach (['a' => self::RANGE_AB, 'b' => self::RANGE_AB, 'c' => self::RANGE_CD, 'd' => self::RANGE_CD] as $k => [$min, $max]) {
            $v = str_replace(',', '.', trim((string) ($in[$k] ?? '')));
            if (!is_numeric($v) || (float) $v < $min || (float) $v > $max) {
                $err[$k] = sprintf('Nhập số từ %s đến %s mm. Số đo ngoài khoảng này thường do in sai tỉ lệ (không để 100%%) hoặc đo nhầm.', Printers::mm($min), Printers::mm($max));
                continue;
            }
            $m[$k] = round((float) $v, 2);
        }
        /** @var array{a:float,b:float,c:float,d:float} $m */
        return [$m, $err];
    }

    /**
     * Hệ số agent áp dụng khi in.
     * @param array{a:float,b:float,c:float,d:float} $m
     * @return array{scale_x:float, scale_y:float, offset_x:float, offset_y:float}
     */
    public static function compute(array $m): array
    {
        $kx = $m['a'] / self::RULER;
        $ky = $m['b'] / self::RULER;
        $cx = $m['c'] - $kx * self::CROSS;
        $cy = $m['d'] - $ky * self::CROSS;
        return ['scale_x' => 1 / $kx, 'scale_y' => 1 / $ky, 'offset_x' => -$cx / $kx, 'offset_y' => -$cy / $ky];
    }

    /**
     * Đổi vị trí trên file sang vị trí agent phải vẽ (áp hệ số canh chỉnh). Hàm này để test và để agent (Python) làm theo.
     * @return array{0:float,1:float}
     */
    public static function apply(array $printer, float $x, float $y): array
    {
        return [$x * (float) $printer['scale_x'] + (float) $printer['offset_x'], $y * (float) $printer['scale_y'] + (float) $printer['offset_y']];
    }

    /** Mô tả dễ hiểu cho chủ tiệm. */
    public static function describe(array $printer): string
    {
        if ($printer['calibrated_at'] === null) {
            return 'Chưa canh chỉnh.';
        }
        $sx = (1 / (float) $printer['scale_x'] - 1) * 100;
        $sy = (1 / (float) $printer['scale_y'] - 1) * 100;
        $part = function (float $pct, string $axis): string {
            if (abs($pct) < 0.05) {
                return "đúng tỉ lệ theo chiều $axis";
            }
            return sprintf('in %s %s%% theo chiều %s', $pct > 0 ? 'to hơn' : 'nhỏ hơn', number_format(abs($pct), 1, ',', ''), $axis);
        };
        $dx = (float) $printer['cal_c_mm'] - self::CROSS * (float) $printer['cal_a_mm'] / self::RULER;
        $dy = (float) $printer['cal_d_mm'] - self::CROSS * (float) $printer['cal_b_mm'] / self::RULER;
        $shift = function (float $v, string $pos, string $neg): string {
            return abs($v) < 0.05 ? '' : sprintf(', lệch %s %s mm', $v > 0 ? $pos : $neg, number_format(abs($v), 1, ',', ''));
        };
        return ucfirst($part($sx, 'ngang')) . $shift($dx, 'sang phải', 'sang trái') . '; ' . $part($sy, 'dọc') . $shift($dy, 'xuống dưới', 'lên trên') . '.';
    }

    /** Ghi PDF trang canh chỉnh ra $path (không áp hệ số canh chỉnh: phải in "thô" để đo). */
    public static function writePdf(string $path, string $printerName): void
    {
        $pdf = new Pdf($path, 'Canh chinh may in');
        $pdf->page(210, 297);
        foreach (self::CROSSES as [$x, $y]) {
            $pdf->line($x - 6, $y, $x + 6, $y, 0.15);
            $pdf->line($x, $y - 6, $x, $y + 6, 0.15);
            $pdf->circle($x, $y, 3, 0.15);
        }
        $pdf->text(21.5, 13.2, 'D', 7);
        $pdf->text(13.4, 24.5, 'C', 7);
        $pdf->text(105, 26, 'CANH CHINH MAY IN  -  PRINTER CALIBRATION', 11, 'C');
        $pdf->text(105, 32, Text::ascii($printerName) . '  -  ' . Clock::now()->format('d/m/Y H:i') . '  -  in 100%, che do thuong (co le)', 7, 'C');

        // Thước ngang A
        [$ay, $ax] = self::RULER_A;
        $pdf->line($ax, $ay, $ax + self::RULER, $ay, 0.15);
        for ($i = 0; $i <= 100; $i++) {
            $len = $i % 10 === 0 ? 4.0 : ($i % 5 === 0 ? 2.5 : 1.5);
            $pdf->line($ax + $i, $ay, $ax + $i, $ay - $len, $i % 10 === 0 ? 0.15 : 0.08);
            if ($i % 10 === 0) {
                $pdf->text($ax + $i, $ay - 5, (string) $i, 5.5, 'C');
            }
        }
        $pdf->text($ax - 6, $ay + 0.8, 'A', 9, 'C');
        $pdf->text($ax + 50, $ay + 4.5, 'A = 100 mm', 6.5, 'C');

        // Thước dọc B
        [$bx, $by] = self::RULER_B;
        $pdf->line($bx, $by, $bx, $by + self::RULER, 0.15);
        for ($i = 0; $i <= 100; $i++) {
            $len = $i % 10 === 0 ? 4.0 : ($i % 5 === 0 ? 2.5 : 1.5);
            $pdf->line($bx, $by + $i, $bx + $len, $by + $i, $i % 10 === 0 ? 0.15 : 0.08);
            if ($i % 10 === 0) {
                $pdf->text($bx + 5, $by + $i + 0.7, (string) $i, 5.5);
            }
        }
        $pdf->text($bx, $by - 3, 'B', 9, 'C');

        // Hướng dẫn 5 ngôn ngữ (ảnh xám dựng sẵn, xem scripts/render-calibration-text.py)
        $dir = APP_ROOT . '/resources/calibration';
        $meta = json_decode((string) file_get_contents($dir . '/instructions.meta.json'), true);
        $pdf->grayZlib('help', (int) $meta['px_w'], (int) $meta['px_h'], (string) file_get_contents($dir . '/instructions.gray.zlib'),
            42, 62, (float) $meta['mm_w'], (float) $meta['mm_h']);
        $pdf->close();
    }
}
