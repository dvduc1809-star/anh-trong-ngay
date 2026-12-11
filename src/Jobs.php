<?php
declare(strict_types=1);

namespace App;

/**
 * Hàng đợi việc nền (SPEC 8.4, 16) — cron gọi Jobs::run() mỗi lượt.
 *
 * - Mỗi việc (type, ref_id) chỉ có một bản đang chờ (khoá UNIQUE trên cột open).
 * - Việc được "thuê" trong LEASE giây; nếu tiến trình chết giữa chừng thì hết hạn thuê, lượt sau làm tiếp.
 * - Bộ xử lý trả true (xong) hoặc false (chưa xong, hết thời gian lượt này → lượt sau làm tiếp, không tính là lỗi).
 *   Ném lỗi → thử lại sau (1, 5, 15, 60 phút); quá MAX_ATTEMPTS lần lỗi thì dừng (status failed), admin thấy lỗi.
 * - Khoá GET_LOCK('inanh_jobs') để cron chạy chồng (lượt trước chưa xong) không xử lý trùng.
 */
final class Jobs
{
    public const LEASE = 600;
    public const MAX_ATTEMPTS = 5;
    private const LOCK = 'inanh_jobs';
    private const BACKOFF = [60, 300, 900, 3600];

    /** @var array<string, callable(int, float): bool> bộ xử lý thêm trong test */
    public static array $handlers = [];

    /** @return callable(int, float): bool */
    private static function handler(string $type): callable
    {
        if (isset(self::$handlers[$type])) {
            return self::$handlers[$type];
        }
        return match ($type) {
            'print_file' => [PrintFiles::class, 'runJob'],
            default => throw new \InvalidArgumentException('unknown job ' . $type),
        };
    }

    /** Xếp việc (bỏ qua nếu đã có bản đang chờ). */
    public static function enqueue(string $type, int $refId, int $delaySeconds = 0): void
    {
        $now = Clock::sql();
        Db::run(
            'INSERT IGNORE INTO jobs (type, ref_id, open, status, attempts, run_after, created_at, updated_at) VALUES (?, ?, 1, ?, 0, ?, ?, ?)',
            [$type, $refId, 'queued', Clock::sql(Clock::now()->modify('+' . $delaySeconds . ' seconds')), $now, $now]
        );
    }

    /** Huỷ việc đang chờ (vd đơn bị xoá ảnh). */
    public static function cancel(string $type, int $refId): void
    {
        Db::run("UPDATE jobs SET open = NULL, status = 'cancelled', lease_until = NULL, updated_at = ? WHERE type = ? AND ref_id = ? AND open = 1", [Clock::sql(), $type, $refId]);
    }

    public static function pending(string $type, int $refId): ?array
    {
        return Db::one('SELECT * FROM jobs WHERE type = ? AND ref_id = ? AND open = 1', [$type, $refId]);
    }

    /**
     * Chạy các việc tới hạn cho tới $deadline (microtime). Trả về số việc xong / làm dở / lỗi.
     * @return array{done:int, partial:int, failed:int, skipped:bool}
     */
    public static function run(float $deadline): array
    {
        $res = ['done' => 0, 'partial' => 0, 'failed' => 0, 'skipped' => false];
        if ((int) Db::value("SELECT GET_LOCK('" . self::LOCK . "', 0)") !== 1) {
            $res['skipped'] = true;
            return $res;
        }
        try {
            $seen = [];
            while (microtime(true) < $deadline) {
                $job = self::claim($seen);
                if ($job === null) {
                    break;
                }
                $seen[] = (int) $job['id'];
                $r = self::runOne($job, $deadline);
                $res[$r]++;
            }
        } finally {
            Db::value("SELECT RELEASE_LOCK('" . self::LOCK . "')");
        }
        return $res;
    }

    /** @param list<int> $skip việc đã chạy trong lượt này (việc làm dở không chạy lại ngay trong cùng lượt) */
    private static function claim(array $skip): ?array
    {
        return Db::tx(function () use ($skip): ?array {
            $now = Clock::sql();
            $not = $skip ? ' AND id NOT IN (' . implode(',', array_map('intval', $skip)) . ')' : '';
            $job = Db::one(
                "SELECT * FROM jobs WHERE open = 1 AND run_after <= ? AND (lease_until IS NULL OR lease_until < ?)$not ORDER BY run_after, id LIMIT 1 FOR UPDATE",
                [$now, $now]
            );
            if ($job === null) {
                return null;
            }
            Db::run("UPDATE jobs SET status = 'running', lease_until = ?, updated_at = ? WHERE id = ?",
                [Clock::sql(Clock::now()->modify('+' . self::LEASE . ' seconds')), $now, $job['id']]);
            return $job;
        });
    }

    /** @return 'done'|'partial'|'failed' */
    private static function runOne(array $job, float $deadline): string
    {
        try {
            $done = (self::handler((string) $job['type']))((int) $job['ref_id'], $deadline);
        } catch (\Throwable $e) {
            $attempts = (int) $job['attempts'] + 1;
            $final = $attempts >= self::MAX_ATTEMPTS;
            $msg = mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 500);
            $delay = self::BACKOFF[min($attempts - 1, count(self::BACKOFF) - 1)];
            Db::run(
                'UPDATE jobs SET status = ?, open = ?, attempts = ?, last_error = ?, lease_until = NULL, run_after = ?, updated_at = ? WHERE id = ?',
                [$final ? 'failed' : 'queued', $final ? null : 1, $attempts, $msg, Clock::sql(Clock::now()->modify("+$delay seconds")), Clock::sql(), $job['id']]
            );
            Log::error('job failed', ['id' => $job['id'], 'type' => $job['type'], 'ref' => $job['ref_id'], 'attempt' => $attempts, 'error' => $msg]);
            if ($final && $job['type'] === 'print_file') {
                PrintFiles::markError((int) $job['ref_id'], $msg);
                $o = Orders::find((int) $job['ref_id']);
                if ($o !== null) {
                    ShopAlerts::printFileError($o, $msg); // SPEC 10.2
                }
            }
            return 'failed';
        }
        if ($done) {
            Db::run("UPDATE jobs SET status = 'done', open = NULL, lease_until = NULL, updated_at = ? WHERE id = ?", [Clock::sql(), $job['id']]);
            return 'done';
        }
        Db::run("UPDATE jobs SET status = 'queued', lease_until = NULL, updated_at = ? WHERE id = ?", [Clock::sql(), $job['id']]);
        return 'partial';
    }
}
