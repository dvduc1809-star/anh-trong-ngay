<?php
declare(strict_types=1);

namespace App;

/**
 * Giỏ của một đơn: chuẩn hoá các dòng khách gửi lên (SPEC 2, 3.2, 3.5) và tính giá, mã giảm giá, số tờ A4.
 * Server luôn tính lại mọi thứ; không tin số liệu client gửi.
 */
final class Cart
{
    public const MAX_LINES = 400;
    public const MAX_QTY_TOTAL = 999;

    /**
     * @param mixed $raw danh sách dòng: [{photo_id, size_id, qty, addons:[id…], fit:'fill'|'fit', crop:{x,y,w,h}, rotate, landscape, filter, border, date}].
     *        Dòng ảnh thẻ: {photo_id (ảnh đã xử lý), size_id (mẫu), qty (số bộ), addons}; mỗi bộ in 'pieces' tấm.
     *        Dòng polaroid / collage / sticker: {photo_id, size_id, qty, addons, crop, params:{…}} (xem Design::line).
     * @param array<int, array> $photosById ảnh của đơn theo id
     * @return array{items: list<array{photo:array, size:array, qty:int, addons:list<array>, fit:string, crop:array, params:array, low_res:bool, pieces:int}>, errors: array<string,string>}
     */
    public static function items(mixed $raw, array $photosById): array
    {
        $items = [];
        $errors = [];
        $addons = [];
        foreach (Catalog::addons() as $a) {
            $addons[(int) $a['id']] = $a;
        }
        $enabledSizes = [];
        foreach (Catalog::sizes() as $s) {
            $enabledSizes[(int) $s['id']] = $s;
        }
        if (!is_array($raw)) {
            $raw = [];
        }
        if (count($raw) > self::MAX_LINES) {
            return ['items' => [], 'errors' => ['lines' => 'too_many']];
        }
        $qtyTotal = 0;
        foreach ($raw as $line) {
            if (!is_array($line)) {
                continue;
            }
            $pid = (int) ($line['photo_id'] ?? 0);
            if (!isset($photosById[$pid])) {
                continue; // ảnh không thuộc đơn này (hoặc đã xoá): bỏ qua dòng
            }
            $q = (int) ($line['qty'] ?? 0);
            if ($q === 0) {
                continue;
            }
            if ($q < 0 || $q > Pricing::MAX_LINE_QTY) {
                $errors['lines'] = 'qty';
                continue;
            }
            $sid = (int) ($line['size_id'] ?? 0);
            $photo = $photosById[$pid];
            $kind = (string) ($photo['kind'] ?? 'photo');
            $isId = isset($enabledSizes[$sid]) && $enabledSizes[$sid]['product_type'] === IdPhoto::TYPE;
            // Ảnh thẻ: dòng phải trỏ tới ảnh ĐÃ XỬ LÝ và đúng mẫu đã dùng để xử lý (ảnh đã đúng điểm ảnh của mẫu đó).
            // Ảnh thường không dùng khổ ảnh thẻ; ảnh gốc của ảnh thẻ không thành dòng.
            $meta = $kind === IdPhoto::KIND_OUT ? IdPhoto::meta($photo) : null;
            if (!isset($enabledSizes[$sid]) || $kind === IdPhoto::KIND_SRC
                || ($kind === IdPhoto::KIND_OUT) !== $isId || ($isId && (int) ($meta['preset'] ?? 0) !== $sid)) {
                $errors['size'] = 'invalid';
                continue;
            }
            $size = $enabledSizes[$sid];
            $chosen = [];
            foreach ((array) ($line['addons'] ?? []) as $aid) {
                $aid = (int) $aid;
                if (isset($addons[$aid]) && Catalog::addonApplies($addons[$aid], $size)) {
                    $chosen[$aid] = $addons[$aid];
                }
            }
            if (Design::is((string) $size['product_type'])) {
                // Polaroid / collage / sticker (giai đoạn 7): server kiểm và dựng lại khung cắt, tham số, cảnh báo ảnh nhỏ
                $d = Design::line($size, $photo, $line, $photosById, Settings::get('smart_crop') === '1');
                if ($d['error'] !== null) {
                    $errors['design'] = $d['error'];
                    continue;
                }
                $items[] = [
                    'photo' => $photo, 'size' => $size, 'qty' => $q, 'addons' => array_values($chosen), 'fit' => 'fill', 'crop' => $d['crop'],
                    'params' => $d['params'], 'low_res' => $d['low'], 'pieces' => 1, 'photos' => $d['photos'],
                ];
                $qtyTotal += $q;
                continue;
            }
            if ($isId) {
                // Ảnh đã xử lý đúng tỉ lệ mẫu: in nguyên ảnh, không chỉnh thêm (SPEC 4). Chủ tiệm đổi kích thước mẫu sau khi
                // khách làm ảnh thì ảnh cũ không còn đúng điểm ảnh — khách phải làm lại.
                $spec = IdPhoto::spec($size);
                if (!IdPhoto::sizeMatches((int) $photo['w_px'], (int) $photo['h_px'], ['w' => (int) $size['w_mm'], 'h' => (int) $size['h_mm']])) {
                    $errors['size'] = 'invalid';
                    continue;
                }
                $items[] = [
                    'photo' => $photo, 'size' => $size, 'qty' => $q, 'addons' => array_values($chosen), 'fit' => 'fill',
                    'crop' => ['x' => 0.0, 'y' => 0.0, 'w' => 100.0, 'h' => 100.0], 'params' => [],
                    'low_res' => in_array('low_res', (array) ($meta['checks'] ?? []), true), 'pieces' => $spec['per_set'],
                ];
                $qtyTotal += $q;
                continue;
            }
            $fit = ($line['fit'] ?? 'fill') === 'fit' ? 'fit' : 'fill';
            // Chỉnh ảnh (SPEC 3.3): xoay, hướng giấy, lọc màu, viền trắng, ghi ngày chụp (chỉ khi ảnh có ngày chụp)
            $params = Images::params(is_array($line['params'] ?? null) ? $line['params'] : $line);
            if ($params['date'] && empty($photo['taken_at'])) {
                $params['date'] = false;
            }
            $g = Images::lineGeometry($photo, (float) $size['w_mm'], (float) $size['h_mm'], $params, $fit,
                is_array($line['crop'] ?? null) ? $line['crop'] : null, Settings::get('smart_crop') === '1');
            $items[] = [
                'photo' => $photo, 'size' => $size, 'qty' => $q, 'addons' => array_values($chosen), 'fit' => $fit, 'crop' => $g['crop'],
                'params' => $params, 'low_res' => $g['low'], 'pieces' => 1,
            ];
            $qtyTotal += $q;
        }
        if (!$errors) {
            if ($qtyTotal < 1) {
                $errors['photos'] = 'empty';
            } elseif ($qtyTotal > self::MAX_QTY_TOTAL) {
                $errors['photos'] = 'too_many';
            }
        }
        return ['items' => $items, 'errors' => $errors];
    }

