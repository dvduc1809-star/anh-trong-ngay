<?php
declare(strict_types=1);

namespace App;

final class RateLimit
{
    /** Trả về true nếu còn trong hạn mức; false nếu đã vượt. */
    public static function hit(string $key, int $max, int $windowSec): bool
    {
        $now = time();
        $k = substr($key, 0, 120);
        // Một câu lệnh duy nhất, nguyên tử — không khoá dòng nên không gây deadlock khi nhiều yêu cầu cùng lúc.
        Db::run(
            'INSERT INTO rate_limits (k, window_start, hits) VALUES (:k, :now, 1)
             ON DUPLICATE KEY UPDATE
               hits = IF(:now2 - window_start >= :win, 1, hits + 1),
               window_start = IF(:now3 - window_start >= :win2, :now4, window_start)',
            ['k' => $k, 'now' => $now, 'now2' => $now, 'win' => $windowSec, 'now3' => $now, 'win2' => $windowSec, 'now4' => $now]
        );
        return (int) Db::value('SELECT hits FROM rate_limits WHERE k = ?', [$k]) <= $max;
    }

    /** Đã vượt hạn mức chưa (chỉ xem, không tính thêm lượt). */
    public static function blocked(string $key, int $max, int $windowSec): bool
    {
        $r = Db::one('SELECT window_start, hits FROM rate_limits WHERE k = ?', [substr($key, 0, 120)]);
        return $r !== null && time() - (int) $r['window_start'] < $windowSec && (int) $r['hits'] >= $max;
    }

    public static function guard(string $key, int $max, int $windowSec): void
    {
        if (!self::hit($key, $max, $windowSec)) {
            throw new HttpException(429, 'rate_limited');
        }
    }

    public static function purge(): void
    {
        Db::run('DELETE FROM rate_limits WHERE window_start < ?', [time() - 86400]);
    }
}
