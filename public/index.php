<?php
declare(strict_types=1);

// Khi chạy bằng "php -S" (máy dev / test), trả thẳng file tĩnh.
if (PHP_SAPI === 'cli-server') {
    $f = __DIR__ . parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($f !== __DIR__ . '/' && is_file($f) && !str_ends_with($f, '.php')) {
        return false;
    }
}

// Nếu thư mục public được đặt riêng (vd. public_html), tạo file app-path.php trả về đường dẫn thư mục gốc của web.
define('PUBLIC_ROOT', __DIR__);
$appRoot = is_file(__DIR__ . '/app-path.php') ? (string) require __DIR__ . '/app-path.php' : dirname(__DIR__);
require $appRoot . '/src/bootstrap.php';

use App\Controllers\Admin;
use App\Controllers\Api;
use App\Controllers\Site;
use App\Http;
use App\HttpException;
use App\I18n;
use App\View;

Http::securityHeaders();

$routes = [
    ['GET', '#^/$#', [Site::class, 'home']],
    ['GET', '#^/dat-in$#', [Site::class, 'order']],
    ['GET', '#^/don/([0-9a-f]{32})$#', [Site::class, 'track']],
    ['POST', '#^/tra-cuu$#', [Site::class, 'lookup']],

    ['GET', '#^/api/slots$#', [Api::class, 'slots']],
    ['POST', '#^/api/drafts$#', [Api::class, 'createDraft']],
    ['GET', '#^/api/drafts/([0-9a-f]{32})$#', [Api::class, 'getDraft']],
    ['POST', '#^/api/drafts/([0-9a-f]{32})/photos$#', [Api::class, 'upload']],
    ['DELETE', '#^/api/drafts/([0-9a-f]{32})/photos/(\d+)$#', [Api::class, 'deletePhoto']],
    ['POST', '#^/api/drafts/([0-9a-f]{32})/submit$#', [Api::class, 'submit']],
    ['GET', '#^/api/orders/([0-9a-f]{32})$#', [Api::class, 'status']],
    ['GET', '#^/api/thumb/([0-9a-f]{32})/(\d+)$#', [Api::class, 'thumb']],
    ['POST', '#^/api/webhook/sepay$#', [Api::class, 'webhook']],

    ['GET', '#^/admin/login$#', [Admin::class, 'loginForm']],
    ['POST', '#^/admin/login$#', [Admin::class, 'login']],
    ['POST', '#^/admin/logout$#', [Admin::class, 'logout']],
    ['GET', '#^/admin$#', [Admin::class, 'orders']],
    ['GET', '#^/admin/don/(\d+)$#', [Admin::class, 'order']],
    ['POST', '#^/admin/don/(\d+)/trang-thai$#', [Admin::class, 'setStatus']],
    ['GET', '#^/admin/don/(\d+)/zip$#', [Admin::class, 'zip']],
    ['GET', '#^/admin/anh/(\d+)$#', [Admin::class, 'photo']],
    ['GET', '#^/admin/cai-dat$#', [Admin::class, 'settings']],
    ['POST', '#^/admin/cai-dat$#', [Admin::class, 'saveSettings']],
    ['POST', '#^/admin/telegram-test$#', [Admin::class, 'telegramTest']],
];

$method = Http::method();
$path = Http::path();
$isApi = str_starts_with($path, '/api/');

try {
    $allowed = [];
    foreach ($routes as [$m, $re, $handler]) {
        if (preg_match($re, $path, $mm)) {
            if ($m !== $method) {
                $allowed[] = $m;
                continue;
            }
            array_shift($mm);
            $handler(...$mm);
            exit;
        }
    }
    if ($allowed) {
        header('Allow: ' . implode(', ', $allowed));
        throw new HttpException(405, 'method_not_allowed');
    }
    throw new HttpException(404, 'not_found');
} catch (HttpException $e) {
    if ($isApi) {
        Http::json(['ok' => false, 'error' => $e->errorCode], $e->status);
    }
    if ($e->status === 419) {
        Http::redirect('/admin');
    }
    I18n::detect();
    View::send('error', ['title' => t('err.not_found_title'), 'status' => $e->status], $e->status);
}
