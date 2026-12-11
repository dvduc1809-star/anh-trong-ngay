<?php
declare(strict_types=1);

namespace App;

/**
 * SEO cho trang khách (SPEC 11): hreflang 5 ngôn ngữ, schema.org LocalBusiness lấy từ cài đặt, sitemap.xml.
 * Mỗi ngôn ngữ là cùng đường dẫn + ?lang=<mã>; x-default là đường dẫn không tham số (tự nhận ngôn ngữ).
 */
final class Seo
{
    /** Trang công khai đưa vào sitemap. */
    public const PAGES = ['/', '/dat-in', '/chinh-sach-rieng-tu'];

    public static function base(): string
    {
        $b = Config::baseUrl();
        if ($b !== '') {
            return $b;
        }
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
        $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        return ($https ? 'https://' : 'http://') . preg_replace('/[^A-Za-z0-9.:\-\[\]]/', '', $host);
    }

    public static function url(string $path, ?string $lang = null): string
    {
        return self::base() . $path . ($lang !== null ? '?lang=' . $lang : '');
    }

    /** @return array<string, string> hreflang => URL (gồm x-default). */
    public static function alternates(string $path): array
    {
        $out = [];
        foreach (I18n::LANGS as $l) {
            $out[I18n::HTML_LANG[$l]] = self::url($path, $l);
        }
        $out['x-default'] = self::url($path);
        return $out;
    }

    /** Dữ liệu có cấu trúc LocalBusiness (JSON-LD) từ cài đặt; bỏ trường để trống. */
    public static function localBusiness(array $s, string $lang): array
    {
        $d = [
            '@context' => 'https://schema.org',
            '@type' => 'LocalBusiness',
            'additionalType' => 'https://schema.org/Store',
            'name' => $s['shop_name'] ?? '',
            'description' => I18n::t('home.lede', [], $lang),
            'url' => self::url('/'),
            'image' => self::base() . '/assets/img/icon-512.png',
            'priceRange' => '₫',
            'currenciesAccepted' => 'VND',
            'paymentAccepted' => ($s['cash_enabled'] ?? '0') === '1' ? 'Bank transfer, Cash' : 'Bank transfer',
            'address' => [
                '@type' => 'PostalAddress',
                'streetAddress' => $s['shop_address'] ?? '',
                'addressLocality' => 'Nha Trang',
                'addressRegion' => 'Khánh Hòa',
                'addressCountry' => 'VN',
            ],
            'areaServed' => 'Nha Trang',
            'availableLanguage' => array_values(I18n::NAMES),
        ];
        if (($s['shop_phone'] ?? '') !== '') {
            $d['telephone'] = $s['shop_phone'];
        }
        if (($s['map_url'] ?? '') !== '') {
            $d['hasMap'] = $s['map_url'];
        }
        if (preg_match('/^\d{2}:\d{2}$/', (string) ($s['open_time'] ?? '')) && preg_match('/^\d{2}:\d{2}$/', (string) ($s['close_time'] ?? ''))) {
            $d['openingHoursSpecification'] = [[
                '@type' => 'OpeningHoursSpecification',
                'dayOfWeek' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'],
                'opens' => $s['open_time'],
                'closes' => $s['close_time'],
            ]];
        }
        if (($s['review_url'] ?? '') !== '') {
            $d['sameAs'] = [$s['review_url']];
        }
        return $d;
    }

    /** Thẻ script JSON-LD (an toàn để chèn vào HTML: chặn "</script>"). */
    public static function jsonLd(array $data): string
    {
        return '<script type="application/ld+json">'
            . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)
            . '</script>';
    }

    public static function sitemap(): string
    {
        $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";
        foreach (self::PAGES as $p) {
            foreach (I18n::LANGS as $l) {
                $x .= '  <url><loc>' . htmlspecialchars(self::url($p, $l), ENT_XML1) . '</loc>';
                foreach (self::alternates($p) as $hl => $u) {
                    $x .= '<xhtml:link rel="alternate" hreflang="' . $hl . '" href="' . htmlspecialchars($u, ENT_XML1) . '"/>';
                }
                $x .= "</url>\n";
            }
        }
        return $x . "</urlset>\n";
    }

    public static function robots(): string
    {
        return "User-agent: *\nDisallow: /admin\nDisallow: /api/\nDisallow: /don/\nAllow: /\n\nSitemap: " . self::base() . "/sitemap.xml\n";
    }
}
