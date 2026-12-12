<?php
declare(strict_types=1);

namespace App;

/**
 * Cảnh báo cho tiệm qua Telegram (SPEC 10.2), ngoài các tin đơn mới / tiền vào chưa khớp đã có:
 * tờ in lỗi, tạo file in lỗi, cron không chạy, sao lưu lỗi.
 * Số điện thoại khách không có trong các tin này (SPEC 14).
 */
final class ShopAlerts
{
    /** Cron coi là "không chạy" khi lần chạy cuối cũ hơn ngần này (giây). */
    public const CRON_STALE = 900;
    /** Không nhắc lại cảnh báo cron trong khoảng này (giây). */
    public const CRON_REPEAT = 3 * 3600;

    public static function printFileError(array $o, string $msg): void
    {
        Telegram::send(sprintf("⚠ Tạo file in lỗi — đơn %s\n%s\nVào trang đơn để tạo lại hoặc xem chi tiết.", Orders::displayCode($o['code']), mb_substr($msg, 0, 300)));
    }

    public static function sheetFailed(array $o, string $sheetName, string $error): void
    {
        Telegram::send(sprintf("⚠ Tờ in lỗi — đơn %s, tờ %s\n%s", Orders::displayCode($o['code']), $sheetName, $error !== '' ? mb_substr($error, 0, 300) : 'không rõ lý do'));
    }

    public static function backupFailed(string $msg): void
    {
        Telegram::send("⚠ Sao lưu CSDL hằng đêm bị lỗi:\n" . mb_substr($msg, 0, 300) . "\nVào Cài đặt › Kiểm tra hệ thống để xem.");
    }

    // ---- agent in (giai đoạn 9, SPEC 10.2, 12.3)

    public static function agentOffline(string $agent, string $lastSeen, \DateTimeImmutable $now): void
    {
        Telegram::send(sprintf("⚠ Agent in \"%s\" mất kết nối từ %s (đã %d phút) trong giờ mở cửa.\nKiểm tra máy tính quầy: còn bật, còn mạng, agent còn chạy (biểu tượng ở khay hệ thống).",
            $agent, date('H:i', (int) strtotime($lastSeen)), intdiv($now->getTimestamp() - (int) strtotime($lastSeen), 60)));
    }

    public static function agentBack(string $agent): void
    {
        Telegram::send(sprintf('✅ Agent in "%s" đã kết nối lại.', $agent));
    }

    public static function mediaWaiting(string $agent, int $n, string $media): void
    {
        Telegram::send(sprintf("🖨 Có %d tờ %s chờ in — đổi giấy trên máy in rồi chọn \"%s\" và bấm Tiếp tục trên agent \"%s\".", $n, $media, $media, $agent));
    }

    public static function leaseExpired(array $o, string $sheetName, string $agent): void
    {
        Telegram::send(sprintf("⚠ Agent \"%s\" không báo kết quả tờ %s của đơn %s trước khi hết hạn.\nCó thể đã in một phần — kiểm tra máy in trước khi in lại (trang đơn › Tờ in A4).",
            $agent, $sheetName, Orders::displayCode($o['code'])));
    }

    /** Lần chạy cuối của cron ('' nếu chưa chạy lần nào). */
    public static function cronLast(): string
    {
        $f = Config::storage('logs') . '/cron.last';
        return is_file($f) ? trim((string) file_get_contents($f)) : '';
    }

    /**
     * Hàm thuần: có nên báo "cron không chạy" không.
     * Cron chưa chạy lần nào (web vừa cài) thì không báo — Kiểm tra hệ thống đã hiện việc cần làm.
     */
    public static function cronStaleDue(string $last, string $lastAlert, \DateTimeImmutable $now): bool
    {
        if ($last === '' || strtotime($last) === false) {
            return false;
        }
        if ($now->getTimestamp() - (int) strtotime($last) < self::CRON_STALE) {
            return false;
        }
        return $lastAlert === '' || $now->getTimestamp() - (int) strtotime($lastAlert) >= self::CRON_REPEAT;
    }

    /** Gọi từ trang admin (mỗi lần tự làm mới): cron không chạy là đơn không hết hạn, file in không được tạo, tin không được gửi. */
    public static function checkCron(): bool
    {
        $last = self::cronLast();
        $now = Clock::now();
        if (!self::cronStaleDue($last, Settings::get('alert_cron_at'), $now)) {
            return false;
        }
        Settings::set('alert_cron_at', Clock::sql($now));
        Telegram::send(sprintf("⚠ Cron không chạy từ %s (đã %d phút).\nĐơn quá hạn không tự huỷ, file in và thông báo không được gửi. Kiểm tra Cron Jobs trên hosting.",
            date('H:i d/m', (int) strtotime($last)), intdiv($now->getTimestamp() - (int) strtotime($last), 60)));
        return true;
    }
}
