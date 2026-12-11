<?php
declare(strict_types=1);

namespace App;

/**
 * Tính tiền. Mọi số tiền là số nguyên VND. Hàm thuần, không đọc CSDL.
 *
 * Thứ tự (SPEC 1.7): tiền mỗi dòng = đơn giá theo bậc × số lượng + tiền tuỳ chọn thêm → cộng thành tạm tính
 * → trừ mã giảm giá → so ngưỡng miễn phí giao với số tiền sau giảm → cộng phí giao → tổng.
 */
final class Pricing
{
    public const MAX_LINE_QTY = 99;

    /**
     * Đơn giá theo bậc: bậc có số lượng tối thiểu lớn nhất mà không vượt $qty; không bậc nào khớp thì là giá cơ bản.
     * @param list<array{min:int,price:int}> $tiers
     */
    public static function unitFor(int $base, array $tiers, int $qty): int
    {
        $unit = $base;
        $bestMin = 0;
        foreach ($tiers as $t) {
            $min = (int) $t['min'];
            if ($min <= $qty && $min > $bestMin) {
                $bestMin = $min;
                $unit = (int) $t['price'];
            }
        }
        return $unit;
    }

    /** Giảm theo % rồi làm tròn xuống tới bội của $step (vd 500 ₫). */
    public static function percentOff(int $price, int $percent, int $step = 500): int
    {
        $v = intdiv($price * (100 - $percent), 100);
        return $step > 1 ? intdiv($v, $step) * $step : $v;
    }

    /**
     * Tính tiền một đơn nhiều dòng.
     *
     * @param list<array{size_id:int, qty:int, addons?:list<int>, type?:string}> $lines
     * @param array{sizes: array<int, array{price:int, tiers?:list<array{min:int,price:int}>, type?:string}>,
     *              addons?: array<int, array{price:int}>} $catalog
     * @param null|array{kind:string, value:int, max_discount?:int, types?:list<string>, sizes?:list<int>} $coupon
     *        mã giảm giá ĐÃ được kiểm hợp lệ (ngày, lượt dùng, giá trị tối thiểu…)
     * @param ?int $zoneFee phí giao của khu vực (null = nhận tại tiệm)
     * @return array{lines:list<array{unit:int, addon_unit:int, qty:int, total:int}>, qty:int, qty_by_size:array<int,int>,
     *               subtotal:int, eligible:int, discount:int, ship_fee:int, ship_discount:int, total:int}
     */
    public static function compute(array $lines, array $catalog, ?array $coupon, ?int $zoneFee, int $freeShipFrom): array
    {
        $qtyBySize = [];
        foreach ($lines as $l) {
            $q = (int) $l['qty'];
            if ($q < 1 || $q > self::MAX_LINE_QTY) {
                throw new \InvalidArgumentException('qty');
            }
            $sid = (int) $l['size_id'];
            if (!isset($catalog['sizes'][$sid])) {
                throw new \InvalidArgumentException('size ' . $sid);
            }
            $qtyBySize[$sid] = ($qtyBySize[$sid] ?? 0) + $q;
        }
        $out = [];
        $subtotal = 0;
        $eligible = 0;
        foreach ($lines as $l) {
            $sid = (int) $l['size_id'];
            $s = $catalog['sizes'][$sid];
            $q = (int) $l['qty'];
            $unit = self::unitFor((int) $s['price'], $s['tiers'] ?? [], $qtyBySize[$sid]);
            $addonUnit = 0;
            foreach (array_unique(array_map('intval', $l['addons'] ?? [])) as $aid) {
                if (!isset($catalog['addons'][$aid])) {
                    throw new \InvalidArgumentException('addon ' . $aid);
                }
                $addonUnit += (int) $catalog['addons'][$aid]['price'];
            }
            $total = ($unit + $addonUnit) * $q;
            $out[] = ['unit' => $unit, 'addon_unit' => $addonUnit, 'qty' => $q, 'total' => $total];
            $subtotal += $total;
            if ($coupon !== null && self::couponCovers($coupon, $sid, (string) ($l['type'] ?? $s['type'] ?? 'print'))) {
                $eligible += $total;
            }
        }

        $discount = 0;
        $cap = 0;
        $freeShipCoupon = false;
        if ($coupon !== null) {
            $value = max(0, (int) $coupon['value']);
            $cap = (int) ($coupon['max_discount'] ?? 0);
            if ($coupon['kind'] === 'percent') {
                $discount = intdiv($eligible * min(100, $value), 100);
            } elseif ($coupon['kind'] === 'amount') {
                $discount = min($value, $eligible);
            } elseif ($coupon['kind'] === 'free_ship') {
                $freeShipCoupon = $eligible > 0;
            }
            if ($cap > 0) {
                $discount = min($discount, $cap);
            }
            $discount = min($discount, $subtotal);
        }
        $after = $subtotal - $discount;

        $ship = 0;
        $shipDiscount = 0;
        if ($zoneFee !== null) {
            $ship = ($freeShipFrom > 0 && $after >= $freeShipFrom) ? 0 : $zoneFee;
            if ($freeShipCoupon && $ship > 0) {
                $shipDiscount = $cap > 0 ? min($ship, $cap) : $ship;
                $ship -= $shipDiscount;
            }
        }
        return [
            'lines' => $out,
            'qty' => array_sum($qtyBySize),
            'qty_by_size' => $qtyBySize,
            'subtotal' => $subtotal,
            'eligible' => $eligible,
            'discount' => $discount,
            'ship_fee' => $ship,
            'ship_discount' => $shipDiscount,
            'total' => $after + $ship,
        ];
    }

    /** Mã giảm giá có áp dụng cho dòng này không (danh sách rỗng = áp dụng cho tất cả). */
    public static function couponCovers(array $coupon, int $sizeId, string $type): bool
    {
        $types = $coupon['types'] ?? [];
        $sizes = $coupon['sizes'] ?? [];
        return (!$types || in_array($type, $types, true)) && (!$sizes || in_array($sizeId, array_map('intval', $sizes), true));
    }

    /**
     * Gợi ý bậc giá kế tiếp cho một khổ: cần thêm bao nhiêu tấm để được đơn giá nào.
     * @param list<array{min:int,price:int}> $tiers
     * @return null|array{more:int, price:int}
     */
    public static function nextTier(int $base, array $tiers, int $qty): ?array
    {
        $now = self::unitFor($base, $tiers, $qty);
        $best = null;
        foreach ($tiers as $t) {
            $min = (int) $t['min'];
            if ($min > $qty && (int) $t['price'] < $now && ($best === null || $min < $best['min'])) {
                $best = ['min' => $min, 'price' => (int) $t['price']];
            }
        }
        return $best === null ? null : ['more' => $best['min'] - $qty, 'price' => $best['price']];
    }

    public static function vnd(int $n, string $lang = 'vi'): string
    {
        return $lang === 'en' ? number_format($n, 0, '.', ',') . '₫' : number_format($n, 0, ',', '.') . 'đ';
    }
}
