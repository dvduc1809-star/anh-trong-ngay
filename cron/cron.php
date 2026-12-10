<?php
// Chạy mỗi 5 phút qua cron của hosting:  php /đường/dẫn/cron/cron.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/src/bootstrap.php';

use App\Backup;
use App\Clock;
use App\Orders;
use App\RateLimit;

// CSDL chưa cập nhật lên bản mới (vừa tải code mới lên): chỉ đánh dấu cron còn sống, chờ chủ tiệm bấm "Cập nhật CSDL".
if (App\Migrator::isBehind()) {
    file_put_contents(App\Config::storage('logs') . '/cron.last', Clock::sql());
    echo "CSDL đang chờ cập nhật — bỏ qua lượt này.\n";
    exit(0);
}
$queued = App\Payments::processQueue();
$expired = Orders::expireStale();
$clean = Orders::cleanup();
RateLimit::purge();

// Sao lưu mỗi ngày một lần (lần chạy đầu tiên sau 02:00)
$marker = App\Config::storage('backups') . '/.last';
$today = Clock::now()->format('Y-m-d');
if ((int) Clock::now()->format('H') >= 2 && (!is_file($marker) || trim((string) file_get_contents($marker)) !== $today)) {
    $path = Backup::run();
    file_put_contents($marker, $today);
    echo 'backup ' . basename($path) . "\n";
}
file_put_contents(App\Config::storage('logs') . '/cron.last', Clock::sql());
echo sprintf("webhooks_from_queue=%d expired=%d drafts_removed=%d photo_sets_removed=%d\n", $queued, $expired, $clean['drafts'], $clean['photos']);
