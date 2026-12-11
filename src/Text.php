<?php
declare(strict_types=1);

namespace App;

/** Tiện ích chữ. */
final class Text
{
    /** Bỏ dấu tiếng Việt (dùng cho mã nội bộ, tên tệp). Không cần extension intl. */
    public static function ascii(string $s): string
    {
        static $map = null;
        if ($map === null) {
            $groups = [
                'a' => 'àáạảãâầấậẩẫăằắặẳẵ', 'e' => 'èéẹẻẽêềếệểễ', 'i' => 'ìíịỉĩ', 'o' => 'òóọỏõôồốộổỗơờớợởỡ',
                'u' => 'ùúụủũưừứựửữ', 'y' => 'ỳýỵỷỹ', 'd' => 'đ',
            ];
            $map = [];
            foreach ($groups as $to => $chars) {
                foreach (mb_str_split($chars) as $c) {
                    $map[$c] = $to;
                    $map[mb_strtoupper($c)] = strtoupper($to);
                }
            }
        }
        return strtr($s, $map);
    }
}
