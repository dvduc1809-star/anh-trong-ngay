<?php
declare(strict_types=1);

namespace App;

/**
 * Mã giảm giá (SPEC 1.6). validate() là hàm thuần (kiểm bật/tắt, ngày, lượt dùng, đơn đầu tiên);
 * số tiền giảm do Pricing::quote tính. Lượt dùng: mã gắn vào đơn đang giữ chỗ được tính là đã dùng (held);
 * đơn hết hạn / huỷ thì trả lượt (released); đơn trả tiền thì thành used.
 */
final class Coupons
{
    public const KINDS = ['percent' => 'Giảm %', 'amount' => 'Giảm số tiền', 'free_ship' => 'Miễn phí giao'];

    public static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9_\-]/', '', $code) ?? '');
    }

    public static function find(string $code): ?array
    {
        $code = self::normalize($code);
        return $code === '' ? null : Db::one('SELECT * FROM coupons WHERE code = ?', [$code]);
    }

    /**
     * @param array{now:string, total_uses:int, phone_uses:?int, phone_has_orders:?bool} $ctx
     *        phone_uses / phone_has_orders = null khi chưa biết số điện thoại (ô mã ở giỏ hàng, trước bước liên hệ)
     * @return ?string lý do không dùng được, null nếu dùng được
     */
    public static function validate(array $c, array $ctx): ?string
    {
        if ((int) $c['enabled'] !== 1) {
            return 'disabled';
        }
        if (!empty($c['starts_at']) && $ctx['now'] < $c['starts_at']) {
            return 'not_started';
        }
        if (!empty($c['ends_at']) && $ctx['now'] > $c['ends_at']) {
            return 'expired';
        }
        if ((int) $c['max_uses'] > 0 && $ctx['total_uses'] >= (int) $c['max_uses']) {
            return 'used_up';
        }
        if ($ctx['phone_uses'] !== null && (int) $c['max_per_phone'] > 0 && $ctx['phone_uses'] >= (int) $c['max_per_phone']) {
            return 'phone_limit';
        }
        if ((int) $c['first_order_only'] === 1 && $ctx['phone_has_orders'] === true) {
            return 'first_order_only';
        }
        return null;
    }

    /** Ngữ cảnh kiểm mã đọc từ CSDL. $excludeOrderId: bỏ qua lượt của chính đơn này (khi sửa đơn). */
    public static function context(array $c, ?string $phone, ?int $excludeOrderId = null): array
    {
        $ex = $excludeOrderId ?? 0;
        $total = (int) Db::value("SELECT COUNT(*) FROM coupon_uses WHERE coupon_id = ? AND status IN ('held','used') AND order_id <> ?", [$c['id'], $ex]);
        $phoneUses = null;
        $hasOrders = null;
        if ($phone !== null) {
            $phoneUses = (int) Db::value("SELECT COUNT(*) FROM coupon_uses WHERE coupon_id = ? AND phone = ? AND status IN ('held','used') AND order_id <> ?", [$c['id'], $phone, $ex]);
            $hasOrders = (bool) Db::value(
                "SELECT 1 FROM orders WHERE phone = ? AND id <> ? AND status IN ('paid','printing','printed','ready','shipping','done','review','pending','pending_cash') LIMIT 1",
                [$phone, $ex]
            );
        }
        return ['now' => Clock::sql(), 'total_uses' => $total, 'phone_uses' => $phoneUses, 'phone_has_orders' => $hasOrders];
    }

    /** Dạng mã đưa vào Pricing::quote. */
    public static function rules(array $c): array
    {
        return [
            'code' => (string) $c['code'], 'kind' => (string) $c['kind'], 'value' => (int) $c['value'], 'max_discount' => (int) $c['max_discount'],
            'min_subtotal' => (int) $c['min_subtotal'], 'product_types' => (string) $c['product_types'], 'size_ids' => (string) $c['size_ids'],
        ];
    }

    /** Ghi lượt dùng khi chốt đơn (gọi trong transaction, sau khi đã khoá dòng mã bằng FOR UPDATE). */
    public static function hold(int $couponId, int $orderId, string $phone, int $discount): void
    {
        $now = Clock::sql();
        Db::run(
            "INSERT INTO coupon_uses (coupon_id, order_id, phone, discount, status, created_at, updated_at) VALUES (?, ?, ?, ?, 'held', ?, ?)
             ON DUPLICATE KEY UPDATE coupon_id = VALUES(coupon_id), discount = VALUES(discount), status = 'held', updated_at = VALUES(updated_at)",
            [$couponId, $orderId, $phone, $discount, $now, $now]
        );
    }

    /** Đổi trạng thái lượt dùng của một đơn theo trạng thái đơn mới. */
    public static function onOrderStatus(int $orderId, string $status): void
    {
        $to = match (true) {
            in_array($status, ['expired', 'cancelled'], true) => 'released',
            in_array($status, ['paid', 'printing', 'printed', 'ready', 'shipping', 'done'], true) => 'used',
            in_array($status, ['pending', 'review', 'pending_cash'], true) => 'held',
            default => null,
        };
        if ($to !== null) {
            Db::run('UPDATE coupon_uses SET status = ?, updated_at = ? WHERE order_id = ?', [$to, Clock::sql(), $orderId]);
        }
    }

    /** Lượt dùng và doanh thu mang lại (đơn đã trả tiền) của từng mã — cho trang admin. */
    public static function stats(): array
    {
        $out = [];
        foreach (Db::all(
            "SELECT u.coupon_id, SUM(u.status IN ('held','used')) uses, SUM(u.status = 'used') used,
                    SUM(CASE WHEN u.status = 'used' THEN o.total ELSE 0 END) revenue, SUM(CASE WHEN u.status = 'used' THEN u.discount ELSE 0 END) given
             FROM coupon_uses u JOIN orders o ON o.id = u.order_id GROUP BY u.coupon_id"
        ) as $r) {
            $out[(int) $r['coupon_id']] = ['uses' => (int) $r['uses'], 'used' => (int) $r['used'], 'revenue' => (int) $r['revenue'], 'given' => (int) $r['given']];
        }
        return $out;
    }
}
