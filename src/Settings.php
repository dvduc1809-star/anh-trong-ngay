<?php
declare(strict_types=1);

namespace App;

final class Settings
{
    private static ?array $cache = null;

    public const DEFAULTS = [
        'shop_name' => 'Ảnh Trong Ngày', 'shop_address' => '', 'shop_phone' => '', 'shop_zalo' => '', 'map_url' => '',
        'open_time' => '08:00', 'close_time' => '21:00', 'cutoff_time' => '17:00', 'lead_minutes' => '60',
        'days_ahead' => '2', 'daily_cap_sheets' => '100', 'lead_per_sheet' => '2', 'accepting' => '1',
        'free_ship_from' => '0', 'hold_minutes' => '15', 'max_photos' => '200', 'default_size_id' => '',
        'imp_margin_mm' => '3', 'imp_label_mm' => '5', 'imp_gap_mm' => '2', 'imp_bleed_mm' => '1', 'review_url' => '',
        // Giai đoạn 4 (SPEC 3.3, 9): cắt thông minh theo khuôn mặt, làm nét khi in
        'smart_crop' => '1', 'sharpen' => '1',
        // Giai đoạn 5 (SPEC 3.8): trả tiền mặt khi nhận tại tiệm — mặc định TẮT
        'cash_enabled' => '0', 'cash_max_total' => '200000', 'cash_print_policy' => 'print_now', 'cash_print_before_min' => '60',
        'cash_noshow_hours' => '2',
        'bank_bin' => '', 'bank_name' => '', 'bank_account' => '', 'bank_holder' => '',
        'webhook_key' => '', 'telegram_token' => '', 'telegram_chat_id' => '',
        // Giai đoạn 8 (SPEC 10): kênh thông báo cho khách — mặc định TẮT; bí mật lưu mã hoá (Settings::secret)
        'notify_webpush' => '0', 'notify_zns' => '0', 'notify_sms' => '0', 'notify_email' => '0',
        'quiet_start' => '22:00', 'quiet_end' => '07:00',
        'vapid_public' => '', 'vapid_private' => '', 'vapid_subject' => '',
        'zns_app_id' => '', 'zns_secret' => '', 'zns_access_token' => '', 'zns_refresh_token' => '', 'zns_token_expires' => '',
        'zns_endpoint' => 'https://business.openapi.zalo.me/message/template', 'zns_templates' => '',
        'sms_provider' => 'esms', 'sms_api_key' => '', 'sms_secret_key' => '', 'sms_brandname' => '', 'sms_sandbox' => '0',
        'sms_url' => '', 'sms_auth' => '',
        'smtp_host' => '', 'smtp_port' => '587', 'smtp_security' => 'tls', 'smtp_user' => '', 'smtp_pass' => '',
        'smtp_from' => '', 'smtp_from_name' => '',
        // Giai đoạn 9 (SPEC 12): agent in — thời hạn thuê một tờ (phút); bản agent mới nhất (JSON, Agents::release)
        'agent_lease_min' => '10', 'agent_release' => '',
    ];

    /** Các khoá là bí mật: lưu mã hoá AES-256-GCM (App\Crypto), không bao giờ hiện lại nguyên văn trong admin. */
    public const SECRETS = [
        'telegram_token', 'vapid_private', 'zns_secret', 'zns_access_token', 'zns_refresh_token',
        'sms_api_key', 'sms_secret_key', 'sms_auth', 'smtp_pass',
    ];

    public static function all(): array
    {
        if (self::$cache === null) {
            $rows = Db::all('SELECT k, v FROM settings');
            $s = self::DEFAULTS;
            foreach ($rows as $r) {
                $s[$r['k']] = (string) $r['v'];
            }
            self::$cache = $s;
        }
        return self::$cache;
    }

    public static function get(string $k): string
    {
        return self::all()[$k] ?? '';
    }

    public static function int(string $k): int
    {
        return (int) self::get($k);
    }

    /**
     * Đọc bí mật đã mã hoá. Giá trị cũ còn lưu dạng chữ thường (vd telegram_token từ v1) vẫn đọc được;
     * lần lưu sau sẽ được mã hoá.
     */
    public static function secret(string $k): string
    {
        $v = self::get($k);
        if (str_starts_with($v, Crypto::PREFIX)) {
            return Crypto::decrypt($v) ?? '';
        }
        return $v;
    }

    public static function setSecret(string $k, string $v): void
    {
        self::set($k, $v === '' ? '' : Crypto::encrypt($v));
    }

    public static function set(string $k, string $v): void
    {
        Db::run('INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
        self::$cache = null;
    }

    public static function flush(): void
    {
        self::$cache = null;
        Catalog::flush();
        Printers::flush();
    }

    public static function zones(bool $onlyEnabled = true): array
    {
        return Db::all('SELECT * FROM zones' . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY sort, id');
    }

    /** Tên khu vực giao theo ngôn ngữ (đơn lưu tên tiếng Việt lúc đặt; khu vực đã xoá thì dùng tên đã lưu). */
    public static function zoneLabel(?int $id, string $fallback, ?string $lang = null): string
    {
        $z = $id !== null ? Db::one('SELECT name, names FROM zones WHERE id = ?', [$id]) : null;
        return $z !== null && $z['name'] === $fallback ? Catalog::name($z, $lang) : $fallback;
    }

    public static function bankReady(): bool
    {
        return self::get('bank_bin') !== '' && self::get('bank_account') !== '';
    }
}
