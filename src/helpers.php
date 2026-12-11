<?php
declare(strict_types=1);

use App\I18n;
use App\Pricing;

function h(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function t(string $key, array $vars = []): string
{
    return I18n::t($key, $vars);
}

function vnd(int|string $n): string
{
    return Pricing::vnd((int) $n, I18n::lang());
}

function num(int|string $n): string
{
    return I18n::lang() === 'vi' ? number_format((int) $n, 0, ',', '.') : number_format((int) $n, 0, '.', ',');
}

function asset(string $path): string
{
    $file = (defined('PUBLIC_ROOT') ? PUBLIC_ROOT : APP_ROOT . '/public') . '/assets/' . $path;
    $v = is_file($file) ? substr(md5((string) filemtime($file)), 0, 8) : '0';
    return '/assets/' . $path . '?v=' . $v;
}

function json_attr(mixed $v): string
{
    return h(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP));
}

/**
 * Import map cho các module JavaScript (ES module): mỗi tệp được gắn số phiên bản theo thời gian sửa,
 * để trình duyệt không dùng bản cũ trong bộ nhớ đệm (tệp .js được lưu đệm 1 năm, xem public/.htaccess).
 * @param list<string> $modules đường dẫn trong public/assets/js, vd 'geometry.js'
 */
function import_map(array $modules): string
{
    $map = [];
    foreach ($modules as $m) {
        $map['/assets/js/' . $m] = asset('js/' . $m);
    }
    return '<script type="importmap">' . json_encode(['imports' => $map], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . '</script>';
}
