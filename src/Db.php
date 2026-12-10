<?php
declare(strict_types=1);

namespace App;

use PDO;

final class Db
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            self::$pdo = new PDO(
                (string) Config::get('db.dsn'),
                (string) Config::get('db.user'),
                (string) Config::get('db.pass'),
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_STRINGIFY_FETCHES => false,
                ]
            );
            $offset = (new \DateTimeImmutable('now'))->format('P');
            self::$pdo->exec("SET time_zone = '$offset'");
        }
        return self::$pdo;
    }

    public static function reset(): void
    {
        self::$pdo = null;
    }

    public static function run(string $sql, array $params = []): \PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($params);
        return $st;
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $row = self::run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $params = []): array
    {
        return self::run($sql, $params)->fetchAll();
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $v = self::run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(',', $cols),
            implode(',', array_map(fn ($c) => ':' . $c, $cols))
        );
        self::run($sql, $data);
        return (int) self::pdo()->lastInsertId();
    }

    /**
     * Chạy $fn trong một giao dịch; deadlock thì thử lại tối đa 3 lần.
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function tx(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        for ($attempt = 1; ; $attempt++) {
            $pdo->beginTransaction();
            try {
                $r = $fn();
                $pdo->commit();
                return $r;
            } catch (\Throwable $e) {
                // $fn có thể đã tự commit/rollback, nên phải kiểm lại trước khi rollback.
                // @phpstan-ignore if.alwaysFalse
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                // Deadlock / hết thời gian chờ khoá: thử lại tối đa 3 lần
                $deadlock = $e instanceof \PDOException && in_array((string) ($e->errorInfo[1] ?? ''), ['1213', '1205'], true);
                if (!$deadlock || $attempt >= 3) {
                    throw $e;
                }
                usleep(random_int(20000, 120000) * $attempt);
            }
        }
    }
}
