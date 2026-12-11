<?php
declare(strict_types=1);

namespace App;

/**
 * Mã giảm giá (SPEC 1.6). Lượt dùng = số đơn đang gắn mã mà chưa hết hạn / chưa huỷ:
 * đơn giữ chỗ được tính là đã dùng, đơn hết hạn hoặc bị huỷ tự trả lượt (không cần bộ đếm riêng).
 */
final class Coupons
{
    public const KINDS = ['percent', 'amount', 'free_ship'];

    /** Trạng thái đơn KHÔNG giữ lượt dùng mã. */
    private const RELEASED = "('draft','expired','cancelled')";

    public static function normalize(string $code): string
    {
        return mb_substr(strtoupper(preg_replace('/[^A-Za-z0-9_\-]/', '', $code) ?? ''), 0, 32);
    }

    public static function find(string $code, bool $lock = false): ?array
    {
        $code = self::normalize($code);
        return $code === '' ? null : Db::one('SELECT * FROM coupons WHERE code = ?' . ($lock ? ' FOR UPDATE' : ''), [$code]);
    }

    /** Dạng dùng cho App\Pricing::compute. */
    public static function forPricing(array $c): array
    {
        return [
            'kind' => (string) $c['kind'],
            'value' => (int) $c['value'],
            'max_discount' => (int) $c['max_discount'],
            'types' => Catalog::csv((string) $c['types']),
            'sizes' => array_map('intval', Catalog::csv((string) $c['size_ids'])),
        ];
    }

    public static function usedCount(int $couponId, ?int $exceptOrder = null): int
    {
        return (int) Db::value(
            'SELECT COUNT(*) FROM orders WHERE coupon_id = ? AND status NOT IN ' . self::RELEASED . ' AND id <> ?',
            [$couponId, $exceptOrder ?? 0]
        );
    }

    public static function phoneCount(int $couponId, string $phone, ?int $exceptOrder = null): int
    {
        return (int) Db::value(
            'SELECT COUNT(*) FROM orders WHERE coupon_id = ? AND phone = ? AND status NOT IN ' . self::RELEASED . ' AND id <> ?',
            [$couponId, $phone, $exceptOrder ?? 0]
        );
    }

    /** Số điện thoại chưa có đơn nào (trừ nháp, hết hạn, huỷ). */
    public static function isFirstOrder(string $phone, ?int $exceptOrder = null): bool
    {
        return (int) Db::value(
            'SELECT COUNT(*) FROM orders WHERE phone = ? AND status NOT IN ' . self::RELEASED . ' AND id <> ?',
            [$phone, $exceptOrder ?? 0]
        ) === 0;
    }

    /**
     * Kiểm một mã. Điều kiện cần tiền / số điện thoại chỉ được kiểm khi có số liệu đó.
     *
     * @param ?int $subtotal tạm tính của đơn (trước giảm giá)
     * @param ?int $eligible phần tạm tính thuộc khổ/loại mã áp dụng
     * @return array{ok:bool, error?:string, min?:int, coupon?:array}
     *   error: not_found | not_started | expired | used_up | not_applicable | min_subtotal | phone_limit | first_order
     */
    public static function check(string $code, ?int $subtotal = null, ?int $eligible = null, ?string $phone = null, ?int $orderId = null, bool $lock = false): array
    {
        if (Settings::get('coupons_enabled') === '0') {
            return ['ok' => false, 'error' => 'not_found'];
        }
        $c = self::find($code, $lock);
        if ($c === null || (int) $c['enabled'] !== 1) {
            return ['ok' => false, 'error' => 'not_found'];
        }
        $now = Clock::sql();
        if ($c['starts_at'] !== null && $now < $c['starts_at']) {
            return ['ok' => false, 'error' => 'not_started'];
        }
        if ($c['ends_at'] !== null && $now > $c['ends_at']) {
            return ['ok' => false, 'error' => 'expired'];
        }
        $id = (int) $c['id'];
        if ((int) $c['max_uses'] > 0 && self::usedCount($id, $orderId) >= (int) $c['max_uses']) {
            return ['ok' => false, 'error' => 'used_up'];
        }
        if ($eligible !== null && $eligible <= 0) {
            return ['ok' => false, 'error' => 'not_applicable'];
        }
        if ($subtotal !== null && $subtotal < (int) $c['min_subtotal']) {
            return ['ok' => false, 'error' => 'min_subtotal', 'min' => (int) $c['min_subtotal']];
        }
        if ($phone !== null) {
            if ((int) $c['max_per_phone'] > 0 && self::phoneCount($id, $phone, $orderId) >= (int) $c['max_per_phone']) {
                return ['ok' => false, 'error' => 'phone_limit'];
            }
            if ((int) $c['first_order_only'] === 1 && !self::isFirstOrder($phone, $orderId)) {
                return ['ok' => false, 'error' => 'first_order'];
            }
        }
        return ['ok' => true, 'coupon' => $c];
    }

    /** Thống kê cho trang Khuyến mãi: lượt dùng (đơn đã trả tiền) và doanh thu mang lại. */
    public static function stats(): array
    {
        $out = [];
        foreach (Db::all(
            "SELECT coupon_id, COUNT(*) n, COALESCE(SUM(total),0) revenue, COALESCE(SUM(discount),0) discount FROM orders
             WHERE coupon_id IS NOT NULL AND status IN ('paid','printing','printed','ready','shipping','done') GROUP BY coupon_id"
        ) as $r) {
            $out[(int) $r['coupon_id']] = ['paid' => (int) $r['n'], 'revenue' => (int) $r['revenue'], 'discount' => (int) $r['discount']];
        }
        return $out;
    }
}
