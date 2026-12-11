<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;

/**
 * Mã giảm giá (SPEC 1.6).
 * Lượt dùng không lưu thành con số riêng mà đếm từ bảng orders: đơn đang giữ chỗ, đã trả tiền, đang làm, đã xong
 * đều tính là đã dùng; đơn hết hạn hoặc bị huỷ thì tự trả lượt. Đơn hết hạn mà tiền về muộn (chuyển lại sang paid)
 * thì tự được tính lại. Không bao giờ lệch số.
 */
final class Coupons
{
    public const KINDS = ['percent' => 'Giảm %', 'amount' => 'Giảm số tiền', 'freeship' => 'Miễn phí giao'];

    /** Trạng thái đơn được tính là đã dùng mã. */
    public const USING_STATUSES = ['pending', 'review', 'paid', 'printing', 'printed', 'ready', 'shipping', 'done'];

    /** Trạng thái đơn được tính là "đã từng đặt" (cho mã chỉ dành cho đơn đầu tiên). */
    public const ORDERED_STATUSES = ['pending', 'review', 'paid', 'printing', 'printed', 'ready', 'shipping', 'done'];

    public static function normalizeCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $code) ?? '');
    }

    public static function find(string $code, bool $lock = false): ?array
    {
        $code = self::normalizeCode($code);
        if ($code === '' || strlen($code) > 30) {
            return null;
        }
        return Db::one('SELECT * FROM coupons WHERE code = ?' . ($lock ? ' FOR UPDATE' : ''), [$code]);
    }

    /** @return list<string> */
    public static function csv(?string $s): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $s)), fn ($x) => $x !== ''));
    }

    /** Dạng dùng cho Pricing::quote. @return array{kind:string,value:int,max_discount:int,products:list<string>,size_ids:list<int>} */
    public static function forPricing(array $c): array
    {
        return [
            'kind' => (string) $c['kind'], 'value' => (int) $c['value'], 'max_discount' => (int) $c['max_discount'],
            'products' => self::csv($c['products']), 'size_ids' => array_map('intval', self::csv($c['size_ids'])),
        ];
    }

    /** @return array{total:int, phone:int} lượt đã dùng (không tính đơn $exceptOrderId) */
    public static function uses(int $couponId, ?string $phone, int $exceptOrderId = 0): array
    {
        $in = "'" . implode("','", self::USING_STATUSES) . "'";
        $total = (int) Db::value("SELECT COUNT(*) FROM orders WHERE coupon_id = ? AND id <> ? AND status IN ($in)", [$couponId, $exceptOrderId]);
        $byPhone = 0;
        if ($phone !== null && $phone !== '') {
            $byPhone = (int) Db::value("SELECT COUNT(*) FROM orders WHERE coupon_id = ? AND id <> ? AND phone = ? AND status IN ($in)", [$couponId, $exceptOrderId, $phone]);
        }
        return ['total' => $total, 'phone' => $byPhone];
    }

    public static function hasOrdered(string $phone, int $exceptOrderId = 0): bool
    {
        $in = "'" . implode("','", self::ORDERED_STATUSES) . "'";
        return (bool) Db::value("SELECT 1 FROM orders WHERE phone = ? AND id <> ? AND status IN ($in) LIMIT 1", [$phone, $exceptOrderId]);
    }

    /**
     * Kiểm mã có dùng được không. Hàm thuần.
     * Số điện thoại chưa biết (khách mới ở bước chọn ảnh) thì bỏ qua giới hạn theo số; khi chốt đơn sẽ kiểm lại đủ.
     *
     * @param array{subtotal:int, eligible:int, uses_total:int, uses_phone:int, has_ordered:?bool, phone_known:bool, method:?string} $ctx
     * @return string ok | disabled | not_started | expired | used_up | per_phone | first_order | min_subtotal | not_applicable | ship_only
     */
    public static function evaluate(array $c, DateTimeImmutable $now, array $ctx): string
    {
        if ((int) $c['enabled'] !== 1) {
            return 'disabled';
        }
        $at = $now->format('Y-m-d H:i:s');
        if (!empty($c['starts_at']) && $at < (string) $c['starts_at']) {
            return 'not_started';
        }
        if (!empty($c['ends_at']) && $at > (string) $c['ends_at']) {
            return 'expired';
        }
        if ((int) $c['max_uses'] > 0 && $ctx['uses_total'] >= (int) $c['max_uses']) {
            return 'used_up';
        }
        if ($ctx['phone_known'] && (int) $c['per_phone'] > 0 && $ctx['uses_phone'] >= (int) $c['per_phone']) {
            return 'per_phone';
        }
        if ($ctx['phone_known'] && (int) $c['first_order_only'] === 1 && $ctx['has_ordered'] === true) {
            return 'first_order';
        }
        if ($ctx['eligible'] <= 0) {
            return 'not_applicable';
        }
        if ((int) $c['min_subtotal'] > 0 && $ctx['subtotal'] < (int) $c['min_subtotal']) {
            return 'min_subtotal';
        }
        if ($c['kind'] === 'freeship' && $ctx['method'] === 'pickup') {
            return 'ship_only';
        }
        return 'ok';
    }

    /**
     * Kiểm mã cho một đơn: đọc mã, đếm lượt, tính phần tiền được áp dụng.
     * @param list<array{size_id:int, qty:int, addons?:list<int>}> $lines
     * @return array{status:string, coupon:?array}
     */
    public static function check(string $code, array $lines, array $catalog, ?string $phone, ?string $method, int $orderId = 0, bool $lock = false): array
    {
        $c = self::find($code, $lock);
        if ($c === null) {
            return ['status' => 'not_found', 'coupon' => null];
        }
        $q = Pricing::quote($lines, $catalog, self::forPricing($c), null, 0);
        $uses = self::uses((int) $c['id'], $phone, $orderId);
        $status = self::evaluate($c, Clock::now(), [
            'subtotal' => $q['subtotal'], 'eligible' => $q['eligible'], 'uses_total' => $uses['total'], 'uses_phone' => $uses['phone'],
            'has_ordered' => $phone !== null && $phone !== '' ? self::hasOrdered($phone, $orderId) : null,
            'phone_known' => $phone !== null && $phone !== '', 'method' => $method,
        ]);
        return ['status' => $status, 'coupon' => $c];
    }

    /** Thống kê cho trang Khuyến mãi: lượt dùng, doanh thu từ đơn đã trả tiền, tổng tiền đã giảm. */
    public static function stats(): array
    {
        $in = "'" . implode("','", self::USING_STATUSES) . "'";
        $rows = Db::all(
            "SELECT coupon_id, COUNT(*) n,
                    SUM(CASE WHEN paid_at IS NOT NULL THEN total ELSE 0 END) revenue,
                    SUM(CASE WHEN paid_at IS NOT NULL THEN discount ELSE 0 END) discount
             FROM orders WHERE coupon_id IS NOT NULL AND status IN ($in) GROUP BY coupon_id"
        );
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['coupon_id']] = ['uses' => (int) $r['n'], 'revenue' => (int) $r['revenue'], 'discount' => (int) $r['discount']];
        }
        return $out;
    }
}