    /** Mọi ảnh các dòng dùng (collage: ảnh của mọi ô; ảnh thẻ: kèm ảnh gốc). @return array<int, true> */
    public static function usedPhotoIds(array $items): array
    {
        $used = [];
        foreach ($items as $it) {
            $used[(int) $it['photo']['id']] = true;
            if (!empty($it['photo']['src_id'])) {
                $used[(int) $it['photo']['src_id']] = true;
            }
            foreach (array_keys($it['photos'] ?? []) as $pid) {
                $used[(int) $pid] = true;
            }
        }
        return $used;
    }

    /** Dòng cho Pricing::quote. */
    public static function pricingLines(array $items): array
    {
        return array_map(fn ($it) => [
            'size_id' => (int) $it['size']['id'], 'qty' => (int) $it['qty'], 'addon_ids' => array_map(fn ($a) => (int) $a['id'], $it['addons']),
        ], $items);
    }

    /** Số tờ A4 ước tính bằng chính thuật toán ghép khổ. */
    public static function sheets(array $items): int
    {
        $pieces = [];
        foreach ($items as $i => $it) {
            $pieces[] = ['key' => $i, 'w' => (int) $it['size']['w_mm'], 'h' => (int) $it['size']['h_mm'], 'qty' => (int) $it['qty'] * max(1, (int) ($it['pieces'] ?? 1)), 'media' => (int) $it['size']['media_id']];
        }
        return $pieces ? Imposition::count($pieces, Imposition::spec()) : 0;
    }

