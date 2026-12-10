<?php
declare(strict_types=1);

putenv('INANH_CONFIG=' . __DIR__ . '/../config.test.php');
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/lib.php';
restore_error_handler();
set_error_handler(function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false;
    }
    throw new ErrorException($str, 0, $no, $file, $line);
});

ensure_schema();
$filter = $argv[1] ?? '';
$files = glob(__DIR__ . '/{Unit,Http}/*Test.php', GLOB_BRACE) ?: [];
$server = null;
$needHttp = (bool) array_filter($files, fn ($f) => str_contains($f, '/Http/') && ($filter === '' || stripos(basename($f), $filter) !== false));
if ($needHttp) {
    $env = ['INANH_CONFIG' => __DIR__ . '/../config.test.php', 'INANH_FAKE_NOW' => '2026-12-10 10:00:00', 'PATH' => getenv('PATH')];
    foreach (['INANH_DB_DSN', 'INANH_DB_USER', 'INANH_DB_PASS'] as $k) {
        if (getenv($k) !== false) {
            $env[$k] = getenv($k); // CI đặt tài khoản CSDL qua biến môi trường
        }
    }
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:8090', '-t', APP_ROOT . '/public', APP_ROOT . '/public/index.php'], [1 => ['file', '/tmp/inanh-test-server.log', 'a'], 2 => ['file', '/tmp/inanh-test-server.log', 'a']], $pipes, APP_ROOT, $env);
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', 8090); $i++) {
        usleep(100000);
    }
}
register_shutdown_function(function () use (&$server) {
    if ($server) {
        proc_terminate($server);
    }
});
$pass = $fail = 0;
$failures = [];
$t0 = microtime(true);
foreach ($files as $file) {
    if ($filter !== '' && stripos(basename($file), $filter) === false) {
        continue;
    }
    T::$tests = [];
    require $file;
    $suite = basename($file, '.php');
    foreach (T::$tests as [$name, $fn]) {
        fresh_db();
        try {
            $fn();
            $pass++;
            echo '.';
        } catch (Throwable $e) {
            $fail++;
            echo 'F';
            $where = $e instanceof TestFail ? '' : ' [' . get_class($e) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ']';
            $failures[] = "$suite › $name\n    " . $e->getMessage() . $where;
        }
    }
}
App\Clock::fix(null);
printf("\n\n%d test đạt, %d lỗi, %d phép kiểm · %.1fs\n", $pass, $fail, T::$asserts, microtime(true) - $t0);
foreach ($failures as $f) {
    echo "\n✗ $f\n";
}
exit($fail ? 1 : 0);
