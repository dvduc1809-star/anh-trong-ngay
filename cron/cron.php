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
// Thông báo (SPEC 10): báo "sắp hết hạn giữ chỗ", rồi gửi tin tới hạn (tối đa ~10 giây mỗi lượt), dọn nhật ký cũ.
$expiring = App\Notify::scanExpiring();
$notified = App\Notify::run($started + 10);
$notifyClean = App\Notify::cleanup();
// Hàng đợi việc nền (tạo file in…): làm tới ~50 giây mỗi lượt cho kịp cron 1 phút; việc lớn làm tiếp ở lượt sau.
// Agent in (SPEC 12.3, 10.2): tờ hết hạn thuê quay lại hàng đợi (có nhãn kiểm tra); báo agent mất kết nối trong giờ mở cửa
$leases = App\Agents::expireLeases();
$agentsOffline = App\Agents::checkOffline();
$jobs = App\Jobs::run($started + (float) (getenv('INANH_JOB_SECONDS') ?: 50));

// Sao lưu mỗi ngày một lần (lần chạy đầu tiên sau 02:00). Lỗi thì báo Telegram (SPEC 10.2) và thử lại ở lượt sau.
$marker = App\Config::storage('backups') . '/.last';
$today = Clock::now()->format('Y-m-d');
if ((int) Clock::now()->format('H') >= 2 && (!is_file($marker) || trim((string) file_get_contents($marker)) !== $today)) {
    try {
        $path = Backup::run();
        file_put_contents($marker, $today);
        echo 'backup ' . basename($path) . "\n";
    } catch (Throwable $e) {
        $failMarker = App\Config::storage('backups') . '/.failed';
        // Báo một lần mỗi ngày, không báo lại mỗi phút
        if (!is_file($failMarker) || trim((string) file_get_contents($failMarker)) !== $today) {
            App\ShopAlerts::backupFailed(get_class($e) . ': ' . $e->getMessage());
            file_put_contents($failMarker, $today);
        }
        App\Log::error('backup_failed', ['error' => $e->getMessage()]);
        echo 'backup FAILED: ' . $e->getMessage() . "\n";
    }
}
file_put_contents(App\Config::storage('logs') . '/cron.last', Clock::sql());
echo sprintf("webhooks_from_queue=%d expired=%d cash_released=%d drafts_removed=%d photo_sets_removed=%d id_photo_sets_removed=%d expiring_notices=%d notify_sent=%d notify_retry=%d notify_failed=%d notify_logs_removed=%d jobs_done=%d jobs_partial=%d jobs_failed=%d agent_leases_expired=%d agents_offline=%d%s\n",
    $queued, $expired, $cash, $clean['drafts'], $clean['photos'], $clean['id_photos'], $expiring, $notified['sent'], $notified['retry'], $notified['failed'], $notifyClean['logs'],
    $jobs['done'], $jobs['partial'], $jobs['failed'], $leases, $agentsOffline, $jobs['skipped'] ? ' (hàng đợi đang chạy ở lượt khác)' : '');
