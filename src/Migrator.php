<?php
declare(strict_types=1);

namespace App;

use PDO;

/**
 * Chạy migration theo thứ tự số trong database/migrations:
 *   NNNN_ten.sql  — các câu SQL, cách nhau bởi dấu ;
 *   NNNN_ten.php  — file trả về function (PDO $pdo): void
 * Bảng schema_migrations ghi lại migration đã chạy (kèm mã băm nội dung).
 * Có khoá GET_LOCK nên cron, dòng lệnh và nút trong admin không chạy chồng lên nhau.
 * Migration lỗi thì dừng ngay, không ghi nhận, các migration sau không chạy.
 */
final class Migrator
{
    public const LOCK = 'inanh_migrate';
    public const FILE_RE = '/^(\d{4})_([a-z0-9_]+)\.(sql|php)$/';

    public function __construct(private PDO $pdo, private string $dir)
    {
    }

    public static function default(): self
    {
        return new self(Db::pdo(), APP_ROOT . '/database/migrations');
    }

    /**
     * Danh sách migration có trong thư mục, theo thứ tự.
     * @return list<array{version:string, name:string, file:string, path:string}>
     */
    public function available(): array
    {
        $out = [];
        $seen = [];
        foreach (scandir($this->dir) ?: [] as $f) {
            if ($f === '.' || $f === '..' || $f[0] === '.') {
                continue;
            }
            if (!preg_match(self::FILE_RE, $f, $m)) {
                throw new \RuntimeException('Tên file migration không đúng mẫu NNNN_ten.sql|php: ' . $f);
            }
            if (isset($seen[$m[1]])) {
                throw new \RuntimeException('Trùng số migration ' . $m[1] . ': ' . $seen[$m[1]] . ' và ' . $f);
            }
            $seen[$m[1]] = $f;
            $path = $this->dir . '/' . $f;
            $out[] = ['version' => $m[1], 'name' => $m[2], 'file' => $f, 'path' => $path];
        }
        usort($out, fn ($a, $b) => strcmp($a['version'], $b['version']));
        return $out;
    }