    /** Tổng số tấm in của các dòng (ảnh thẻ: số bộ × số tấm mỗi bộ) — cột orders.qty_total. */
    public static function pieces(array $items): int
    {
        return array_sum(array_map(fn ($it) => (int) $it['qty'] * max(1, (int) ($it['pieces'] ?? 1)), $items));
    }

    /** Tóm tắt "2×10×15, 1×13×18" theo thứ tự khổ. */
    public static function summary(array $items): string
    {
        $by = [];
        $sort = [];
        foreach ($items as $it) {
            $k = (int) $it['size']['id'];
            $by[$k] = ($by[$k] ?? 0) + (int) $it['qty'];
            $sort[$k] = [(int) $it['size']['sort'], $k, (string) $it['size']['name']];
        }
        uasort($sort, fn ($a, $b) => $a <=> $b);
        $parts = [];
        foreach ($sort as $k => [, , $name]) {
            $parts[] = $by[$k] . '×' . $name;
        }
        return mb_substr(implode(', ', $parts), 0, 255);
    }

    /**
     * Tính giá đầy đủ cho các dòng đã chuẩn hoá, kể cả mã giảm giá (kiểm hạn dùng, lượt dùng nếu $checkLimits).
     * @return array{pricing:array, coupon:?array{code:string, ok:bool, reason:?string, need:int}, couponRow:?array, sheets:int, hint:?array}
     */
    public static function quote(array $items, string $code, ?string $phone, ?int $zoneFee, ?int $excludeOrderId = null, bool $checkLimits = true): array
    {
        $catalog = Catalog::pricing();
        $lines = self::pricingLines($items);
        $code = Coupons::normalize($code);
        $row = null;
        $cres = null;
        if ($code !== '') {
            $row = Coupons::find($code);
            if ($row === null) {
                $cres = ['code' => $code, 'ok' => false, 'reason' => 'not_found', 'need' => 0];
            } elseif ($checkLimits && ($why = Coupons::validate($row, Coupons::context($row, $phone, $excludeOrderId))) !== null) {
                $cres = ['code' => $code, 'ok' => false, 'reason' => $why, 'need' => 0];
                $row = null;
            }
        }
        $freeFrom = Settings::int('free_ship_from');
        $pricing = $lines ? Pricing::quote($lines, $catalog, $row !== null ? Coupons::rules($row) : null, $zoneFee, $freeFrom)
            : ['lines' => [], 'qty' => 0, 'qty_by_size' => [], 'subtotal' => 0, 'discount' => 0, 'ship_fee' => $zoneFee ?? 0, 'ship_discount' => 0, 'total' => $zoneFee ?? 0, 'coupon' => null];
        if ($row !== null) {
            $cres = $pricing['coupon'];
        }
        if ($cres !== null && !$cres['ok']) {
            $row = null;
        }
        return [
            'pricing' => $pricing, 'coupon' => $cres, 'couponRow' => $row, 'sheets' => self::sheets($items),
            'hint' => Pricing::nextTier($pricing['qty_by_size'], $catalog['sizes']),
        ];
    }
}
