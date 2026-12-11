<?php
// Chạy mỗi phút (tối thiểu 5 phút) qua cron của hosting:  php /đường/dẫn/cron/cron.php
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
$started = microtime(true);
$queued = App\Payments::processQueue();
$expired = Orders::expireStale();
$cash = App\Cash::releaseDue(); // đơn trả tiền mặt tới giờ in (SPEC 3.8)
$clean = Orders::cleanup();
RateLimit::purge();
// Hàng đợi việc nền (tạo file in…): làm tới ~50 giây mỗi lượt cho kịp cron 1 phút; việc lớn làm tiếp ở lượt sau.
$jobs = App\Jobs::run($started + (float) (getenv('INANH_JOB_SECONDS') ?: 50));

// Sao lưu mỗi ngày một lần (lần chạy đầu tiên sau 02:00)
$marker = App\Config::storage('backups') . '/.last';
$today = Clock::now()->format('Y-m-d');
if ((int) Clock::now()->format('H') >= 2 && (!is_file($marker) || trim((string) file_get_contents($marker)) !== $today)) {
    $path = Backup::run();
    file_put_contents($marker, $today);
    echo 'backup ' . basename($path) . "\n";
}
file_put_contents(App\Config::storage('logs') . '/cron.last', Clock::sql());
echo sprintf("webhooks_from_queue=%d expired=%d cash_released=%d drafts_removed=%d photo_sets_removed=%d id_photo_sets_removed=%d jobs_done=%d jobs_partial=%d jobs_failed=%d%s\n",
    $queued, $expired, $cash, $clean['drafts'], $clean['photos'], $clean['id_photos'], $jobs['done'], $jobs['partial'], $jobs['failed'], $jobs['skipped'] ? ' (hàng đợi đang chạy ở lượt khác)' : '');
