<?php
declare(strict_types=1);

namespace App;

final class Session
{
    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (PHP_SAPI === 'cli') {
            $_SESSION ??= [];
            return;
        }
        $secure = str_starts_with(Config::baseUrl(), 'https://');
        session_name('atn_admin');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        // Gắn phiên với trình duyệt để giảm rủi ro cướp phiên
        $fp = hash('sha256', ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' . Config::get('app_key'));
        if (!isset($_SESSION['fp'])) {
            $_SESSION['fp'] = $fp;
        } elseif (!hash_equals($_SESSION['fp'], $fp)) {
            session_unset();
            session_regenerate_id(true);
            $_SESSION['fp'] = $fp;
        }
    }
}
