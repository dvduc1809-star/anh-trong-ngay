<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

spl_autoload_register(function (string $class): void {
    if (strncmp($class, 'App\\', 4) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

$configFile = getenv('INANH_CONFIG') ?: APP_ROOT . '/config.php';
if (!is_file($configFile)) {
    http_response_code(500);
    exit('Thiếu file config.php — xem README.');
}
App\Config::load(require $configFile);
require __DIR__ . '/helpers.php';

date_default_timezone_set(App\Config::get('timezone', 'Asia/Ho_Chi_Minh'));
mb_internal_encoding('UTF-8');

foreach (['uploads', 'print', 'logs', 'thumbs'] as $dir) {
    $p = App\Config::storage($dir);
    if (!is_dir($p)) {
        @mkdir($p, 0750, true);
    }
}

set_exception_handler(function (Throwable $e): void {
    App\Log::error('uncaught', ['msg' => $e->getMessage(), 'file' => $e->getFile() . ':' . $e->getLine()]);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, (string) $e . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    $isApi = str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/');
    if ($isApi) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'server_error'], JSON_UNESCAPED_UNICODE);
    } else {
        echo App\Config::isDev() ? '<pre>' . htmlspecialchars((string) $e) . '</pre>' : 'Có lỗi xảy ra, vui lòng thử lại sau ít phút.';
    }
});
set_error_handler(function (int $no, string $str, string $file, int $line): bool {
    if (!(error_reporting() & $no)) {
        return false;
    }
    throw new ErrorException($str, 0, $no, $file, $line);
});
