<?php
declare(strict_types=1);

namespace App;

/**
 * Tính tiền đơn nhiều dòng. Mọi số tiền là số nguyên VND. Hàm thuần, không đọc CSDL.
 * Thứ tự (SPEC 1.7): đơn giá theo bậc × số lượng + tuỳ chọn thêm → tạm tính → trừ mã giảm giá
 * → so ngưỡng miễn phí giao với số tiền sau giảm → cộng phí giao → tổng.
 * Bản JavaScript ở public/assets/js/lib/pricing.js phải cho cùng kết quả (tests/fixtures/pricing.json).
 */
final class Pricing
{
    public const MAX_QTY_LINE = 99;

    /**
     * Đơn giá theo bậc: bậc có số lượng tối thiểu lớn nhất mà tổng số tấm cùng khổ đạt tới; chưa đạt bậc nào thì giá cơ bản.
     * @param list<array{min_qty:int,unit_price:int}> $tiers
     */
    public static function unitPrice(int $basePrice, array $tiers, int $qtyOfSize): int
    {
        $unit = $basePrice;
        $bestMin = 0;
        foreach ($tiers as $t) {
            $min = (int) $t['min_qty'];
            if ($min >= 1 && $qtyOfSize >= $min && $min > $bestMin) {
                $bestMin = $min;
                $unit = (int) $t['unit_price'];
            }
        }
        return $unit;
    }

    /**
     * Bậc giá kế tiếp của một khổ (để gợi ý "thêm N tấm để được giá X").
     * @param list<array{min_qty:int,unit_price:int}> $tiers
     * @return null|array{need:int, unit:int, min_qty:int}
     */
    public static function nextTier(int $basePrice, array $tiers, int $qtyOfSize): ?array
    {
        $current = self::unitPrice($basePrice, $tiers, $qtyOfSize);
        $next = null;
        foreach ($tiers as $t) {
            $min = (int) $t['min_qty'];
            if ($min > $qtyOfSize && (int) $t['unit_price'] < $current && ($next === null || $min < $next['min_qty'])) {
                $next = ['need' => $min - $qtyOfSize, 'unit' => (int) $t['unit_price'], 'min_qty' => $min];
            }
        }
        return $next;
    }

    /**
     * Báo giá cả đơn.
     *
     * @param list<array{size_id:int, qty:int, addons?:list<int>}> $lines
     * @param array{
     *   sizes: array<int, array{price:int, product:string, tiers:list<array{min_qty:int,unit_price:int}>}>,
     *   addons: array<int, array{price:int}>
     * } $catalog
     * @param null|array{kind:string, value:int, max_discount:int, products:list<string>, size_ids:list<int>} $coupon mã đã hợp lệ (xem Coupons)
     * @param ?int $zoneFee phí khu vực giao (null = nhận tại tiệm)
     * @return array{
     *   lines: list<array{unit:int, addon_unit:int, total:int}>,
     *   qty:int, by_size: array<int,int>, subtotal:int, eligible:int, discount:int, ship_fee:int, ship_waived:bool, total:int,
     *   hints: array<int, array{need:int, unit:int, min_qty:int}>
     * }
     */
    public static function quote(array $lines, array $catalog, ?array $coupon, ?int $zoneFee, int $freeShipFrom): array
    {
        $bySize = [];
        foreach ($lines as $l) {
            $sid = (int) $l['size_id'];
            $q = (int) $l['qty'];
            if ($q < 0 || $q > self::MAX_QTY_LINE || !isset($catalog['sizes'][$sid])) {
                throw new \InvalidArgumentException('line');
            }
            $bySize[$sid] = ($bySize[$sid] ?? 0) + $q;
        }
        $units = [];
        foreach ($bySize as $sid => $q) {
            $s = $catalog['sizes'][$sid];
            $units[$sid] = self::unitPrice((int) $s['price'], $s['tiers'], $q);
        }
        $out = [];
        $subtotal = 0;
        $eligible = 0;
        $qty = 0;
        foreach ($lines as $l) {
            $sid = (int) $l['size_id'];
            $q = (int) $l['qty'];
            $addonUnit = 0;
            foreach (array_unique(array_map('intval', $l['addons'] ?? [])) as $aid) {
                if (!isset($catalog['addons'][$aid])) {
                    throw new \InvalidArgumentException('addon');
                }
                $addonUnit += (int) $catalog['addons'][$aid]['price'];
            }
            $total = ($units[$sid] + $addonUnit) * $q;
            $out[] = ['unit' => $units[$sid], 'addon_unit' => $addonUnit, 'total' => $total];
            $subtotal += $total;
            $qty += $q;
            if ($coupon !== null && self::couponCovers($coupon, $catalog['sizes'][$sid]['product'], $sid)) {
                $eligible += $total;
            }
        }

        $discount = 0;
        $waived = false;
        if ($coupon !== null) {
            $kind = $coupon['kind'];
            if ($kind === 'percent') {
                $discount = intdiv($eligible * max(0, min(100, (int) $coupon['value'])), 100);
            } elseif ($kind === 'amount') {
                $discount = min((int) $coupon['value'], $eligible);
            } elseif ($kind === 'freeship') {
                $waived = $eligible > 0;
            }
            if ((int) $coupon['max_discount'] > 0) {
                $discount = min($discount, (int) $coupon['max_discount']);
            }
            $discount = max(0, min($discount, $subtotal));
        }
        $after = $subtotal - $discount;
        $ship = 0;
        if ($zoneFee !== null) {
            $ship = ($waived || ($freeShipFrom > 0 && $after >= $freeShipFrom)) ? 0 : $zoneFee;
        }
        $hints = [];
        foreach ($bySize as $sid => $q) {
            $s = $catalog['sizes'][$sid];
            $n = self::nextTier((int) $s['price'], $s['tiers'], $q);
            if ($n !== null) {
                $hints[$sid] = $n;
            }
        }
        return [
            'lines' => $out, 'qty' => $qty, 'by_size' => $bySize, 'subtotal' => $subtotal, 'eligible' => $eligible,
            'discount' => $discount, 'ship_fee' => $ship, 'ship_waived' => $waived && $zoneFee !== null && $zoneFee > 0,
            'total' => $after + $ship, 'hints' => $hints,
        ];
    }

    /** Mã giảm giá có áp dụng cho dòng thuộc loại sản phẩm / khổ này không (danh sách trống = mọi loại / mọi khổ). */
    public static function couponCovers(array $coupon, string $product, int $sizeId): bool
    {
        $products = $coupon['products'] ?? [];
        $sizes = $coupon['size_ids'] ?? [];
        return ($products === [] || in_array($product, $products, true)) && ($sizes === [] || in_array($sizeId, $sizes, true));
    }

    public static function vnd(int $n, string $lang = 'vi'): string
    {
        return $lang === 'vi' ? number_format($n, 0, ',', '.') . 'đ' : number_format($n, 0, '.', ',') . '₫';
    }
}
