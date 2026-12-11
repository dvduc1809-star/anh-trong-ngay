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
