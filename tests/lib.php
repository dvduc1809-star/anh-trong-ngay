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
    App\Seed::defaults($pdo);
    $set = ['bank_bin' => '970436', 'bank_account' => '1234567890', 'bank_name' => 'Vietcombank', 'bank_holder' => 'DAO VAN DUC', 'webhook_key' => 'k-test-123'];
    foreach ($set as $k => $v) {
        App\Settings::set($k, $v);
    }
    App\Settings::flush();
    App\Catalog::flush();
    App\Telegram::$sent = [];
    App\HttpClient::$fake = null;
    App\HttpClient::$log = [];
    App\Notify::$drivers = null;
    App\Clock::fix(new DateTimeImmutable('2026-12-10 10:00:00'));
    // Mã số đơn bắt đầu lại từ 1 sau mỗi lần xoá bảng: xoá file in cũ để test sau không dùng nhầm tệp của test trước
    foreach (glob(App\Config::storage('print') . '/*', GLOB_ONLYDIR) ?: [] as $d) {
        App\Orders::removePrintDir((int) basename($d));
    }
    App\Jobs::$handlers = [];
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

/**
 * Dòng mặc định cho các ảnh của đơn: mỗi ảnh 1 tấm khổ $sizeId (3 = 10×15), in tràn.
 * @return list<array>
 */
function lines_for(int $orderId, int $sizeId = 3, int $qty = 1, array $addons = []): array
{
    return array_map(fn ($p) => ['photo_id' => (int) $p['id'], 'size_id' => $sizeId, 'qty' => $qty, 'addons' => $addons, 'fit' => 'fill'], App\Orders::photos($orderId));
}

/** Id của tuỳ chọn "ép plastic". */
function laminate_id(): int
{
    return (int) App\Db::value("SELECT id FROM addons WHERE code = 'laminate'");
}

/**
 * Tạo một đơn đã chốt (chờ tiền), trả về bản ghi đơn.
 * $over['lines'] có thể là mảng dòng hoặc hàm nhận danh sách ảnh và trả về mảng dòng.
 */
function make_order(array $over = [], array $photoSizes = [[3000, 2000]]): array
{
    $o = App\Orders::createDraft($over['lang'] ?? 'vi');
    foreach ($photoSizes as [$w, $h]) {
        $tmp = make_jpeg($w, $h);
        App\Orders::addPhoto($o, App\Images::store($tmp), 'IMG_' . $w . '.jpg');
        @unlink($tmp);
    }
    $lines = $over['lines'] ?? lines_for((int) $o['id']);
    if (is_callable($lines)) {
        $lines = $lines(App\Orders::photos((int) $o['id']));
    }
    $slots = App\Schedule::current(1);
    $in = ['lines' => $lines] + $over + [
        'coupon' => '', 'method' => 'pickup', 'slot' => $slots[0]['value'] ?? '', 'name' => 'Khách Test', 'phone' => '0905123456', 'note' => '',
    ];
    $r = App\Orders::submit(App\Orders::find((int) $o['id']), $in);
    if ($r['errors']) {
        throw new RuntimeException('make_order: ' . json_encode($r['errors']));
    }
    return $r['order'];
}

/**
 * Bật một kênh thông báo với cấu hình giả (giai đoạn 8). Không gọi mạng: test luôn đặt HttpClient::$fake.
 * @param array<string,string> $over
 */
function enable_channel(string $ch, array $over = []): void
{
    $cfg = match ($ch) {
        'sms' => ['sms_provider' => 'esms', 'sms_brandname' => 'ANHTRONGNGAY'],
        'zns' => ['zns_app_id' => '1234567890'],
        'email' => ['smtp_host' => '127.0.0.1', 'smtp_port' => '2525', 'smtp_security' => 'none', 'smtp_from' => 'tiem@example.vn', 'smtp_from_name' => 'Ảnh Trong Ngày'],
        'webpush' => [],
        'telegram' => ['telegram_chat_id' => '111111'],
        default => [],
    };
    $secrets = match ($ch) {
        'sms' => ['sms_api_key' => 'K-API', 'sms_secret_key' => 'K-SECRET'],
        'zns' => ['zns_access_token' => 'tok-1', 'zns_refresh_token' => 'ref-1', 'zns_secret' => 'app-secret'],
        'telegram' => ['telegram_token' => '123:ABC'],
        default => [],
    };
    if ($ch === 'webpush') {
        $k = App\Channels\WebPush::generateKeys();
        $cfg['vapid_public'] = $k['public'];
        $cfg['vapid_subject'] = 'mailto:tiem@example.vn';
        $secrets['vapid_private'] = $k['private'];
    }
    foreach ($over + $cfg as $k => $v) {
        App\Settings::set($k, $v);
    }
    foreach ($secrets as $k => $v) {
        App\Settings::setSecret($k, $v);
    }
    if ($ch !== 'telegram') {
        App\Settings::set('notify_' . $ch, '1');
    }
    App\Settings::flush();
}
