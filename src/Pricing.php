<?php
declare(strict_types=1);

namespace App;

/** Tính tiền. Mọi số tiền là số nguyên VND. Hàm thuần, không đọc CSDL. */
final class Pricing
{
    /**
     * @param int[] $qtys số tấm của từng ảnh
     * @return array{unit:int, qty:int, subtotal:int, ship_fee:int, total:int}
     */
    public static function quote(int $sizePrice, bool $laminate, int $laminatePrice, array $qtys, ?int $zoneFee, int $freeShipFrom): array
    {
        $qty = 0;
        foreach ($qtys as $q) {
            $q = (int) $q;
            if ($q < 0 || $q > 99) {
                throw new \InvalidArgumentException('qty');
            }
            $qty += $q;
        }
        $unit = $sizePrice + ($laminate ? $laminatePrice : 0);
        $subtotal = $unit * $qty;
        $ship = 0;
        if ($zoneFee !== null) {
            $ship = ($freeShipFrom > 0 && $subtotal >= $freeShipFrom) ? 0 : $zoneFee;
        }
        return ['unit' => $unit, 'qty' => $qty, 'subtotal' => $subtotal, 'ship_fee' => $ship, 'total' => $subtotal + $ship];
    }

    public static function vnd(int $n, string $lang = 'vi'): string
    {
        return $lang === 'en' ? number_format($n, 0, '.', ',') . '₫' : number_format($n, 0, ',', '.') . 'đ';
    }
}
