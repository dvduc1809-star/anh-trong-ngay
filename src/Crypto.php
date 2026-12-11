<?php
declare(strict_types=1);

namespace App;

/**
 * Mã hoá bí mật lưu trong bảng settings (token, mật khẩu SMTP, khoá VAPID…) bằng AES-256-GCM.
 * Khoá suy ra từ `app_key` trong config.php (HKDF-SHA256), nên bản sao lưu CSDL không đủ để đọc bí mật.
 * Đổi app_key thì phải nhập lại các bí mật (xem docs/SECURITY.md khi có).
 */
final class Crypto
{
    public const PREFIX = 'enc1:';

    private static function key(string $purpose): string
    {
        $appKey = (string) Config::get('app_key', '');
        if ($appKey === '') {
            throw new \RuntimeException('config.php thiếu app_key');
        }
        return hash_hkdf('sha256', $appKey, 32, 'inanh-' . $purpose . '-v1');
    }

    public static function encrypt(string $plain, string $purpose = 'settings'): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key($purpose), OPENSSL_RAW_DATA, $iv, $tag, $purpose, 16);
        if ($ct === false) {
            throw new \RuntimeException('openssl_encrypt lỗi');
        }
        return self::PREFIX . base64_encode($iv . $tag . $ct);
    }

    /** null khi chuỗi hỏng hoặc khoá sai. */
    public static function decrypt(string $stored, string $purpose = 'settings'): ?string
    {
        if (!str_starts_with($stored, self::PREFIX)) {
            return null;
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 28) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key($purpose), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $purpose);
        return $plain === false ? null : $plain;
    }

    public static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function unb64url(string $s): string|false
    {
        if (!preg_match('/^[A-Za-z0-9_\-]*={0,2}$/', $s)) {
            return false;
        }
        return base64_decode(strtr(rtrim($s, '='), '-_', '+/'), true);
    }
}
