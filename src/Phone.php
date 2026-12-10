<?php
declare(strict_types=1);

namespace App;

final class Phone
{
    /** Trả về số đã chuẩn hoá, hoặc null nếu không hợp lệ. VN: 0xxxxxxxxx. Nước ngoài: +xxxxxxxx. */
    public static function normalize(string $raw): ?string
    {
        $s = preg_replace('/[\s.\-()]/', '', trim($raw)) ?? '';
        if (str_starts_with($s, '00')) {
            $s = '+' . substr($s, 2);
        }
        if (preg_match('/^\+84(\d{9})$/', $s, $m) || preg_match('/^84([35789]\d{8})$/', $s, $m)) {
            $s = '0' . $m[1];
        }
        if (preg_match('/^0[2-9]\d{8}$/', $s)) {
            return $s;
        }
        if (preg_match('/^\+[1-9]\d{6,14}$/', $s)) {
            return $s;
        }
        return null;
    }

    public static function mask(string $p): string
    {
        $len = strlen($p);
        return $len <= 6 ? $p : substr($p, 0, 4) . '•••' . substr($p, -3);
    }
}
