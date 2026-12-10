<?php
declare(strict_types=1);

namespace App;

/** Sao lưu CSDL bằng PHP thuần (hosting dùng chung thường không cho chạy mysqldump). */
final class Backup
{
    /** Bảng không cần sao lưu (dữ liệu tạm). */
    public const SKIP = ['rate_limits'];

    /** @return list<string> mọi bảng của CSDL trừ bảng tạm — tự gồm cả bảng do migration mới thêm. */
    public static function tables(): array
    {
        return array_values(array_diff(Schema::tables(Db::pdo()), self::SKIP));
    }

    public static function dir(): string
    {
        $d = Config::storage('backups');
        if (!is_dir($d)) {
            mkdir($d, 0750, true);
        }
        return $d;
    }

    public static function run(int $keep = 14): string
    {
        $pdo = Db::pdo();
        $path = self::dir() . '/db-' . Clock::now()->format('Ymd-His') . '.sql.gz';
        $gz = gzopen($path, 'wb6');
        gzwrite($gz, "-- Ảnh Trong Ngày backup " . Clock::sql() . "\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        foreach (self::tables() as $t) {
            gzwrite($gz, "DELETE FROM `$t`;\n");
            $st = $pdo->query("SELECT * FROM `$t`");
            while ($row = $st->fetch(\PDO::FETCH_ASSOC)) {
                $vals = array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($row));
                gzwrite($gz, sprintf("INSERT INTO `%s` (`%s`) VALUES (%s);\n", $t, implode('`,`', array_keys($row)), implode(',', $vals)));
            }
        }
        gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
        gzclose($gz);
        $all = glob(self::dir() . '/db-*.sql.gz') ?: [];
        sort($all);
        foreach (array_slice($all, 0, max(0, count($all) - $keep)) as $old) {
            @unlink($old);
        }
        return $path;
    }

    public static function restore(string $path): int
    {
        $sql = gzdecode((string) file_get_contents($path));
        if ($sql === false) {
            throw new \RuntimeException('backup không đọc được');
        }
        $sql = (string) preg_replace('/^--.*$/m', '', $sql);
        $pdo = Db::pdo();
        $n = 0;
        $pdo->beginTransaction();
        try {
            foreach (preg_split('/;\n(?=(?:INSERT|DELETE|SET|--)|$)/', $sql) as $stmt) {
                $stmt = trim($stmt);
                if ($stmt === '') {
                    continue;
                }
                $pdo->exec($stmt);
                $n++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $n;
    }
}
