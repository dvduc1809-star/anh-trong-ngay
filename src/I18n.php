<?php
declare(strict_types=1);

namespace App;

final class I18n
{
    /** Ngôn ngữ đang bật trên giao diện (giai đoạn 5 thêm zh, ru, ko). */
    public const LANGS = ['vi', 'en'];
    /** Mọi ngôn ngữ dữ liệu danh mục có tên (tên khổ, loại sản phẩm, tuỳ chọn thêm). */
    public const ALL_LANGS = ['vi', 'en', 'zh', 'ru', 'ko'];
    private static string $lang = 'vi';
    private static array $dict = [];

    public static function detect(): string
    {
        $q = $_GET['lang'] ?? null;
        if (is_string($q) && in_array($q, self::LANGS, true)) {
            setcookie('lang', $q, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax']);
            return self::use($q);
        }
        $c = $_COOKIE['lang'] ?? null;
        if (is_string($c) && in_array($c, self::LANGS, true)) {
            return self::use($c);
        }
        $al = strtolower((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
        return self::use($al === '' || str_starts_with($al, 'vi') ? 'vi' : 'en');
    }

    public static function use(string $lang): string
    {
        self::$lang = in_array($lang, self::LANGS, true) ? $lang : 'vi';
        return self::$lang;
    }

    public static function lang(): string
    {
        return self::$lang;
    }

    public static function dict(string $lang): array
    {
        if (!isset(self::$dict[$lang])) {
            self::$dict[$lang] = require __DIR__ . '/lang/' . $lang . '.php';
        }
        return self::$dict[$lang];
    }

    public static function t(string $key, array $vars = []): string
    {
        $s = self::dict(self::$lang)[$key] ?? self::dict('vi')[$key] ?? $key;
        foreach ($vars as $k => $v) {
            $s = str_replace('{' . $k . '}', (string) $v, $s);
        }
        return $s;
    }

    /** Các khoá có tiền tố "js." được gửi cho JavaScript. */
    public static function jsDict(): array
    {
        $out = [];
        foreach (self::dict(self::$lang) as $k => $v) {
            if (str_starts_with($k, 'js.')) {
                $out[substr($k, 3)] = $v;
            }
        }
        return $out;
    }
}
