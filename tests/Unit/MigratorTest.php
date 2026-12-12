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
    eq(6, mig_count($pdo, "SELECT COUNT(*) FROM sizes WHERE product_type = 'print'"));
    eq(count(App\Seed::ID_PRESETS), mig_count($pdo, "SELECT COUNT(*) FROM sizes WHERE product_type = 'id_photo'"), 'mẫu ảnh thẻ mặc định (giai đoạn 6)');
    ok(Schema::hasColumn($pdo, 'admins', 'role'));
    // giai đoạn 9: thiết bị in (agent), nhật ký agent, thuê tờ in
    ok(Schema::hasTable($pdo, 'agents') && Schema::hasTable($pdo, 'agent_events'));
    ok(Schema::hasColumn($pdo, 'print_sheets', 'agent_id') && Schema::hasColumn($pdo, 'print_sheets', 'lease_until') && Schema::hasColumn($pdo, 'print_sheets', 'needs_check'));
    eq(5, mig_count($pdo, 'SELECT COUNT(*) FROM product_types'));
    eq(['collage', 'id_photo', 'polaroid', 'print', 'sticker'], array_column($pdo->query('SELECT code FROM product_types WHERE enabled = 1 ORDER BY code')->fetchAll(), 'code'));
    // giai đoạn 7: kiểu polaroid, khổ collage, cỡ sticker (trên decal), bố cục collage, hình dạng sticker
    eq(count(App\Seed::POLAROIDS), mig_count($pdo, "SELECT COUNT(*) FROM sizes WHERE product_type = 'polaroid' AND spec IS NOT NULL"));
    eq(count(App\Seed::COLLAGE_SIZES), mig_count($pdo, "SELECT COUNT(*) FROM sizes WHERE product_type = 'collage'"));
    eq(count(App\Seed::STICKER_SIZES), mig_count($pdo, "SELECT COUNT(*) FROM sizes WHERE product_type = 'sticker' AND media_id = 2"));
    eq(count(App\Seed::LAYOUTS), mig_count($pdo, 'SELECT COUNT(*) FROM layouts WHERE enabled = 1'));
    foreach ($pdo->query('SELECT cells FROM layouts')->fetchAll() as $l) {
        ok(App\Design::layoutCells($l['cells']) !== null, 'bố cục mặc định hợp lệ');
    }
    eq('rect,rounded,circle', $pdo->query("SELECT v FROM settings WHERE k = 'sticker_shapes'")->fetchColumn());
    eq('3', $pdo->query("SELECT v FROM settings WHERE k = 'id_keep_days'")->fetchColumn());
    eq(2, mig_count($pdo, 'SELECT COUNT(*) FROM media'));
    eq(2, mig_count($pdo, 'SELECT COUNT(*) FROM price_tiers'));
    eq('3', $pdo->query("SELECT v FROM settings WHERE k = 'default_size_id'")->fetchColumn());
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
    $designs = count(App\Seed::POLAROIDS) + count(App\Seed::COLLAGE_SIZES) + count(App\Seed::STICKER_SIZES);
    eq(6 + count(App\Seed::ID_PRESETS) + $designs, mig_count($pdo, 'SELECT COUNT(*) FROM sizes'), 'không nạp lại mẫu ảnh thẻ, kiểu polaroid, khổ collage, sticker');
    eq(count(App\Seed::LAYOUTS), mig_count($pdo, 'SELECT COUNT(*) FROM layouts'), 'không nạp lại bố cục collage');
    eq(1, mig_count($pdo, 'SELECT COUNT(*) FROM counters'));
    eq(3, mig_count($pdo, 'SELECT COUNT(*) FROM zones'), 'không nạp lại khu vực giao');
    eq(1, mig_count($pdo, 'SELECT COUNT(*) FROM addons'));
    eq(2, mig_count($pdo, 'SELECT COUNT(*) FROM price_tiers'));
});

/** Lấy các cột chung của hai bản (bỏ cột đã chuyển đi). */
function cols(array $rows, array $keep): array
{
    return array_map(fn ($r) => array_intersect_key($r, array_flip($keep)), $rows);
}

