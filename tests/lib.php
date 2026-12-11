<?php
declare(strict_types=1);

/*
 * Bộ chạy test tối giản, không cần cài thêm thư viện.
 * Chạy:  php tests/run.php            (toàn bộ)
 *        php tests/run.php Pricing    (chỉ file có tên chứa "Pricing")
 */

final class TestFail extends Exception {}

final class T
{
    public static array $tests = [];
    public static int $asserts = 0;
}

function test(string $name, callable $fn): void
{
    T::$tests[] = [$name, $fn];
}

function eq(mixed $expected, mixed $actual, string $msg = ''): void
{
    T::$asserts++;
    if ($expected !== $actual) {
        throw new TestFail(($msg ? $msg . ': ' : '') . 'mong đợi ' . var_export($expected, true) . ', nhận ' . var_export($actual, true));
    }
}

function ok(bool $cond, string $msg = 'điều kiện sai'): void
{
    T::$asserts++;
    if (!$cond) {
        throw new TestFail($msg);
    }
}

function near(float $expected, float $actual, float $tol, string $msg = ''): void
{
    T::$asserts++;
    if (abs($expected - $actual) > $tol) {
        throw new TestFail(($msg ? $msg . ': ' : '') . "mong đợi ≈ $expected, nhận $actual");
    }
}

/** @param class-string $class */
function throws(string $class, callable $fn, ?string $code = null): void
{
    T::$asserts++;
    try {
        $fn();
    } catch (Throwable $e) {
        if (!$e instanceof $class) {
            throw new TestFail('ném ' . get_class($e) . ' (' . $e->getMessage() . '), mong đợi ' . $class);
        }
        if ($code !== null && $e instanceof App\HttpException && $e->errorCode !== $code) {
            throw new TestFail("mã lỗi {$e->errorCode}, mong đợi $code");
        }
        return;
    }
    throw new TestFail('không ném lỗi, mong đợi ' . $class);
}

/** Đưa CSDL test lên bản migration mới nhất (gọi một lần trước khi chạy test). */
function ensure_schema(): void
{
    $r = App\Migrator::default()->run();
    if (!$r['ok']) {
        fwrite(STDERR, 'Không chạy được migration: ' . ($r['error'] ?? '') . "\n");
        exit(1);
    }
}

/** Xoá sạch dữ liệu CSDL test (trừ schema_migrations) và nạp lại dữ liệu mặc định. */
function fresh_db(): void
{
    $pdo = App\Db::pdo();
    if (App\Migrator::default()->pending()) {
        ensure_schema(); // test trước có thể để CSDL ở trạng thái "chờ cập nhật"
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach (App\Schema::tables($pdo) as $t) {
        if ($t !== 'schema_migrations') {
            $pdo->exec("TRUNCATE TABLE `$t`");
        }
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    $seed = (string) file_get_contents(APP_ROOT . '/database/seed.sql');
    foreach (array_filter(array_map('trim', explode(";\n", $seed))) as $sql) {
        $lines = array_filter(explode("\n", $sql), fn ($l) => !str_starts_with(trim($l), '--'));
        if ($stmt = trim(implode("\n", $lines), " \n;")) {
            $pdo->exec($stmt);
        }
    }
    // Dữ liệu mặc định do các migration sau nạp (danh mục sản phẩm…)
    foreach (glob(APP_ROOT . '/database/seeds/*.sql') ?: [] as $f) {
        foreach (App\Migrator::splitSql((string) file_get_contents($f)) as $stmt) {
            $pdo->exec($stmt);
        }
    }
    $set = ['bank_bin' => '970436', 'bank_account' => '1234567890', 'bank_name' => 'Vietcombank', 'bank_holder' => 'DAO VAN DUC', 'webhook_key' => 'k-test-123'];
    foreach ($set as $k => $v) {
        App\Settings::set($k, $v);
    }
    App\Settings::flush();
    App\Telegram::$sent = [];
    App\Clock::fix(new DateTimeImmutable('2026-12-10 10:00:00'));
}

/** Tạo ảnh JPEG để test. */
function make_jpeg(int $w, int $h, ?string $path = null): string
{
    $path ??= tempnam(sys_get_temp_dir(), 'img') . '.jpg';
    $im = imagecreatetruecolor($w, $h);
    for ($x = 0; $x < $w; $x += max(1, intdiv($w, 20))) {
        imagefilledrectangle($im, $x, 0, $x + intdiv($w, 40), $h, imagecolorallocate($im, ($x * 7) % 255, 90, 160));
    }
    imagejpeg($im, $path, 90);
    imagedestroy($im);
    return $path;
}

/** Tạo một đơn đã chốt (chờ tiền), trả về bản ghi đơn. */
function make_order(array $over = [], array $photoSizes = [[3000, 2000]]): array
{
    $o = App\Orders::createDraft($over['lang'] ?? 'vi');
    foreach ($photoSizes as [$w, $h]) {
        $tmp = make_jpeg($w, $h);
        App\Orders::addPhoto($o, App\Images::store($tmp), 'IMG_' . $w . '.jpg');
        @unlink($tmp);
    }
    $slots = App\Schedule::current(1);
    $in = $over + [
        'size_id' => 3, 'fit_mode' => 'fill', 'laminate' => false, 'photos' => [], 'method' => 'pickup',
        'slot' => $slots[0]['value'] ?? '', 'name' => 'Khách Test', 'phone' => '0905123456', 'note' => '',
    ];
    $r = App\Orders::submit(App\Orders::find((int) $o['id']), $in);
    if ($r['errors']) {
        throw new RuntimeException('make_order: ' . json_encode($r['errors']));
    }
    return $r['order'];
}
