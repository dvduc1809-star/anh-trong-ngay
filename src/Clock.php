<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;

/** Đồng hồ dùng chung — test có thể cố định thời gian. */
final class Clock
{
    private static ?DateTimeImmutable $fixed = null;

    public static function now(): DateTimeImmutable
    {
        if (self::$fixed !== null) {
            return self::$fixed;
        }
        $env = getenv('INANH_FAKE_NOW');
        if ($env !== false && $env !== '' && Config::isDev()) {
            return new DateTimeImmutable($env);
        }
        return new DateTimeImmutable('now');
    }

    public static function fix(?DateTimeImmutable $t): void
    {
        self::$fixed = $t;
    }

    public static function sql(?DateTimeImmutable $t = null): string
    {
        return ($t ?? self::now())->format('Y-m-d H:i:s');
    }
}
