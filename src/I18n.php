<?php
declare(strict_types=1);

namespace App;

/**
 * Ngôn ngữ giao diện khách (SPEC 11): vi (mặc định), en, zh (giản thể), ru, ko.
 * Chọn theo thứ tự: ?lang= (ghi cookie 1 năm) → cookie "lang" → Accept-Language (theo trọng số q) → vi.
 * Định dạng tiền luôn kiểu Việt Nam "1.500.000 ₫"; ngày giờ theo mẫu trong từ điển (khoá js.fmt_*), múi giờ Asia/Ho_Chi_Minh.
 */
final class I18n
{
    public const LANGS = ['vi', 'en', 'zh', 'ru', 'ko'];
    /** Tên ngôn ngữ viết bằng chính ngôn ngữ đó (nút đổi ngôn ngữ). */
    public const NAMES = ['vi' => 'Tiếng Việt', 'en' => 'English', 'zh' => '简体中文', 'ru' => 'Русский', 'ko' => '한국어'];
    /** Mã ngắn hiện trên nút. */
    public const SHORT = ['vi' => 'VI', 'en' => 'EN', 'zh' => '中文', 'ru' => 'RU', 'ko' => 'KO'];
    /** Thuộc tính lang của thẻ html / hreflang. */
    public const HTML_LANG = ['vi' => 'vi', 'en' => 'en', 'zh' => 'zh-Hans', 'ru' => 'ru', 'ko' => 'ko'];
    /** og:locale. */
    public const LOCALE = ['vi' => 'vi_VN', 'en' => 'en_US', 'zh' => 'zh_CN', 'ru' => 'ru_RU', 'ko' => 'ko_KR'];

    private static string $lang = 'vi';
    /** @var array<string, array<string, string>> */
    private static array $dict = [];

    public static function detect(): string
    {
        if (!headers_sent()) {
            header('Vary: Accept-Language, Cookie', false); // trang đổi theo ngôn ngữ: bộ nhớ đệm (Cloudflare) không trộn ngôn ngữ
        }
        $q = $_GET['lang'] ?? null;
        if (is_string($q) && in_array($q, self::LANGS, true)) {
            if (!headers_sent()) {
                setcookie('lang', $q, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax']);
            }
            $_COOKIE['lang'] = $q;
            return self::use($q);
        }
        $c = $_COOKIE['lang'] ?? null;
        if (is_string($c) && in_array($c, self::LANGS, true)) {
            return self::use($c);
        }
        return self::use(self::fromAcceptLanguage((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')));
    }

    /**
     * Chọn ngôn ngữ từ tiêu đề Accept-Language (hàm thuần): lấy mục có trọng số q cao nhất mà web hỗ trợ
     * (so phần đầu: "zh-TW" → zh, "ko-KR" → ko). Rỗng → vi. Có tiêu đề nhưng không ngôn ngữ nào hỗ trợ → en (khách nước ngoài).
     */
    public static function fromAcceptLanguage(string $header): string
    {
        $header = trim($header);
        if ($header === '') {
            return 'vi';
        }
        $best = null;
        $bestQ = -1.0;
        foreach (explode(',', $header) as $i => $part) {
            $bits = explode(';', trim($part));
            $tag = strtolower(trim($bits[0]));
            $q = 1.0;
            foreach (array_slice($bits, 1) as $p) {
                if (preg_match('/^\s*q\s*=\s*([0-9.]+)\s*$/', $p, $m)) {
                    $q = (float) $m[1];
                }
            }
            $primary = explode('-', $tag)[0];
            if ($q <= 0 || !in_array($primary, self::LANGS, true)) {
                continue;
            }
            // Cùng trọng số: mục đứng trước thắng (trừ đi một lượng rất nhỏ theo vị trí)
            $score = $q - $i * 1e-6;
            if ($score > $bestQ) {
                $bestQ = $score;
                $best = $primary;
            }
        }
        return $best ?? 'en';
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

    public static function valid(?string $lang): bool
    {
        return is_string($lang) && in_array($lang, self::LANGS, true);
    }

    /** @return array<string, string> */
    public static function dict(string $lang): array
    {
        if (!isset(self::$dict[$lang])) {
            self::$dict[$lang] = require __DIR__ . '/lang/' . $lang . '.php';
        }
        return self::$dict[$lang];
    }

    public static function t(string $key, array $vars = [], ?string $lang = null): string
    {
        $s = self::dict($lang ?? self::$lang)[$key] ?? self::dict('vi')[$key] ?? $key;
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

    // ------------------------------------------------------------------ định dạng

    /** Tiền VND mọi ngôn ngữ: "1.500.000 ₫" (khoảng trắng không ngắt dòng). */
    public static function vnd(int $n): string
    {
        return ($n < 0 ? '−' : '') . number_format(abs($n), 0, ',', '.') . "\u{00A0}₫";
    }

    /** Số nguyên có dấu chấm phân cách hàng nghìn (giống tiền, để khách đối chiếu số chuyển khoản). */
    public static function num(int $n): string
    {
        return number_format($n, 0, ',', '.');
    }

    /**
     * Ngày theo mẫu trong từ điển. $pattern: 'daymonth' (thứ + ngày + tháng) | 'date' (ngày đầy đủ).
     * Biến mẫu: {wd} thứ viết tắt, {d}/{m} số không đệm, {dd}/{mm} có đệm 0, {mon} tên tháng, {y} năm.
     */
    public static function date(\DateTimeInterface $d, string $pattern = 'daymonth', ?string $lang = null): string
    {
        $lang ??= self::$lang;
        $wd = explode(',', self::t('js.fmt_wd', [], $lang));
        $mon = explode(',', self::t('js.fmt_mon', [], $lang));
        $tpl = self::t('js.fmt_' . $pattern, [], $lang);
        return strtr($tpl, [
            '{wd}' => $wd[(int) $d->format('w')] ?? '',
            '{dd}' => $d->format('d'), '{mm}' => $d->format('m'),
            '{d}' => $d->format('j'), '{m}' => $d->format('n'),
            '{mon}' => $mon[(int) $d->format('n') - 1] ?? '',
            '{y}' => $d->format('Y'),
        ]);
    }

    /** Giờ "14:30", kèm "(giờ Việt Nam)" theo ngôn ngữ cho khách nước ngoài. */
    public static function time(\DateTimeInterface $d, ?string $lang = null, bool $zone = true): string
    {
        $lang ??= self::$lang;
        $s = $d->format('H:i');
        return $zone && $lang !== 'vi' ? $s . ' (' . self::t('js.vn_time', [], $lang) . ')' : $s;
    }

    /** Ngày giờ đầy đủ: "Thứ Sáu 11/12/2026 14:30". */
    public static function dateTime(\DateTimeInterface $d, ?string $lang = null): string
    {
        return self::date($d, 'date', $lang) . ' ' . self::time($d, $lang);
    }
}