    /** @return array<string, array{version:string, name:string, checksum:string, applied_at:string, ms:int}> */
    public function applied(): array
    {
        try {
            $st = $this->pdo->prepare('SELECT version, name, checksum, applied_at, ms FROM schema_migrations ORDER BY version');
            $st->execute();
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '42S02') {
                return []; // chưa có bảng schema_migrations: CSDL v1 hoặc CSDL trống
            }
            throw $e;
        }
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['version']] = [
                'version' => (string) $r['version'], 'name' => (string) $r['name'], 'checksum' => (string) $r['checksum'],
                'applied_at' => (string) $r['applied_at'], 'ms' => (int) $r['ms'],
            ];
        }
        return $out;
    }

    /** @return list<array{version:string, name:string, file:string, path:string}> */
    public function pending(): array
    {
        $done = $this->applied();
        return array_values(array_filter($this->available(), fn ($m) => !isset($done[$m['version']])));
    }

    /**
     * Migration đã chạy nhưng file đã bị sửa sau đó (không nên xảy ra — sửa lỗi thì thêm migration mới).
     * @return list<string> tên file
     */
    public function changed(): array
    {
        $done = $this->applied();
        $out = [];
        foreach ($this->available() as $m) {
            if (isset($done[$m['version']]) && $done[$m['version']]['checksum'] !== self::checksum($m['path'])) {
                $out[] = $m['file'];
            }
        }
        return $out;
    }

    /**
     * Chạy mọi migration đang chờ.
     * @param null|callable(string):void $log
     * @return array{ok:bool, ran:list<string>, error:?string, locked:bool}
     */
    public function run(?callable $log = null): array
    {
        $log ??= static function (string $line): void {
        };
        $got = (int) $this->scalar("SELECT GET_LOCK('" . self::LOCK . "', 0)");
        if ($got !== 1) {
            $log('Đang có một lần cập nhật CSDL khác chạy. Thử lại sau ít phút.');
            return ['ok' => false, 'ran' => [], 'error' => 'locked', 'locked' => true];
        }
        $ran = [];
        try {
            $this->ensureTable();
            foreach ($this->pending() as $m) {
                $t0 = microtime(true);
                $log('Đang chạy ' . $m['file'] . ' …');
                try {
                    $this->apply($m['path']);
                } catch (\Throwable $e) {
                    $msg = $m['file'] . ': ' . $e->getMessage();
                    $log('LỖI ' . $msg);
                    Log::error('migration_failed', ['file' => $m['file'], 'msg' => $e->getMessage()]);
                    return ['ok' => false, 'ran' => $ran, 'error' => $msg, 'locked' => false];
                }
                $ms = (int) round((microtime(true) - $t0) * 1000);
                $st = $this->pdo->prepare('INSERT INTO schema_migrations (version, name, checksum, applied_at, ms) VALUES (?, ?, ?, ?, ?)');
                $st->execute([$m['version'], $m['name'], self::checksum($m['path']), Clock::sql(), $ms]);
                $ran[] = $m['file'];
                $log('  xong (' . $ms . ' ms)');
            }
        } finally {
            $this->scalar("SELECT RELEASE_LOCK('" . self::LOCK . "')");
        }
        if ($ran) {
            Log::info('migrations_applied', ['files' => $ran]);
        }
        return ['ok' => true, 'ran' => $ran, 'error' => null, 'locked' => false];
    }

    public static function checksum(string $path): string
    {
        return hash_file('sha256', $path) ?: '';
    }

    /** CSDL đang chậm hơn code (còn migration chưa chạy)? Kết quả được nhớ trong một lần gọi trang. */
    public static function isBehind(): bool
    {
        static $behind = null;
        if ($behind === null) {
            $behind = self::default()->pending() !== [];
        }
        return $behind;
    }

    private function scalar(string $sql): mixed
    {
        $st = $this->pdo->prepare($sql);
        $st->execute();
        $v = $st->fetchColumn();
        $st->closeCursor();
        return $v;
    }

    private function ensureTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
               version CHAR(4) NOT NULL PRIMARY KEY,
               name VARCHAR(190) NOT NULL,
               checksum CHAR(64) NOT NULL,
               applied_at DATETIME NOT NULL,
               ms INT UNSIGNED NOT NULL DEFAULT 0
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    private function apply(string $path): void
    {
        if (str_ends_with($path, '.php')) {
            $fn = (static fn (string $p): mixed => require $p)($path);
            if (!is_callable($fn)) {
                throw new \RuntimeException('File migration .php phải trả về function (PDO $pdo): void');
            }
            $fn($this->pdo);
            return;
        }
        foreach (self::splitSql((string) file_get_contents($path)) as $stmt) {
            $this->pdo->exec($stmt);
        }
    }

    /**
     * Tách nội dung file SQL thành từng câu lệnh. Bỏ chú thích (-- , #, /* *\/),
     * không tách dấu ; nằm trong chuỗi '…', "…" hoặc `…`. Hàm thuần.
     * @return list<string>
     */
    public static function splitSql(string $sql): array
    {
        $out = [];
        $buf = '';
        $len = strlen($sql);
        $quote = null;
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';
            if ($quote !== null) {
                $buf .= $c;
                if ($c === '\\' && $quote !== '`' && $i + 1 < $len) {
                    $buf .= $next;
                    $i++;
                } elseif ($c === $quote) {
                    if ($next === $quote) {
                        $buf .= $next;
                        $i++;
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $quote = $c;
                $buf .= $c;
                continue;
            }
            $dashComment = $c === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]));
            if ($dashComment || $c === '#') {
                $nl = strpos($sql, "\n", $i);
                $i = $nl === false ? $len : $nl - 1;
                continue;
            }
            if ($c === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 1;
                $buf .= ' ';
                continue;
            }
            if ($c === ';') {
                if (trim($buf) !== '') {
                    $out[] = trim($buf);
                }
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        if (trim($buf) !== '') {
            $out[] = trim($buf);
        }
        return $out;
    }
}
