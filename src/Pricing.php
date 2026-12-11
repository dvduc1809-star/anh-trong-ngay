<?php
declare(strict_types=1);

namespace App;

/**
 * Tính tiền (SPEC 1.7). Hàm thuần, không đọc CSDL. Mọi số tiền là số nguyên VND.
 * Thứ tự: đơn giá theo bậc × số lượng + tuỳ chọn thêm → tạm tính → trừ mã giảm giá
 * → so ngưỡng miễn phí giao với số tiền sau giảm → cộng phí giao → tổng.
 * Bản JavaScript (public/assets/js/pricing.js) phải cho cùng kết quả: xem tests/fixtures/pricing.json.
 */
final class Pricing
{
    public const MAX_LINE_QTY = 99;

    /**
     * Đơn giá theo bậc. $tiers = [[min_qty, giá], …]; lấy bậc có min_qty lớn nhất mà ≤ $qty.
     * @param list<array{0:int,1:int}> $tiers
     */
    public static function tierPrice(int $base, array $tiers, int $qty): int
    {
        $price = $base;
        $best = 0;
        foreach ($tiers as [$min, $p]) {
            if ($qty >= $min && $min >= $best) {
                $best = $min;
                $price = $p;
            }
        }
        return $price;
    }

    /**
     * @param list<array{size_id:int, qty:int, addon_ids?:list<int>}> $lines
     * @param array{sizes: array<int, array{price:int, tiers:list<array{0:int,1:int}>, type:string}>, addons: array<int, array{price:int}>} $catalog
     * @param null|array{code:string, kind:string, value:int, max_discount:int, min_subtotal:int, product_types:string, size_ids:string} $coupon
     *        mã đã qua kiểm tra hạn dùng / lượt dùng (Coupons::validate); ở đây chỉ tính số tiền giảm
     * @param ?int $zoneFee null = nhận tại tiệm
     * @return array{lines:list<array{unit:int, addon_unit:int, line_total:int}>, qty:int, qty_by_size:array<int,int>, subtotal:int,
     *               discount:int, ship_fee:int, ship_discount:int, total:int, coupon:?array{code:string, ok:bool, reason:?string, need:int}}
     */
    public static function quote(array $lines, array $catalog, ?array $coupon, ?int $zoneFee, int $freeShipFrom): array
    {
        $qtyBySize = [];
        $qty = 0;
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
            $qty += $q;
        }
        $out = [];
        $subtotal = 0;
        $eligible = 0;
        $types = $coupon ? Catalog::csv($coupon['product_types']) : [];
        $sizeIds = $coupon ? array_map('intval', Catalog::csv($coupon['size_ids'])) : [];
        foreach ($lines as $l) {
            $sid = (int) $l['size_id'];
            $s = $catalog['sizes'][$sid];
            $unit = self::tierPrice($s['price'], $s['tiers'], $qtyBySize[$sid]);
            $addonUnit = 0;
            foreach ($l['addon_ids'] ?? [] as $aid) {
                if (!isset($catalog['addons'][(int) $aid])) {
                    throw new \InvalidArgumentException('addon ' . $aid);
                }
                $addonUnit += $catalog['addons'][(int) $aid]['price'];
            }
            $lineTotal = ($unit + $addonUnit) * (int) $l['qty'];
            $out[] = ['unit' => $unit, 'addon_unit' => $addonUnit, 'line_total' => $lineTotal];
            $subtotal += $lineTotal;
            if ($coupon && ($types === [] || in_array($s['type'], $types, true)) && ($sizeIds === [] || in_array($sid, $sizeIds, true))) {
                $eligible += $lineTotal;
            }
        }

        $discount = 0;
        $freeShip = false;
        $cres = null;
        if ($coupon !== null) {
            $cres = ['code' => $coupon['code'], 'ok' => false, 'reason' => null, 'need' => 0];
            if ($subtotal < $coupon['min_subtotal']) {
                $cres['reason'] = 'min_subtotal';
                $cres['need'] = $coupon['min_subtotal'] - $subtotal;
            } elseif ($eligible <= 0) {
                $cres['reason'] = 'not_applicable';
            } elseif ($coupon['kind'] === 'free_ship' && $zoneFee === null) {
                $cres['reason'] = 'needs_ship';
            } else {
                $cres['ok'] = true;
                if ($coupon['kind'] === 'percent') {
                    $discount = intdiv($eligible * min(100, $coupon['value']), 100);
                } elseif ($coupon['kind'] === 'amount') {
                    $discount = $coupon['value'];
                } else {
                    $freeShip = true;
                }
                if ($coupon['max_discount'] > 0) {
                    $discount = min($discount, $coupon['max_discount']);
                }
                $discount = min($discount, $eligible);
            }
        }
        $after = $subtotal - $discount;
        $ship = 0;
        $shipDiscount = 0;
        if ($zoneFee !== null) {
            $ship = ($freeShipFrom > 0 && $after >= $freeShipFrom) ? 0 : $zoneFee;
            if ($freeShip) {
                $shipDiscount = $ship;
                $ship = 0;
            }
        }
        return [
            'lines' => $out, 'qty' => $qty, 'qty_by_size' => $qtyBySize, 'subtotal' => $subtotal, 'discount' => $discount,
            'ship_fee' => $ship, 'ship_discount' => $shipDiscount, 'total' => $after + $ship, 'coupon' => $cres,
        ];
    }

    /**
     * Gợi ý bậc giá gần nhất: "thêm N tấm khổ X nữa để được giá P/tấm". Chọn khổ cần thêm ít tấm nhất.
     * @param array<int,int> $qtyBySize
     * @param array<int, array{price:int, tiers:list<array{0:int,1:int}>}> $sizes
     * @return null|array{size_id:int, need:int, price:int}
     */
    public static function nextTier(array $qtyBySize, array $sizes): ?array
    {
        $best = null;
        foreach ($qtyBySize as $sid => $q) {
            if (!isset($sizes[$sid])) {
                continue;
            }
            $now = self::tierPrice($sizes[$sid]['price'], $sizes[$sid]['tiers'], $q);
            foreach ($sizes[$sid]['tiers'] as [$min, $p]) {
                if ($min > $q && $p < $now) {
                    $need = $min - $q;
                    if ($best === null || $need < $best['need'] || ($need === $best['need'] && (int) $sid < $best['size_id'])) {
                        $best = ['size_id' => (int) $sid, 'need' => $need, 'price' => $p];
                    }
                    break;
                }
            }
        }
        return $best;
    }

    /** Tiền VND, mọi ngôn ngữ cùng một kiểu "1.500.000 ₫" (SPEC 11). $lang giữ cho tương thích, không dùng. */
    public static function vnd(int $n, string $lang = 'vi'): string
    {
        return I18n::vnd($n);
    }
}
