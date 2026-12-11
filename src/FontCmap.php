<?php
declare(strict_types=1);

namespace App;

/**
 * Đọc bảng "cmap" của phông TrueType / OpenType (chỉ cần PHP, không cần FreeType) để biết phông có chữ nào.
 * Dùng để báo khách TRƯỚC khi đặt rằng chú thích có ký tự phông không vẽ được (SPEC 5), thay vì in ra ô trống.
 * Hỗ trợ bảng con định dạng 12 (Unicode đầy đủ) và 4 (BMP) — đủ cho mọi phông trong resources/fonts.
 */
final class FontCmap
{
    /** @var array<string, list<array{0:int,1:int}>> */
    private static array $cache = [];

    /**
     * Các khoảng mã Unicode phông có chữ (đã gộp, tăng dần).
     * @return list<array{0:int,1:int}>
     */
    public static function ranges(string $path): array
    {
        if (isset(self::$cache[$path])) {
            return self::$cache[$path];
        }
        $data = @file_get_contents($path);
        $ranges = $data === false ? [] : self::parse($data);
        return self::$cache[$path] = $ranges;
    }

    /** Phông có chữ cho mã $cp không. */
    public static function has(string $path, int $cp): bool
    {
        $r = self::ranges($path);
        $lo = 0;
        $hi = count($r) - 1;
        while ($lo <= $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($cp < $r[$mid][0]) {
                $hi = $mid - 1;
            } elseif ($cp > $r[$mid][1]) {
                $lo = $mid + 1;
            } else {
                return true;
            }
        }
        return false;
    }

    /**
     * Phân tích tệp phông (hàm thuần trên chuỗi byte).
     * @return list<array{0:int,1:int}>
     */
    public static function parse(string $d): array
    {
        if (strlen($d) < 12) {
            return [];
        }
        $n = self::u16($d, 4);
        $cmap = null;
        for ($i = 0; $i < $n; $i++) {
            $rec = 12 + 16 * $i;
            if (substr($d, $rec, 4) === 'cmap') {
                $cmap = self::u32($d, $rec + 8);
            }
        }
        if ($cmap === null) {
            return [];
        }
        $best = null;
        $bestScore = -1;
        $count = self::u16($d, $cmap + 2);
        for ($i = 0; $i < $count; $i++) {
            $rec = $cmap + 4 + 8 * $i;
            $pid = self::u16($d, $rec);
            $eid = self::u16($d, $rec + 2);
            $off = $cmap + self::u32($d, $rec + 4);
            $fmt = self::u16($d, $off);
            $score = match (true) {
                $fmt === 12 && ($pid === 0 || ($pid === 3 && $eid === 10)) => 3,
                $fmt === 4 && ($pid === 0 || ($pid === 3 && $eid === 1)) => 2,
                default => -1,
            };
            if ($score > $bestScore) {
                $best = [$fmt, $off];
                $bestScore = $score;
            }
        }
        if ($best === null) {
            return [];
        }
        [$fmt, $off] = $best;
        $out = [];
        if ($fmt === 12) {
            $groups = self::u32($d, $off + 12);
            for ($g = 0; $g < $groups; $g++) {
                $p = $off + 16 + 12 * $g;
                if (self::u32($d, $p + 8) === 0 && self::u32($d, $p) === self::u32($d, $p + 4)) {
                    continue; // chữ trỏ về ô .notdef
                }
                $out[] = [self::u32($d, $p), self::u32($d, $p + 4)];
            }
        } else {
            $seg = self::u16($d, $off + 6) >> 1;
            $ends = $off + 14;
            $starts = $ends + 2 * $seg + 2;
            $deltas = $starts + 2 * $seg;
            $offsets = $deltas + 2 * $seg;
            for ($s = 0; $s < $seg; $s++) {
                $end = self::u16($d, $ends + 2 * $s);
                $start = self::u16($d, $starts + 2 * $s);
                $delta = self::u16($d, $deltas + 2 * $s);
                $ro = self::u16($d, $offsets + 2 * $s);
                if ($start === 0xFFFF) {
                    continue;
                }
                for ($c = $start; $c <= $end; $c++) {
                    if ($ro === 0) {
                        $gid = ($c + $delta) & 0xFFFF;
                    } else {
                        $gid = self::u16($d, $offsets + 2 * $s + $ro + 2 * ($c - $start));
                        $gid = $gid === 0 ? 0 : (($gid + $delta) & 0xFFFF);
                    }
                    if ($gid !== 0) {
                        $out[] = [$c, $c];
                    }
                }
            }
        }
        usort($out, fn ($a, $b) => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($out as [$a, $b]) {
            $k = count($merged) - 1;
            if ($k >= 0 && $a <= $merged[$k][1] + 1) {
                $merged[$k][1] = max($merged[$k][1], $b);
            } else {
                $merged[] = [$a, $b];
            }
        }
        return $merged;
    }

    private static function u16(string $d, int $o): int
    {
        $v = unpack('n', $d, $o);
        return $v === false ? 0 : (int) $v[1];
    }

    private static function u32(string $d, int $o): int
    {
        $v = unpack('N', $d, $o);
        return $v === false ? 0 : (int) $v[1];
    }
}
