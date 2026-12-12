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
use App\Controllers\AdminAgent;
use App\Controllers\AgentApi;
use App\Controllers\AdminCatalog;
use App\Controllers\AdminNotify;
use App\Controllers\AdminPrint;
use App\Controllers\AdminIdPhoto;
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
    ['GET', '#^/don/([0-9a-f]{32})/manifest\.webmanifest$#', [Site::class, 'trackManifest']],
    ['POST', '#^/tra-cuu$#', [Site::class, 'lookup']],
    ['POST', '#^/don/([0-9a-f]{32})/in-lai$#', [Site::class, 'reorder']],
    ['POST', '#^/chia-se$#', [Site::class, 'share']],
    ['GET', '#^/don/([0-9a-f]{32})/bien-nhan$#', [Site::class, 'receipt']],
    ['GET', '#^/don/([0-9a-f]{32})/bien-nhan\.pdf$#', [Site::class, 'receiptPdf']],
    ['GET', '#^/chinh-sach-rieng-tu$#', [Site::class, 'privacy']],
    ['GET', '#^/sitemap\.xml$#', [Site::class, 'sitemap']],
    ['GET', '#^/robots\.txt$#', [Site::class, 'robots']],

    ['GET', '#^/api/slots$#', [Api::class, 'slots']],
    ['POST', '#^/api/drafts$#', [Api::class, 'createDraft']],
    ['GET', '#^/api/drafts/([0-9a-f]{32})$#', [Api::class, 'getDraft']],
    ['POST', '#^/api/drafts/([0-9a-f]{32})/photos$#', [Api::class, 'upload']],
    ['DELETE', '#^/api/drafts/([0-9a-f]{32})/photos/(\d+)$#', [Api::class, 'deletePhoto']],
    ['GET', '#^/api/drafts/([0-9a-f]{32})/photos/(\d+)/file$#', [Api::class, 'photoFile']],
    ['POST', '#^/api/drafts/([0-9a-f]{32})/id-photos$#', [Api::class, 'uploadId']],
    ['POST', '#^/api/drafts/([0-9a-f]{32})/quote$#', [Api::class, 'quote']],
    ['POST', '#^/api/drafts/([0-9a-f]{32})/caption-check$#', [Api::class, 'captionCheck']],

    ['POST', '#^/api/drafts/([0-9a-f]{32})/preview$#', [Api::class, 'preview']],
    ['POST', '#^/api/drafts/([0-9a-f]{32})/submit$#', [Api::class, 'submit']],
    ['GET', '#^/api/orders/([0-9a-f]{32})$#', [Api::class, 'status']],
    ['POST', '#^/api/orders/([0-9a-f]{32})/push$#', [Api::class, 'pushSubscribe']],
    ['DELETE', '#^/api/orders/([0-9a-f]{32})/push$#', [Api::class, 'pushUnsubscribe']],
    ['GET', '#^/api/thumb/([0-9a-f]{32})/(\d+)$#', [Api::class, 'thumb']],
    ['POST', '#^/api/webhook/sepay$#', [Api::class, 'webhook']],

    // Agent in tự động (SPEC 12.2): Bearer token, chỉ HTTPS
    ['POST', '#^/api/agent/pair$#', [AgentApi::class, 'pair']],
    ['GET', '#^/api/agent/config$#', [AgentApi::class, 'config']],
    ['POST', '#^/api/agent/poll$#', [AgentApi::class, 'poll']],
    ['POST', '#^/api/agent/claim$#', [AgentApi::class, 'claim']],
    ['GET', '#^/api/agent/sheets/(\d+)\.pdf$#', [AgentApi::class, 'sheetPdf']],
    ['POST', '#^/api/agent/sheets/(\d+)/result$#', [AgentApi::class, 'result']],
    ['POST', '#^/api/agent/sheets/(\d+)/release$#', [AgentApi::class, 'release']],
    ['GET', '#^/api/agent/calibration\.pdf$#', [AgentApi::class, 'calibration']],
    ['GET', '#^/api/agent/backup$#', [AgentApi::class, 'backupInfo']],
    ['GET', '#^/api/agent/backup/(db-\d{8}-\d{6}\.sql\.gz)$#', [AgentApi::class, 'backupFile']],
    ['GET', '#^/api/agent/release$#', [AgentApi::class, 'releaseInfo']],
    ['GET', '#^/api/agent/release/file$#', [AgentApi::class, 'releaseFile']],

    ['GET', '#^/admin/login$#', [Admin::class, 'loginForm']],
    ['POST', '#^/admin/login$#', [Admin::class, 'login']],
    ['POST', '#^/admin/logout$#', [Admin::class, 'logout']],
    ['GET', '#^/admin$#', [Admin::class, 'orders']],
    ['GET', '#^/admin/api/don$#', [Admin::class, 'ordersLive']],
    ['POST', '#^/admin/canh-bao$#', [Admin::class, 'saveAlertPrefs']],
    ['GET', '#^/admin/don/(\d+)$#', [Admin::class, 'order']],
    ['POST', '#^/admin/don/(\d+)/trang-thai$#', [Admin::class, 'setStatus']],
    ['GET', '#^/admin/don/(\d+)/zip$#', [Admin::class, 'zip']],
    ['POST', '#^/admin/don/(\d+)/sua$#', [Admin::class, 'editOrder']],
    ['POST', '#^/admin/don/(\d+)/hoan-tien$#', [Admin::class, 'refund']],
    ['GET', '#^/admin/don/(\d+)/file-in\.pdf$#', [AdminPrint::class, 'orderPdf']],
    ['POST', '#^/admin/don/(\d+)/file-in$#', [AdminPrint::class, 'buildOrder']],
    ['POST', '#^/admin/don/(\d+)/in-lai$#', [AdminPrint::class, 'reprintItem']],
    ['GET', '#^/admin/to/(\d+)\.pdf$#', [AdminPrint::class, 'sheetPdf']],
    ['GET', '#^/admin/to/(\d+)\.png$#', [AdminPrint::class, 'sheetPreview']],
    ['POST', '#^/admin/to/(\d+)$#', [AdminPrint::class, 'sheetAction']],
    ['GET', '#^/admin/thiet-bi-in$#', [AdminAgent::class, 'page']],
    ['POST', '#^/admin/thiet-bi-in$#', [AdminAgent::class, 'save']],
    ['GET', '#^/admin/may-in$#', [AdminPrint::class, 'printers']],
    ['POST', '#^/admin/may-in$#', [AdminPrint::class, 'savePrinter']],
    ['GET', '#^/admin/may-in/(\d+)/canh-chinh\.pdf$#', [AdminPrint::class, 'calibrationPdf']],
    ['POST', '#^/admin/may-in/(\d+)/canh-chinh$#', [AdminPrint::class, 'saveCalibration']],
    ['GET', '#^/admin/san-pham$#', [AdminCatalog::class, 'catalog']],
    ['POST', '#^/admin/san-pham$#', [AdminCatalog::class, 'saveCatalog']],
    ['GET', '#^/admin/khuyen-mai$#', [AdminCatalog::class, 'coupons']],
    ['POST', '#^/admin/khuyen-mai$#', [AdminCatalog::class, 'saveCoupon']],
    ['GET', '#^/admin/anh/(\d+)$#', [Admin::class, 'photo']],
    ['GET', '#^/admin/dong/(\d+)/xem-truoc$#', [Admin::class, 'linePreview']],
    ['GET', '#^/admin/dong/(\d+)/anh-the$#', [AdminIdPhoto::class, 'tool']],
    ['POST', '#^/admin/dong/(\d+)/anh-the$#', [AdminIdPhoto::class, 'save']],
    ['GET', '#^/admin/cai-dat$#', [Admin::class, 'settings']],
    ['POST', '#^/admin/cai-dat$#', [Admin::class, 'saveSettings']],
    ['GET', '#^/admin/thong-bao$#', [AdminNotify::class, 'page']],
    ['POST', '#^/admin/thong-bao$#', [AdminNotify::class, 'save']],
    ['POST', '#^/admin/thong-bao/gui-thu$#', [AdminNotify::class, 'test']],
    ['GET', '#^/admin/cap-nhat-csdl$#', [Admin::class, 'migrateForm']],
    ['POST', '#^/admin/cap-nhat-csdl$#', [Admin::class, 'migrate']],
];

