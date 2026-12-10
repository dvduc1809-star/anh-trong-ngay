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
    return I18n::lang() === 'en' ? number_format((int) $n, 0, '.', ',') : number_format((int) $n, 0, ',', '.');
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
