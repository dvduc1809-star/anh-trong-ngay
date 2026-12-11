<?php
declare(strict_types=1);

namespace App;

/**
 * Trả tiền mặt khi nhận tại tiệm (SPEC 3.8). Mặc định TẮT (cài đặt cash_enabled).
 *
 * Luồng: khách chọn "Trả tiền mặt" → đơn sang pending_cash (không hết hạn giữ chỗ, vẫn tính công suất).
 * Giờ bắt đầu in (orders.print_after) theo cash_print_policy:
 *   print_now          in ngay khi đặt;
 *   print_before_slot  chỉ in trước giờ hẹn cash_print_before_min phút (cron gọi releaseDue()).
 * Khách tới nhận và trả tiền: nhân viên bấm "Đã nhận tiền mặt & giao ảnh" (pending_cash → done) hoặc
 * "Khách đã trả tiền mặt" (pending_cash → paid, in tiếp như đơn chuyển khoản).
 * Quá giờ hẹn cash_noshow_hours giờ mà khách không tới: admin bấm "Không tới nhận" → huỷ đơn và tắt quyền trả
 * tiền mặt của số điện thoại đó (bảng cash_blocks; chủ tiệm bỏ chặn được trong Cài đặt).
 */
final class Cash
{
    public const POLICIES = ['print_now', 'print_before_slot'];

    public static function enabled(): bool
    {
        return Settings::get('cash_enabled') === '1';
    }

    public static function maxTotal(): int
    {
        return max(0, Settings::int('cash_max_total'));
    }

    public static function isBlocked(?string $phone): bool
    {
        return $phone !== null && $phone !== '' && Db::value('SELECT 1 FROM cash_blocks WHERE phone = ?', [$phone]) !== null;
    }

    /**
     * Có được trả tiền mặt không (hàm thuần). null = được; ngược lại là lý do:
     * disabled | method (chỉ đơn nhận tại tiệm) | over_max (vượt cash_max_total) | blocked (số đã bỏ đơn tiền mặt).
     */
    public static function check(bool $enabled, string $method, int $total, int $max, bool $blocked): ?string
    {
        return match (true) {
            !$enabled => 'disabled',
            $method !== 'pickup' => 'method',
            $total > $max => 'over_max',
            $blocked => 'blocked',
            default => null,
        };
    }

    public static function eligible(string $method, int $total, ?string $phone): ?string
    {
        return self::check(self::enabled(), $method, $total, self::maxTotal(), self::isBlocked($phone));
    }

    /** Giờ bắt đầu in của đơn tiền mặt mới (hàm thuần). */
    public static function printAfter(string $policy, int $beforeMin, \DateTimeImmutable $now, \DateTimeImmutable $slot): \DateTimeImmutable
    {
        if ($policy !== 'print_before_slot') {
            return $now;
        }
        $at = $slot->modify('-' . max(0, $beforeMin) . ' minutes');
        return $at < $now ? $now : $at;
    }

    public static function policy(): string
    {
        $p = Settings::get('cash_print_policy');
        return in_array($p, self::POLICIES, true) ? $p : 'print_now';
    }

    /** Đã quá giờ hẹn N giờ mà khách chưa tới (hàm thuần). */
    public static function noShowDue(array $o, \DateTimeImmutable $now, int $hours): bool
    {
        return $o['status'] === 'pending_cash' && $o['slot_at'] !== null
            && $now >= (new \DateTimeImmutable((string) $o['slot_at']))->modify('+' . max(0, $hours) . ' hours');
    }

    /** Cron: đơn tiền mặt tới giờ in → xếp việc tạo file in. Trả số đơn đã xếp. */
    public static function releaseDue(): int
    {
        $rows = Db::all(
            "SELECT id FROM orders WHERE status = 'pending_cash' AND print_after IS NOT NULL AND print_after <= ? AND print_state IN ('', 'error')",
            [Clock::sql()]
        );
        foreach ($rows as $r) {
            self::release((int) $r['id']);
        }
        return count($rows);
    }

    public static function release(int $orderId): void
    {
        PrintFiles::enqueue($orderId);
        Orders::event($orderId, 'pending_cash', 'pending_cash', 'hệ thống', 'Bắt đầu tạo file in (đơn trả tiền mặt)');
    }

    /** Nhận tiền mặt và giao ảnh luôn (pending_cash → done). */
    public static function collect(int $orderId, string $actor): array
    {
        $o = Orders::find($orderId);
        if ($o === null || $o['status'] !== 'pending_cash') {
            throw new HttpException(409, 'bad_transition');
        }
        return Orders::transition($orderId, 'done', $actor, 'Đã nhận ' . I18n::vnd((int) $o['total']) . ' tiền mặt, khách nhận ảnh',
            ['paid_amount' => (int) $o['total'], 'paid_at' => Clock::sql()]);
    }

    /** Khách không tới nhận: huỷ đơn, tắt quyền trả tiền mặt của số điện thoại. */
    public static function noShow(int $orderId, string $actor): array
    {
        $o = Orders::find($orderId);
        if ($o === null || $o['status'] !== 'pending_cash') {
            throw new HttpException(409, 'bad_transition');
        }
        return Db::tx(function () use ($o, $orderId, $actor): array {
            $after = Orders::transition($orderId, 'cancelled', $actor, 'Khách không tới nhận (đơn trả tiền mặt) — tắt trả tiền mặt cho số này');
            Db::run('INSERT IGNORE INTO cash_blocks (phone, order_id, reason, created_by, created_at) VALUES (?, ?, ?, ?, ?)', [
                (string) $o['phone'], $orderId, 'Không tới nhận đơn ' . Orders::displayCode($o['code']), mb_substr($actor, 0, 60), Clock::sql(),
            ]);
            return $after;
        });
    }

    /** @return list<array<string, mixed>> */
    public static function blocks(): array
    {
        return Db::all('SELECT b.*, o.code FROM cash_blocks b LEFT JOIN orders o ON o.id = b.order_id ORDER BY b.created_at DESC');
    }

    public static function unblock(string $phone): void
    {
        Db::run('DELETE FROM cash_blocks WHERE phone = ?', [$phone]);
    }
}
