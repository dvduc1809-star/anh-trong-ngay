<?php
declare(strict_types=1);

namespace App;

final class Config
{
    private static array $c = [];

    public static function load(array $c): void
    {
        self::$c = $c;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $cur = self::$c;
        foreach (explode('.', $key) as $part) {
            if (!is_array($cur) || !array_key_exists($part, $cur)) {
                return $default;
            }
            $cur = $cur[$part];
        }
        return $cur;
    }

    public static function isDev(): bool
    {
        return in_array(self::get('env'), ['dev', 'test'], true);
    }

    public static function storage(string $sub = ''): string
    {
        $base = rtrim((string) self::get('storage', APP_ROOT . '/storage'), '/');
        return $sub === '' ? $base : $base . '/' . $sub;
    }

    public static function baseUrl(): string
    {
        return rtrim((string) self::get('base_url', ''), '/');
    }
}
