<?php
declare(strict_types=1);

namespace App;

/**
 * Liên hệ của khách (SPEC 3.7): email (không bắt buộc) và ứng dụng liên lạc ưu tiên kèm ID hoặc số.
 * Admin bấm vào để mở đúng ứng dụng bằng link chuẩn của ứng dụng đó (khi ứng dụng có link mở chat theo ID/số).
 */
final class Contact
{
    /** Mã => tên hiển thị (tên riêng của ứng dụng, không dịch). */
    public const APPS = [
        'zalo' => 'Zalo', 'whatsapp' => 'WhatsApp', 'wechat' => 'WeChat', 'kakao' => 'KakaoTalk',
        'telegram' => 'Telegram', 'line' => 'LINE', 'viber' => 'Viber',
    ];

    /** Kiểm và chuẩn hoá email. null = để trống; false = sai. */
    public static function email(string $raw): string|false|null
    {
        $e = trim($raw);
        if ($e === '') {
            return null;
        }
        if (mb_strlen($e) > 160 || filter_var($e, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        return strtolower($e);
    }

    /**
     * Kiểm ứng dụng + ID. Bỏ trống ID thì dùng số điện thoại của đơn (với ứng dụng tìm theo số).
     * @return array{app:?string, id:?string, error:?string}
     */
    public static function app(string $app, string $id): array
    {
        $app = trim($app);
        $id = trim(preg_replace('/\s+/u', ' ', $id) ?? '');
        if ($app === '') {
            return ['app' => null, 'id' => null, 'error' => null];
        }
        if (!isset(self::APPS[$app])) {
            return ['app' => null, 'id' => null, 'error' => 'invalid'];
        }
        if (mb_strlen($id) > 80 || ($id !== '' && !preg_match('/^[\p{L}\p{N}@._+\-() ]+$/u', $id))) {
            return ['app' => null, 'id' => null, 'error' => 'invalid'];
        }
        return ['app' => $app, 'id' => $id !== '' ? $id : null, 'error' => null];
    }

    /** Số điện thoại dạng quốc tế chỉ gồm chữ số (vd 84901234567), cho wa.me / viber. */
    public static function intlDigits(string $phone): string
    {
        $p = preg_replace('/[^\d+]/', '', $phone) ?? '';
        if (preg_match('/^0(\d{9})$/', $p, $m)) {
            return '84' . $m[1];
        }
        return ltrim($p, '+');
    }

    /**
     * Link mở chat (hàm thuần). null khi ứng dụng không có link mở theo ID (WeChat, KakaoTalk: admin chép ID).
     * $id rỗng → dùng số điện thoại.
     */
    public static function link(string $app, ?string $id, string $phone): ?string
    {
        $id = trim((string) $id);
        $isNumber = $id === '' || preg_match('/^\+?[\d\s.\-()]{7,20}$/', $id) === 1;
        $num = $id === '' ? $phone : $id;
        switch ($app) {
            case 'zalo':
                if (!$isNumber) {
                    return null;
                }
                $d = preg_replace('/\D/', '', $num) ?? '';
                return 'https://zalo.me/' . (str_starts_with($d, '84') && strlen($d) === 11 ? '0' . substr($d, 2) : $d);
            case 'whatsapp':
                return $isNumber ? 'https://wa.me/' . self::intlDigits($num) : null;
            case 'viber':
                return $isNumber ? 'viber://chat?number=%2B' . self::intlDigits($num) : null;
            case 'telegram':
                if ($isNumber) {
                    return 'https://t.me/+' . self::intlDigits($num);
                }
                $u = ltrim($id, '@');
                return preg_match('/^[A-Za-z0-9_]{4,32}$/', $u) ? 'https://t.me/' . $u : null;
            case 'line':
                if ($isNumber) {
                    return null;
                }
                return 'https://line.me/R/ti/p/~' . rawurlencode(ltrim($id, '@~'));
            default:
                return null; // wechat, kakao: không có link công khai mở chat theo ID
        }
    }
}
