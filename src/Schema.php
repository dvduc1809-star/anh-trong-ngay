<?php
declare(strict_types=1);

namespace App;

use PDO;

/**
 * Hàm kiểm tra / sửa cấu trúc bảng dùng trong migration .php.
 * Chỉ dùng cú pháp chạy được trên cả MySQL 5.7+ và MariaDB 10.3+,
 * và mọi hàm "IfMissing" đều an toàn khi chạy lại nhiều lần.
 */
final class Schema
{
    public static function hasTable(PDO $pdo, string $table): bool
    {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $st->execute([$table]);
        return (int) $st->fetchColumn() > 0;
    }

    public static function hasColumn(PDO $pdo, string $table, string $column): bool
    {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $st->execute([$table, $column]);
        return (int) $st->fetchColumn() > 0;
    }

    public static function hasIndex(PDO $pdo, string $table, string $index): bool
    {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
        $st->execute([$table, $index]);
        return (int) $st->fetchColumn() > 0;
    }

    /** Thêm cột nếu chưa có. $definition ví dụ: "VARCHAR(10) NOT NULL DEFAULT 'owner' AFTER password_hash". */
    public static function addColumnIfMissing(PDO $pdo, string $table, string $column, string $definition): bool
    {
        self::assertName($table);
        self::assertName($column);
        if (self::hasColumn($pdo, $table, $column)) {
            return false;
        }
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        return true;
    }

    public static function dropColumnIfExists(PDO $pdo, string $table, string $column): bool
    {
        self::assertName($table);
        self::assertName($column);
        if (!self::hasColumn($pdo, $table, $column)) {
            return false;
        }
        $pdo->exec("ALTER TABLE `$table` DROP COLUMN `$column`");
        return true;
    }

    /** Thêm index nếu chưa có. $columns ví dụ: "status, slot_at". */
    public static function addIndexIfMissing(PDO $pdo, string $table, string $index, string $columns, bool $unique = false): bool
    {
        self::assertName($table);
        self::assertName($index);
        if (self::hasIndex($pdo, $table, $index)) {
            return false;
        }
        $pdo->exec(sprintf('ALTER TABLE `%s` ADD %s `%s` (%s)', $table, $unique ? 'UNIQUE KEY' : 'KEY', $index, $columns));
        return true;
    }

    /** @return list<string> tên mọi bảng trong CSDL hiện tại */
    public static function tables(PDO $pdo): array
    {
        $rows = $pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME');
        return $rows === false ? [] : array_map('strval', $rows->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function assertName(string $name): void
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
            throw new \InvalidArgumentException('Tên bảng/cột không hợp lệ: ' . $name);
        }
    }
}