$method = Http::method();
$path = Http::path();
$isApi = str_starts_with($path, '/api/');

// Code mới đã tải lên nhưng CSDL chưa cập nhật: trang khách báo bảo trì, admin được dẫn tới nút "Cập nhật CSDL".
// Webhook ngân hàng vẫn nhận (được cất vào hàng đợi, xử lý sau khi cập nhật).
if (App\Migrator::isBehind() && $path !== '/api/webhook/sepay') {
    if (str_starts_with($path, '/admin')) {
        if (!in_array($path, ['/admin/login', '/admin/logout', '/admin/cap-nhat-csdl'], true)) {
            Http::redirect('/admin/cap-nhat-csdl');
        }
    } elseif ($isApi) {
        header('Retry-After: 300');
        Http::json(['ok' => false, 'error' => 'maintenance'], 503);
    } else {
        I18n::detect();
        header('Retry-After: 300');
        View::send('maintenance', [], 503, null);
    }
}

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
            // Mọi handler đều kết thúc bằng exit (kiểu never); dòng này giữ an toàn nếu sau này có handler quên exit.
            // @phpstan-ignore deadCode.unreachable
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
    if ($e->status === 403 && str_starts_with($path, '/admin')) {
        I18n::use('vi');
        View::send('admin/forbidden', ['title' => 'Không có quyền', 'user' => App\Auth::user(), 'flash' => null], 403, 'admin/layout');
    }
    I18n::detect();
    View::send('error', ['title' => t('err.not_found_title'), 'status' => $e->status, 'noindex' => true], $e->status);
}
