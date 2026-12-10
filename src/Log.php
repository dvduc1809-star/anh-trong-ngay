<?php
declare(strict_types=1);

namespace App;

final class Log
{
    public static function info(string $msg, array $ctx = []): void
    {
        self::write('INFO', $msg, $ctx);
    }

    public static function error(string $msg, array $ctx = []): void
    {
        self::write('ERROR', $msg, $ctx);
    }

    private static function write(string $level, string $msg, array $ctx): void
    {
        $line = sprintf("[%s] %s %s %s\n", date('Y-m-d H:i:s'), $level, $msg, $ctx ? json_encode($ctx, JSON_UNESCAPED_UNICODE) : '');
        @file_put_contents(Config::storage('logs') . '/app-' . date('Y-m') . '.log', $line, FILE_APPEND | LOCK_EX);
    }
}
