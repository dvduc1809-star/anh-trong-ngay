<?php
declare(strict_types=1);

namespace App;

final class Settings
{
    private static ?array $cache = null;

    public const DEFAULTS = [
        'shop_name' => 'Ảnh Trong Ngày', 'shop_address' => '', 'shop_phone' => '', 'shop_zalo' => '', 'map_url' => '',
        'open_time' => '08:00', 'close_time' => '21:00', 'cutoff_time' => '17:00', 'lead_minutes' => '60',
        'days_ahead' => '2', 'daily_cap' => '300', 'accepting' => '1', 'laminate_price' => '2000',
        'free_ship_from' => '0', 'hold_minutes' => '15', 'max_photos' => '100',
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
    }

    public static function sizes(bool $onlyEnabled = true): array
    {
        return Db::all('SELECT * FROM sizes' . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY sort, id');
    }

    public static function zones(bool $onlyEnabled = true): array
    {
        return Db::all('SELECT * FROM zones' . ($onlyEnabled ? ' WHERE enabled = 1' : '') . ' ORDER BY sort, id');
    }

    public static function bankReady(): bool
    {
        return self::get('bank_bin') !== '' && self::get('bank_account') !== '';
    }
}
