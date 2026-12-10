<?php
use App\Migrator;
use App\Schema;

/** CSDL riêng cho test migration (tên CSDL test + "_mig"), luôn được tạo lại từ trống. */
function mig_pdo(): PDO
{
    $dsn = (string) App\Config::get('db.dsn');
    $main = App\Db::pdo();
    if (!preg_match('/dbname=([^;]+)/', $dsn, $m)) {
        throw new RuntimeException('DSN test cần có dbname');
    }
    $db = $m[1] . '_mig';
    $main->exec("DROP DATABASE IF EXISTS `$db`");
    $main->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = new PDO(str_replace('dbname=' . $m[1], 'dbname=' . $db, $dsn), (string) App\Config::get('db.user'), (string) App\Config::get('db.pass'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function mig_count(PDO $pdo, string $sql): int
{
    return (int) $pdo->query($sql)->fetchColumn();
}

function mig_tmpdir(array $files): string
{
    $dir = sys_get_temp_dir() . '/mig-' . bin2hex(random_bytes(4));
    mkdir($dir);
    foreach ($files as $name => $body) {
        file_put_contents("$dir/$name", $body);
    }
    return $dir;
}

function repo_migrator(PDO $pdo): Migrator
{
    return new Migrator($pdo, APP_ROOT . '/database/migrations');
}

test('tách câu SQL: bỏ chú thích, giữ dấu ; trong chuỗi', function () {
    $sql = "-- chú thích; có chấm phẩy\nCREATE TABLE a (x INT); # cũng là chú thích;\n"
        . "INSERT INTO a VALUES ('x;y', \"q;\\\"w\", 'it''s;'); /* khối; chú thích */ UPDATE a SET x=1;\n"
        . "INSERT INTO `t;n` VALUES (1);;\n  ";
    eq([
        'CREATE TABLE a (x INT)',
        "INSERT INTO a VALUES ('x;y', \"q;\\\"w\", 'it''s;')",
        'UPDATE a SET x=1',
        'INSERT INTO `t;n` VALUES (1)',
    ], Migrator::splitSql($sql));
    eq([], Migrator::splitSql("-- chỉ có chú thích\n"));
    eq(['SELECT 1--2'], Migrator::splitSql('SELECT 1--2'), '"--" không có khoảng trắng phía sau không phải chú thích');
});

test('CSDL trống: chạy hết migration, có giá mặc định và cột vai trò', function () {
    $pdo = mig_pdo();
    $m = repo_migrator($pdo);
    $all = $m->available();
    ok(count($all) >= 3);
    $r = $m->run();
    ok($r['ok']);
    eq(array_column($all, 'file'), $r['ran']);
    eq([], $m->pending());
    eq(6, mig_count($pdo, 'SELECT COUNT(*) FROM sizes'));
    ok(Schema::hasColumn($pdo, 'admins', 'role'));
    eq(count($all), mig_count($pdo, 'SELECT COUNT(*) FROM schema_migrations'));
    $again = $m->run();
    ok($again['ok']);
    eq([], $again['ran'], 'chạy lần hai không làm gì');
});

test('mọi migration chạy lại được (idempotent), không nhân đôi dữ liệu', function () {
    $pdo = mig_pdo();
    $m = repo_migrator($pdo);
    ok($m->run()['ok']);
    $pdo->exec('DELETE FROM schema_migrations');
    $r = $m->run();
    ok($r['ok'], 'chạy lại toàn bộ: ' . ($r['error'] ?? ''));
    eq(6, mig_count($pdo, 'SELECT COUNT(*) FROM sizes'));
    eq(1, mig_count($pdo, 'SELECT COUNT(*) FROM counters'));
});

test('nâng cấp CSDL v1 có dữ liệu: giữ nguyên đơn, ảnh, tiền, giá đã sửa', function () {
    $pdo = mig_pdo();
    foreach (['schema.sql', 'sample-data.sql'] as $f) {
        foreach (Migrator::splitSql((string) file_get_contents(APP_ROOT . '/tests/fixtures/v1/' . $f)) as $stmt) {
            $pdo->exec($stmt);
        }
    }
    $before = [
        'orders' => $pdo->query('SELECT * FROM orders ORDER BY id')->fetchAll(),
        'photos' => $pdo->query('SELECT * FROM order_photos ORDER BY id')->fetchAll(),
        'payments' => $pdo->query('SELECT * FROM payments ORDER BY id')->fetchAll(),
        'sizes' => $pdo->query('SELECT * FROM sizes ORDER BY id')->fetchAll(),
    ];
    $m = repo_migrator($pdo);
    eq(count($m->available()), count($m->pending()), 'CSDL v1 chưa có bảng schema_migrations: mọi bước đều đang chờ');
    $r = $m->run();
    ok($r['ok'], (string) $r['error']);
    eq($before['orders'], $pdo->query('SELECT * FROM orders ORDER BY id')->fetchAll());
    eq($before['photos'], $pdo->query('SELECT * FROM order_photos ORDER BY id')->fetchAll());
    eq($before['payments'], $pdo->query('SELECT * FROM payments ORDER BY id')->fetchAll());
    eq($before['sizes'], $pdo->query('SELECT * FROM sizes ORDER BY id')->fetchAll(), 'không nạp đè giá mặc định');
    eq('owner', $pdo->query("SELECT role FROM admins WHERE username = 'chutiem'")->fetchColumn(), 'tài khoản v1 là chủ tiệm');
    eq(3, mig_count($pdo, "SELECT v FROM counters WHERE k = 'order_no'"));
});

test('migration lỗi: dừng lại, không ghi nhận, bước sau không chạy; sửa xong chạy tiếp được', function () {
    $pdo = mig_pdo();
    $dir = mig_tmpdir([
        '0001_a.sql' => 'CREATE TABLE IF NOT EXISTS t_a (id INT);',
        '0002_b.sql' => 'CREATE TABLE IF NOT EXISTS t_b (id INT); THIS IS NOT SQL;',
        '0003_c.php' => '<?php return function (PDO $pdo): void { $pdo->exec("CREATE TABLE IF NOT EXISTS t_c (id INT)"); };',
    ]);
    $m = new Migrator($pdo, $dir);
    $r = $m->run();
    ok(!$r['ok']);
    eq(['0001_a.sql'], $r['ran']);
    ok(str_contains((string) $r['error'], '0002_b.sql'));
    eq(['0002', '0003'], array_column($m->pending(), 'version'));
    ok(!Schema::hasTable($pdo, 't_c'));
    file_put_contents("$dir/0002_b.sql", 'CREATE TABLE IF NOT EXISTS t_b (id INT);');
    $r2 = $m->run();
    ok($r2['ok']);
    eq(['0002_b.sql', '0003_c.php'], $r2['ran']);
    ok(Schema::hasTable($pdo, 't_c'));
});

test('khoá chống chạy chồng: đang có người chạy thì báo locked', function () {
    $pdo = mig_pdo();
    $other = App\Db::pdo();
    eq(1, (int) $other->query("SELECT GET_LOCK('" . Migrator::LOCK . "', 0)")->fetchColumn());
    try {
        $r = repo_migrator($pdo)->run();
        ok(!$r['ok']);
        ok($r['locked']);
        eq([], $r['ran']);
    } finally {
        $other->query("SELECT RELEASE_LOCK('" . Migrator::LOCK . "')")->fetchColumn();
    }
    ok(repo_migrator($pdo)->run()['ok'], 'nhả khoá rồi thì chạy được');
});

test('phát hiện file migration đã chạy nhưng bị sửa', function () {
    $pdo = mig_pdo();
    $dir = mig_tmpdir(['0001_a.sql' => 'CREATE TABLE IF NOT EXISTS t_a (id INT);']);
    $m = new Migrator($pdo, $dir);
    ok($m->run()['ok']);
    eq([], $m->changed());
    file_put_contents("$dir/0001_a.sql", 'CREATE TABLE IF NOT EXISTS t_a (id BIGINT);');
    eq(['0001_a.sql'], $m->changed());
});

test('tên file migration sai mẫu hoặc trùng số thì báo lỗi', function () {
    $pdo = mig_pdo();
    throws(RuntimeException::class, fn () => (new Migrator($pdo, mig_tmpdir(['1_bad.sql' => 'SELECT 1;'])))->available());
    throws(RuntimeException::class, fn () => (new Migrator($pdo, mig_tmpdir(['0001_a.sql' => 'SELECT 1;', '0001_b.php' => '<?php return fn () => null;'])))->available());
    $r = (new Migrator($pdo, mig_tmpdir(['0001_a.php' => '<?php return 1;'])))->run();
    ok(!$r['ok']);
    ok(str_contains((string) $r['error'], 'function'), 'file .php phải trả về function');
});

test('quy ước thư mục migration: số liên tục từ 0001, file .sql chỉ dùng câu lệnh chạy lại được', function () {
    $files = (new Migrator(App\Db::pdo(), APP_ROOT . '/database/migrations'))->available();
    foreach ($files as $i => $m) {
        eq(sprintf('%04d', $i + 1), $m['version'], 'số thứ tự ' . $m['file']);
        if (str_ends_with($m['file'], '.sql')) {
            foreach (Migrator::splitSql((string) file_get_contents($m['path'])) as $stmt) {
                ok(
                    (bool) preg_match('/^(SET |CREATE TABLE IF NOT EXISTS |INSERT IGNORE |DROP TABLE IF EXISTS |UPDATE |DELETE FROM |CREATE OR REPLACE VIEW )/i', $stmt),
                    $m['file'] . ': câu lệnh có thể không chạy lại được (ALTER/thêm cột/index hãy viết bằng .php với App\\Schema): ' . mb_substr($stmt, 0, 60)
                );
            }
        }
    }
});

test('Schema: thêm cột / index khi chưa có, chạy lại không lỗi', function () {
    $pdo = mig_pdo();
    $pdo->exec('CREATE TABLE t (id INT PRIMARY KEY, a INT)');
    ok(Schema::addColumnIfMissing($pdo, 't', 'b', 'INT NOT NULL DEFAULT 0'));
    ok(!Schema::addColumnIfMissing($pdo, 't', 'b', 'INT NOT NULL DEFAULT 0'));
    ok(Schema::addIndexIfMissing($pdo, 't', 'idx_ab', 'a, b'));
    ok(!Schema::addIndexIfMissing($pdo, 't', 'idx_ab', 'a, b'));
    ok(Schema::dropColumnIfExists($pdo, 't', 'b'));
    ok(!Schema::dropColumnIfExists($pdo, 't', 'b'));
    throws(InvalidArgumentException::class, fn () => Schema::addColumnIfMissing($pdo, 't`; DROP TABLE t; --', 'x', 'INT'));
});

test('sao lưu gồm cả bảng do migration thêm (schema_migrations), bỏ bảng tạm rate_limits', function () {
    $tables = App\Backup::tables();
    ok(in_array('schema_migrations', $tables, true));
    ok(in_array('orders', $tables, true));
    ok(!in_array('rate_limits', $tables, true));
});