test('nâng cấp CSDL v1 có dữ liệu: giữ nguyên đơn, ảnh, tiền, giá đã sửa; chuyển sang đơn nhiều dòng', function () {
    $pdo = mig_pdo();
    foreach (['schema.sql', 'sample-data.sql'] as $f) {
        foreach (Migrator::splitSql((string) file_get_contents(APP_ROOT . '/tests/fixtures/v1/' . $f)) as $stmt) {
            $pdo->exec($stmt);
        }
    }
    $orderCols = ['id', 'code', 'track_token', 'draft_token', 'status', 'lang', 'name', 'phone', 'note', 'method', 'zone_id', 'zone_name', 'address',
        'slot_at', 'qty_total', 'subtotal', 'ship_fee', 'total', 'paid_amount', 'review_note', 'expires_at', 'paid_at', 'submitted_at', 'created_at', 'updated_at'];
    $photoCols = ['id', 'order_id', 'file', 'orig_name', 'w_px', 'h_px', 'sort', 'created_at'];
    $sizeCols = ['id', 'name', 'w_mm', 'h_mm', 'price', 'enabled', 'sort'];
    $before = [
        'orders' => cols($pdo->query('SELECT * FROM orders ORDER BY id')->fetchAll(), $orderCols),
        'photos' => cols($pdo->query('SELECT * FROM order_photos ORDER BY id')->fetchAll(), $photoCols),
        'payments' => $pdo->query('SELECT * FROM payments ORDER BY id')->fetchAll(),
        'events' => $pdo->query('SELECT * FROM order_events ORDER BY id')->fetchAll(),
        'sizes' => cols($pdo->query('SELECT * FROM sizes ORDER BY id')->fetchAll(), $sizeCols),
    ];
    $v1Sizes = count($before['sizes']);
    $m = repo_migrator($pdo);
    eq(count($m->available()), count($m->pending()), 'CSDL v1 chưa có bảng schema_migrations: mọi bước đều đang chờ');
    $r = $m->run();
    ok($r['ok'], (string) $r['error']);
    eq($before['orders'], cols($pdo->query('SELECT * FROM orders ORDER BY id')->fetchAll(), $orderCols));
    eq($before['photos'], cols($pdo->query('SELECT * FROM order_photos ORDER BY id')->fetchAll(), $photoCols));
    eq($before['payments'], $pdo->query('SELECT * FROM payments ORDER BY id')->fetchAll());
    eq($before['events'], $pdo->query('SELECT * FROM order_events ORDER BY id')->fetchAll());
    eq($before['sizes'], cols($pdo->query('SELECT * FROM sizes WHERE id <= ' . $v1Sizes . ' ORDER BY id')->fetchAll(), $sizeCols), 'không nạp đè giá mặc định');
    eq('owner', $pdo->query("SELECT role FROM admins WHERE username = 'chutiem'")->fetchColumn(), 'tài khoản v1 là chủ tiệm');
    eq(3, mig_count($pdo, "SELECT v FROM counters WHERE k = 'order_no'"));

    // Mỗi ảnh có số tấm > 0 thành một dòng, giữ khổ, chế độ, khung cắt, ép plastic, giá lúc đặt
    $items = $pdo->query('SELECT order_id, photo_id, size_id, size_name, w_mm, h_mm, qty, unit_price, addons_price, line_total, fit_mode, crop_x, crop_w, low_res FROM order_items ORDER BY order_id, photo_id')->fetchAll();
    eq([
        [1, 1, 3, '10×15', 100, 150, 4, 5500, 0, 22000, 'fill', 0.0, 100.0, 0],
        [2, 2, 4, '13×18', 130, 180, 2, 10000, 2000, 24000, 'fit', 0.0, 100.0, 0],
        [3, 3, 3, '10×15', 100, 150, 3, 5500, 0, 16500, 'fill', 0.0, 100.0, 0],
        [3, 4, 3, '10×15', 100, 150, 2, 5500, 0, 11000, 'fill', 5.0, 90.0, 1],
    ], array_map(fn ($i) => [(int) $i['order_id'], (int) $i['photo_id'], (int) $i['size_id'], $i['size_name'], (int) $i['w_mm'], (int) $i['h_mm'], (int) $i['qty'],
        (int) $i['unit_price'], (int) $i['addons_price'], (int) $i['line_total'], $i['fit_mode'], (float) $i['crop_x'], (float) $i['crop_w'], (int) $i['low_res']], $items));
    eq('Ép plastic', json_decode((string) $pdo->query('SELECT addons FROM order_items WHERE order_id = 2')->fetchColumn(), true)[0]['name']);
    eq(['4×10×15', '2×13×18', '5×10×15'], array_column($pdo->query('SELECT summary FROM orders ORDER BY id')->fetchAll(), 'summary'));
    eq([2, 1, 3], array_map('intval', array_column($pdo->query('SELECT sheets FROM orders ORDER BY id')->fetchAll(), 'sheets')));
    // cột cũ đã bỏ, giá ép plastic chuyển sang tuỳ chọn thêm, công suất đổi sang tờ A4
    ok(!Schema::hasColumn($pdo, 'orders', 'size_id') && !Schema::hasColumn($pdo, 'order_photos', 'qty'));
    eq(2000, mig_count($pdo, "SELECT price FROM addons WHERE code = 'laminate'"));
    eq(100, mig_count($pdo, "SELECT v FROM settings WHERE k = 'daily_cap_sheets'"));
    eq(0, mig_count($pdo, "SELECT COUNT(*) FROM settings WHERE k IN ('laminate_price', 'daily_cap')"));
    eq(200, mig_count($pdo, "SELECT v FROM settings WHERE k = 'max_photos'"), 'giới hạn 100 ảnh của v1 → 200');
    eq([[20, 5000], [50, 4500]], array_map(fn ($r) => [(int) $r['min_qty'], (int) $r['price']], $pdo->query('SELECT * FROM price_tiers WHERE size_id = 3 ORDER BY min_qty')->fetchAll()), 'bậc giá theo giá 5.500 đã sửa');
    eq(['print'], array_column($pdo->query('SELECT DISTINCT product_type FROM sizes WHERE id <= ' . $v1Sizes)->fetchAll(), 'product_type'));
    // giai đoạn 6: mẫu ảnh thẻ thêm SAU các khổ v1 (id lớn hơn), ảnh v1 là ảnh thường, dòng v1 in 1 tấm mỗi đơn vị
    eq(count(App\Seed::ID_PRESETS), mig_count($pdo, "SELECT COUNT(*) FROM sizes WHERE product_type = 'id_photo' AND id > " . $v1Sizes));
    eq(0, mig_count($pdo, "SELECT COUNT(*) FROM order_photos WHERE kind <> 'photo'"));
    eq(0, mig_count($pdo, 'SELECT COUNT(*) FROM order_items WHERE pieces <> 1'));
    // giai đoạn 3: một máy in mặc định lấy thông số ghép khổ cũ; đơn v1 chưa có tờ in (tạo khi cần)
    eq(1, mig_count($pdo, 'SELECT COUNT(*) FROM printers WHERE is_default = 1'));
    eq(3, mig_count($pdo, 'SELECT margin_mm FROM printers'));
    eq(0, mig_count($pdo, 'SELECT COUNT(*) FROM print_sheets'));
    eq(0, mig_count($pdo, "SELECT COUNT(*) FROM orders WHERE print_state <> ''"));
    // chạy lại toàn bộ lần nữa: không nhân đôi dòng
    $pdo->exec('DELETE FROM schema_migrations');
    ok($m->run()['ok']);
    eq(4, mig_count($pdo, 'SELECT COUNT(*) FROM order_items'));
    eq(1, mig_count($pdo, 'SELECT COUNT(*) FROM printers'), 'không tạo thêm máy in');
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
