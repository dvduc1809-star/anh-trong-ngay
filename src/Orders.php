<?php
declare(strict_types=1);

namespace App;

final class Orders
{
    public const STATUSES = [
        'draft', 'pending', 'pending_cash', 'expired', 'review', 'paid', 'printing', 'printed', 'ready', 'shipping', 'done', 'cancelled',
    ];

    /** Các bước chuyển trạng thái hợp lệ (SPEC 2). */
    public const TRANSITIONS = [
        'draft' => ['pending', 'pending_cash'],
        'pending' => ['paid', 'review', 'expired', 'cancelled'],
        'pending_cash' => ['paid', 'cancelled'],
        'expired' => ['paid', 'review', 'cancelled'],
        'review' => ['paid', 'cancelled'],
        'paid' => ['printing', 'cancelled'],
        'printing' => ['printed', 'cancelled'],
        'printed' => ['ready', 'cancelled'],
        'ready' => ['shipping', 'done'],
        'shipping' => ['done'],
        'done' => [],
        'cancelled' => [],
    ];

    /** Bước kế tiếp admin bấm được ở mỗi trạng thái (đơn giao: ready → shipping, xem nextStatus). */
    public const NEXT = [
        'pending' => 'paid',
        'pending_cash' => 'paid',
        'expired' => 'paid',
        'review' => 'paid',
        'paid' => 'printing',
        'printing' => 'printed',
        'printed' => 'ready',
        'ready' => 'done',
        'shipping' => 'done',
    ];

    /** Trạng thái còn sửa được đơn (trước khi in). */
    public const EDITABLE = ['pending', 'pending_cash', 'expired', 'review', 'paid'];

    public const MAX_LINES = 600;
    public const MAX_QTY_TOTAL = 999;

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    public static function nextStatus(array $o): ?string
    {
        if ($o['status'] === 'ready' && $o['method'] === 'ship') {
            return 'shipping';
        }
        return self::NEXT[$o['status']] ?? null;
    }

    public static function token(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function displayCode(?string $code): string
    {
        return $code ? preg_replace('/^([A-Z]+)(\d+)$/', '$1-$2', $code) : '';
    }

    public static function createDraft(string $lang): array
    {
        $now = Clock::sql();
        $id = Db::insert('orders', [
            'track_token' => self::token(),
            'draft_token' => self::token(),
            'status' => 'draft',
            'lang' => in_array($lang, I18n::LANGS, true) ? $lang : 'vi',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return self::find($id);
    }

    public static function find(int $id): ?array
    {
        return Db::one('SELECT * FROM orders WHERE id = ?', [$id]);
    }

    public static function byTrack(string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $token)) {
            return null;
        }
        return Db::one('SELECT * FROM orders WHERE track_token = ?', [$token]);
    }

    /** Lấy bản nháp và kiểm khoá bí mật của nó. */
    public static function draftFor(string $track, string $draftToken): array
    {
        $o = self::byTrack($track);
        if ($o === null || !hash_equals($o['draft_token'], $draftToken)) {
            throw new HttpException(404, 'not_found');
        }
        return $o;
    }

    public static function byCode(string $code): ?array
    {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        return $code === '' ? null : Db::one('SELECT * FROM orders WHERE code = ?', [$code]);
    }

    public static function photos(int $orderId): array
    {
        return Db::all('SELECT * FROM order_photos WHERE order_id = ? ORDER BY sort, id', [$orderId]);
    }

    /** Các dòng của đơn, kèm tên file ảnh và kích thước ảnh. */
    public static function items(int $orderId): array
    {
        return Db::all(
            'SELECT i.*, p.file, p.orig_name, p.w_px, p.h_px FROM order_items i LEFT JOIN order_photos p ON p.id = i.photo_id
             WHERE i.order_id = ? ORDER BY i.sort, i.id',
            [$orderId]
        );
    }

    public static function adjustments(int $orderId): array
    {
        return Db::all('SELECT * FROM order_adjustments WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    /** Số tiền khách cần chuyển thêm cho các khoản thu thêm đang mở. */
    public static function amountDue(array $o): int
    {
        return (int) Db::value("SELECT COALESCE(SUM(amount),0) FROM order_adjustments WHERE order_id = ? AND kind = 'charge' AND status = 'open'", [$o['id']]);
    }

    public static function addPhoto(array $order, array $stored, string $origName): array
    {
        if ($order['status'] !== 'draft') {
            Images::delete($stored['file']);
            throw new HttpException(409, 'not_draft');
        }
        $count = (int) Db::value('SELECT COUNT(*) FROM order_photos WHERE order_id = ?', [$order['id']]);
        if ($count >= Settings::int('max_photos')) {
            Images::delete($stored['file']);
            throw new HttpException(422, 'too_many_photos');
        }
        $id = Db::insert('order_photos', [
            'order_id' => $order['id'],
            'file' => $stored['file'],
            'orig_name' => mb_substr($origName !== '' ? $origName : 'anh.jpg', 0, 200),
            'w_px' => $stored['w'],
            'h_px' => $stored['h'],
            'qty' => 1,
            'landscape' => $stored['w'] > $stored['h'] ? 1 : 0,
            'sort' => $count,
            'created_at' => Clock::sql(),
        ]);
        Db::run('UPDATE orders SET updated_at = ? WHERE id = ?', [Clock::sql(), $order['id']]);
        return Db::one('SELECT * FROM order_photos WHERE id = ?', [$id]);
    }

    public static function removePhoto(array $order, int $photoId): void
    {
        if ($order['status'] !== 'draft') {
            throw new HttpException(409, 'not_draft');
        }
        $p = Db::one('SELECT * FROM order_photos WHERE id = ? AND order_id = ?', [$photoId, $order['id']]);
        if ($p === null) {
            throw new HttpException(404, 'not_found');
        }
        Db::run('DELETE FROM order_photos WHERE id = ?', [$photoId]);
        Images::delete($p['file']);
    }

    /**
     * Chuyển dữ liệu gửi lên kiểu v1 (một khổ cho cả đơn: size_id + photos[] + laminate) sang danh sách dòng.
     * Ảnh không có trong photos[] được tính 1 tấm như v1.
     * @param array<int,array> $byId ảnh của đơn theo id
     * @return list<array<string,mixed>>
     */
    public static function legacyItems(array $in, array $byId): array
    {
        $fit = ($in['fit_mode'] ?? 'fill') === 'fit' ? 'fit' : 'fill';
        $addons = [];
        if (!empty($in['laminate'])) {
            $lam = Db::one("SELECT id FROM addons WHERE code = 'laminate'");
            if ($lam) {
                $addons[] = (int) $lam['id'];
            }
        }
        $lines = [];
        foreach ((array) ($in['photos'] ?? []) as $line) {
            $pid = (int) ($line['id'] ?? 0);
            if (isset($byId[$pid])) {
                $lines[$pid] = ['photo_id' => $pid, 'size_id' => (int) ($in['size_id'] ?? 0), 'qty' => $line['qty'] ?? 1, 'crop' => $line['crop'] ?? null, 'fit_mode' => $fit, 'addons' => $addons];
            }
        }
        foreach ($byId as $pid => $_) {
            $lines[$pid] ??= ['photo_id' => $pid, 'size_id' => (int) ($in['size_id'] ?? 0), 'qty' => 1, 'crop' => null, 'fit_mode' => $fit, 'addons' => $addons];
        }
        return array_values($lines);
    }

    /**
     * Kiểm và chuẩn hoá các dòng khách gửi. Dòng 0 tấm bị bỏ; ảnh không thuộc đơn bị bỏ qua.
     * @param array<int,array> $byId
     * @param array<string,string> $errors
     * @return list<array{photo:array, size:array, qty:int, fit:string, crop:?array, addons:list<array>}>
     */
    private static function cleanItems(array $raw, array $byId, array &$errors): array
    {
        $addons = [];
        foreach (Catalog::addons() as $a) {
            $addons[(int) $a['id']] = $a;
        }
        $out = [];
        if (count($raw) > self::MAX_LINES) {
            $errors['photos'] = 'too_many';
            return [];
        }
        foreach ($raw as $line) {
            if (!is_array($line)) {
                continue;
            }
            $pid = (int) ($line['photo_id'] ?? 0);
            if (!isset($byId[$pid])) {
                continue;
            }
            $q = $line['qty'] ?? 0;
            if (!is_numeric($q) || (int) $q < 0 || (int) $q > Pricing::MAX_LINE_QTY) {
                $errors['photos'] = 'qty';
                continue;
            }
            $q = (int) $q;
            if ($q === 0) {
                continue;
            }
            $size = Catalog::size((int) ($line['size_id'] ?? 0));
            if ($size === null || $size['product_type'] !== 'print') {
                $errors['size'] = 'invalid';
                continue;
            }
            $lineAddons = [];
            foreach (array_unique(array_map('intval', (array) ($line['addons'] ?? []))) as $aid) {
                if (!isset($addons[$aid]) || !Catalog::addonApplies($addons[$aid], 'print', (int) $size['id'])) {
                    $errors['addon'] = 'invalid';
                    continue 2;
                }
                $lineAddons[] = $addons[$aid];
            }
            $out[] = [
                'photo' => $byId[$pid],
                'size' => $size,
                'qty' => $q,
                'fit' => ($line['fit_mode'] ?? 'fill') === 'fit' ? 'fit' : 'fill',
                'crop' => is_array($line['crop'] ?? null) ? $line['crop'] : null,
                'addons' => $lineAddons,
            ];
        }
        return $out;
    }

    /**
     * Số tờ A4 ước tính của các dòng: ghép theo từng chất liệu bằng chính thuật toán ghép khổ.
     * @param list<array{w:int|float, h:int|float, qty:int, media:int, key:string}> $pieces
     */
    public static function estimateSheets(array $pieces): int
    {
        $byMedia = [];
        foreach ($pieces as $p) {
            $m = (int) $p['media'];
            $k = (string) $p['key'];
            if (isset($byMedia[$m][$k])) {
                $byMedia[$m][$k]['qty'] += (int) $p['qty'];
            } else {
                $byMedia[$m][$k] = ['key' => $k, 'w' => $p['w'], 'h' => $p['h'], 'qty' => (int) $p['qty']];
            }
        }
        $n = 0;
        foreach ($byMedia as $group) {
            $n += Imposition::sheetCount(array_values($group), Settings::imposition());
        }
        return $n;
    }

    /**
     * Tóm tắt đơn để hiện trong danh sách: "2×10×15 · 1×13×18 · Ép plastic ×3".
     * @param list<array{size_name:string, qty:int, addons:list<array{name:string}>}> $lines
     */
    public static function summarize(array $lines): string
    {
        $sizes = [];
        $adds = [];
        foreach ($lines as $l) {
            $sizes[$l['size_name']] = ($sizes[$l['size_name']] ?? 0) + (int) $l['qty'];
            foreach ($l['addons'] as $a) {
                $adds[$a['name']] = ($adds[$a['name']] ?? 0) + (int) $l['qty'];
            }
        }
        $parts = [];
        foreach ($sizes as $name => $q) {
            $parts[] = $q . '×' . $name;
        }
        foreach ($adds as $name => $q) {
            $parts[] = $name . ' ×' . $q;
        }
        return mb_substr(implode(' · ', $parts), 0, 300);
    }

    /**
     * Khách chốt đơn. Kiểm toàn bộ dữ liệu, tính tiền theo bảng giá hiện tại, giữ đơn trong hold_minutes phút.
     *
     * Dữ liệu: items[] = {photo_id, size_id, qty, addons[], fit_mode, crop{x,y,w,h}}, coupon, method, zone_id, address,
     * slot, name, phone, note. (Dạng v1 size_id + photos[] + laminate vẫn được nhận.)
     * @return array{order:array, errors:array<string,string>}
     */
    public static function submit(array $order, array $in): array
    {
        if ($order['status'] !== 'draft') {
            throw new HttpException(409, 'already_submitted');
        }
        $errors = [];
        if (Settings::get('accepting') !== '1') {
            throw new HttpException(503, 'not_accepting');
        }
        if (!Settings::bankReady()) {
            throw new HttpException(503, 'payment_not_configured');
        }
        $byId = [];
        foreach (self::photos((int) $order['id']) as $p) {
            $byId[(int) $p['id']] = $p;
        }
        $raw = isset($in['items']) ? (array) $in['items'] : self::legacyItems($in, $byId);
        $items = self::cleanItems($raw, $byId, $errors);
        $qtyTotal = array_sum(array_column($items, 'qty'));
        if (!isset($errors['photos'])) {
            if ($qtyTotal < 1 && !isset($errors['size'])) {
                $errors['photos'] = 'empty';
            } elseif ($qtyTotal > self::MAX_QTY_TOTAL) {
                $errors['photos'] = 'too_many';
            }
        }

        $method = ($in['method'] ?? '') === 'ship' ? 'ship' : (($in['method'] ?? '') === 'pickup' ? 'pickup' : '');
        if ($method === '') {
            $errors['method'] = 'required';
        }
        $zone = null;
        $address = trim((string) ($in['address'] ?? ''));
        if ($method === 'ship') {
            $zone = Db::one('SELECT * FROM zones WHERE id = ? AND enabled = 1', [(int) ($in['zone_id'] ?? 0)]);
            if ($zone === null) {
                $errors['zone'] = 'invalid';
            }
            if (mb_strlen($address) < 5 || mb_strlen($address) > 300) {
                $errors['address'] = 'invalid';
            }
        } else {
            $address = '';
        }

        $name = trim(preg_replace('/\s+/u', ' ', (string) ($in['name'] ?? '')) ?? '');
        $phone = Phone::normalize((string) ($in['phone'] ?? ''));

        $pricingLines = array_map(fn ($it) => [
            'size_id' => (int) $it['size']['id'], 'qty' => $it['qty'], 'addons' => array_map(fn ($a) => (int) $a['id'], $it['addons']), 'type' => 'print',
        ], $items);
        $catalog = Catalog::pricing();
        $couponCode = Coupons::normalize((string) ($in['coupon'] ?? ''));
        $coupon = null;
        if ($couponCode !== '' && $items) {
            $plain = Pricing::compute($pricingLines, $catalog, null, null, 0);
            $c = Coupons::find($couponCode);
            $eligible = $c ? Pricing::compute($pricingLines, $catalog, Coupons::forPricing($c), null, 0)['eligible'] : 0;
            $chk = Coupons::check($couponCode, $plain['subtotal'], $eligible, $phone, (int) $order['id']);
            if ($chk['ok']) {
                $coupon = $chk['coupon'];
            } else {
                $errors['coupon'] = (string) $chk['error'];
            }
        }

        $sheets = self::estimateSheets(array_map(fn ($it) => [
            'key' => (string) $it['size']['id'], 'w' => (int) $it['size']['w_mm'], 'h' => (int) $it['size']['h_mm'],
            'qty' => $it['qty'], 'media' => (int) ($it['size']['media_id'] ?? 1),
        ], $items));
        $slot = (string) ($in['slot'] ?? '');
        if (!Schedule::isValid($slot, Schedule::current(max(1, $sheets)))) {
            $errors['slot'] = 'unavailable';
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'invalid';
        }
        if ($phone === null) {
            $errors['phone'] = 'invalid';
        }
        $note = trim((string) ($in['note'] ?? ''));
        if (mb_strlen($note) > 500) {
            $errors['note'] = 'too_long';
        }
        if ($errors) {
            return ['order' => $order, 'errors' => self::ordered($errors)];
        }

        $quote = Pricing::compute($pricingLines, $catalog, $coupon ? Coupons::forPricing($coupon) : null, $zone ? (int) $zone['fee'] : null, Settings::int('free_ship_from'));
        $summary = self::summarize(array_map(fn ($it) => [
            'size_name' => (string) $it['size']['name'], 'qty' => $it['qty'],
            'addons' => array_map(fn ($a) => ['name' => Catalog::name((string) $a['names'], (string) $a['code'], 'vi')], $it['addons']),
        ], $items));

        $result = Db::tx(function () use ($order, $items, $byId, $quote, $coupon, $phone, $sheets, $summary, $method, $zone, $address, $slot, $name, $note): array {
            $locked = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$order['id']]);
            if ($locked['status'] !== 'draft') {
                throw new HttpException(409, 'already_submitted');
            }
            if ($coupon !== null) {
                // Khoá dòng mã giảm giá rồi đếm lại lượt dùng: hai khách dùng lượt cuối cùng lúc thì chỉ một người được
                $chk = Coupons::check((string) $coupon['code'], $quote['subtotal'], null, $phone, (int) $order['id'], true);
                if (!$chk['ok']) {
                    return ['error' => (string) $chk['error']];
                }
            }
            $used = [];
            $now = Clock::sql();
            foreach ($items as $i => $it) {
                $p = $it['photo'];
                $s = $it['size'];
                $crop = Images::sanitizeCrop($it['crop'], (int) $p['w_px'], (int) $p['h_px'], (int) $s['w_mm'], (int) $s['h_mm'], $it['fit']);
                $low = Images::isLowRes((int) $p['w_px'], (int) $p['h_px'], $crop, (int) $s['w_mm'], (int) $s['h_mm']);
                $line = $quote['lines'][$i];
                Db::insert('order_items', [
                    'order_id' => $order['id'],
                    'photo_id' => $p['id'],
                    'product_type' => 'print',
                    'size_id' => $s['id'],
                    'size_name' => $s['name'],
                    'w_mm' => $s['w_mm'],
                    'h_mm' => $s['h_mm'],
                    'media_id' => $s['media_id'] ?? 1,
                    'qty' => $it['qty'],
                    'unit_price' => $line['unit'],
                    'addon_price' => $line['addon_unit'],
                    'line_total' => $line['total'],
                    'addons' => $it['addons'] ? json_encode(array_map(fn ($a) => [
                        'id' => (int) $a['id'], 'code' => (string) $a['code'], 'name' => Catalog::name((string) $a['names'], (string) $a['code'], 'vi'), 'price' => (int) $a['price'],
                    ], $it['addons']), JSON_UNESCAPED_UNICODE) : null,
                    'fit_mode' => $it['fit'],
                    'crop_x' => round($crop['x'], 4),
                    'crop_y' => round($crop['y'], 4),
                    'crop_w' => round($crop['w'], 4),
                    'crop_h' => round($crop['h'], 4),
                    'low_res' => $low ? 1 : 0,
                    'sort' => $i,
                    'created_at' => $now,
                ]);
                $used[(int) $p['id']] = true;
            }
            // Ảnh không nằm trong dòng nào bị xoá khỏi đơn
            $sort = 0;
            foreach ($byId as $pid => $p) {
                if (!isset($used[$pid])) {
                    Db::run('DELETE FROM order_photos WHERE id = ?', [$pid]);
                    Images::delete($p['file']);
                } else {
                    Db::run('UPDATE order_photos SET sort = ? WHERE id = ?', [$sort++, $pid]);
                }
            }
            Db::run("UPDATE counters SET v = LAST_INSERT_ID(v + 1) WHERE k = 'order_no'");
            $n = (int) Db::value('SELECT LAST_INSERT_ID()');
            $code = 'IA' . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
            $t = Clock::now();
            Db::run(
                'UPDATE orders SET code = ?, status = ?, name = ?, phone = ?, note = ?, method = ?, pay_method = ?, zone_id = ?, zone_name = ?,
                 address = ?, slot_at = ?, qty_total = ?, sheets_est = ?, summary = ?, subtotal = ?, coupon_id = ?, coupon_code = ?, discount = ?,
                 ship_fee = ?, total = ?, expires_at = ?, submitted_at = ?, updated_at = ? WHERE id = ?',
                [
                    $code, 'pending', $name, $phone, $note !== '' ? $note : null, $method, 'bank', $zone['id'] ?? null, $zone['name'] ?? null,
                    $address !== '' ? $address : null, $slot . ':00', $quote['qty'], $sheets, $summary, $quote['subtotal'],
                    $coupon['id'] ?? null, $coupon['code'] ?? null, $quote['discount'], $quote['ship_fee'], $quote['total'],
                    Clock::sql($t->modify('+' . max(1, Settings::int('hold_minutes')) . ' minutes')),
                    Clock::sql($t), Clock::sql($t), $order['id'],
                ]
            );
            self::event((int) $order['id'], 'draft', 'pending', 'khách');
            return ['order' => self::find((int) $order['id'])];
        });
        if (isset($result['error'])) {
            return ['order' => $order, 'errors' => ['coupon' => $result['error']]];
        }
        return ['order' => $result['order'], 'errors' => []];
    }

    /** @param array<string,string> $errors  @return array<string,string> lỗi theo thứ tự các ô trên trang */
    private static function ordered(array $errors): array
    {
        $order = ['size', 'photos', 'addon', 'method', 'zone', 'address', 'coupon', 'slot', 'name', 'phone', 'note'];
        $out = [];
        foreach ($order as $k) {
            if (isset($errors[$k])) {
                $out[$k] = $errors[$k];
            }
        }
        return $out + $errors;
    }

    /**
     * Chủ tiệm sửa một dòng trước khi in (đổi khổ / số lượng; số lượng 0 = bỏ dòng). Tính lại giá theo bảng giá hiện tại,
     * ghi lịch sử. Đơn đã trả tiền: chênh lệch thành khoản cần thu thêm (VietQR mới) hoặc khoản cần hoàn.
     * Phí giao giữ như lúc đặt.
     */
    public static function editItem(int $orderId, int $itemId, int $sizeId, int $qty, string $actor, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new HttpException(422, 'reason_required');
        }
        if ($qty < 0 || $qty > Pricing::MAX_LINE_QTY) {
            throw new HttpException(422, 'qty');
        }
        return Db::tx(function () use ($orderId, $itemId, $sizeId, $qty, $actor, $reason): array {
            $o = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($o === null) {
                throw new HttpException(404, 'not_found');
            }
            if (!in_array($o['status'], self::EDITABLE, true)) {
                throw new HttpException(409, 'not_editable');
            }
            $items = Db::all('SELECT i.*, p.w_px, p.h_px FROM order_items i LEFT JOIN order_photos p ON p.id = i.photo_id WHERE i.order_id = ? ORDER BY i.sort, i.id', [$orderId]);
            $target = null;
            foreach ($items as $it) {
                if ((int) $it['id'] === $itemId) {
                    $target = $it;
                }
            }
            if ($target === null) {
                throw new HttpException(404, 'not_found');
            }
            $size = Catalog::size($sizeId, false);
            if ($size === null || $size['product_type'] !== $target['product_type']) {
                throw new HttpException(422, 'invalid_size');
            }
            if ($qty === 0 && count($items) === 1) {
                throw new HttpException(422, 'last_line');
            }
            $before = sprintf('%d×%s', $target['qty'], $target['size_name']);
            if ($qty === 0) {
                Db::run('DELETE FROM order_items WHERE id = ?', [$itemId]);
            } else {
                $set = ['size_id' => $size['id'], 'size_name' => $size['name'], 'w_mm' => $size['w_mm'], 'h_mm' => $size['h_mm'], 'media_id' => $size['media_id'] ?? 1, 'qty' => $qty];
                if ((int) $target['size_id'] !== (int) $size['id'] && $target['w_px'] !== null) {
                    $old = ['x' => (float) $target['crop_x'], 'y' => (float) $target['crop_y'], 'w' => (float) $target['crop_w'], 'h' => (float) $target['crop_h']];
                    $crop = Images::sanitizeCrop($old, (int) $target['w_px'], (int) $target['h_px'], (int) $size['w_mm'], (int) $size['h_mm'], (string) $target['fit_mode']);
                    $set += ['crop_x' => round($crop['x'], 4), 'crop_y' => round($crop['y'], 4), 'crop_w' => round($crop['w'], 4), 'crop_h' => round($crop['h'], 4)];
                    $set['low_res'] = Images::isLowRes((int) $target['w_px'], (int) $target['h_px'], $crop, (int) $size['w_mm'], (int) $size['h_mm']) ? 1 : 0;
                }
                $cols = implode(', ', array_map(fn ($k) => "$k = :$k", array_keys($set)));
                Db::run("UPDATE order_items SET $cols WHERE id = :id", $set + ['id' => $itemId]);
            }
            $after = $qty === 0 ? 'bỏ dòng' : sprintf('%d×%s', $qty, $size['name']);
            self::reprice($o, $actor, sprintf('Sửa dòng: %s → %s. Lý do: %s', $before, $after, $reason));
            return self::find($orderId);
        });
    }

    /** Tính lại tiền các dòng của đơn (trong giao dịch đang mở) và tạo khoản thu thêm / hoàn nếu đơn đã trả tiền. */
    private static function reprice(array $o, string $actor, string $note): void
    {
        $orderId = (int) $o['id'];
        $items = Db::all('SELECT * FROM order_items WHERE order_id = ? ORDER BY sort, id', [$orderId]);
        $catalog = Catalog::pricing(false);
        $lines = [];
        foreach ($items as $it) {
            $addons = json_decode((string) $it['addons'], true) ?: [];
            foreach ($addons as $a) {
                // Tuỳ chọn đã bị xoá khỏi danh mục: giữ giá lúc đặt
                $catalog['addons'][(int) $a['id']] ??= ['price' => (int) $a['price']];
            }
            $lines[] = ['size_id' => (int) $it['size_id'], 'qty' => (int) $it['qty'], 'addons' => array_map(fn ($a) => (int) $a['id'], $addons), 'type' => (string) $it['product_type']];
        }
        $coupon = $o['coupon_id'] ? Db::one('SELECT * FROM coupons WHERE id = ?', [$o['coupon_id']]) : null;
        $q = Pricing::compute($lines, $catalog, $coupon ? Coupons::forPricing($coupon) : null, null, 0);
        foreach ($items as $i => $it) {
            $l = $q['lines'][$i];
            Db::run('UPDATE order_items SET unit_price = ?, addon_price = ?, line_total = ? WHERE id = ?', [$l['unit'], $l['addon_unit'], $l['total'], $it['id']]);
        }
        $ship = (int) $o['ship_fee'];
        $total = $q['subtotal'] - $q['discount'] + $ship;
        $summary = self::summarize(array_map(fn ($it) => [
            'size_name' => (string) $it['size_name'], 'qty' => (int) $it['qty'], 'addons' => json_decode((string) $it['addons'], true) ?: [],
        ], $items));
        $sheets = self::estimateSheets(array_map(fn ($it) => ['key' => (string) $it['size_id'], 'w' => (int) $it['w_mm'], 'h' => (int) $it['h_mm'], 'qty' => (int) $it['qty'], 'media' => (int) ($it['media_id'] ?? 1)], $items));
        Db::run(
            'UPDATE orders SET qty_total = ?, sheets_est = ?, summary = ?, subtotal = ?, discount = ?, total = ?, updated_at = ? WHERE id = ?',
            [$q['qty'], $sheets, $summary, $q['subtotal'], $q['discount'], $total, Clock::sql(), $orderId]
        );
        $oldTotal = (int) $o['total'];
        $note .= sprintf(' · Tổng %s → %s', Pricing::vnd($oldTotal), Pricing::vnd($total));
        self::event($orderId, $o['status'], $o['status'], $actor, $note);

        // Đơn đã trả tiền: huỷ các khoản đang mở rồi tạo một khoản mới theo chênh lệch giữa tổng mới và tiền đã trả.
        // (Đơn chưa trả tiền: khách chỉ cần chuyển theo tổng mới, không tạo khoản riêng.)
        if ($o['status'] === 'paid') {
            Db::run("UPDATE order_adjustments SET status = 'void', done_at = ? WHERE order_id = ? AND status = 'open'", [Clock::sql(), $orderId]);
            $diff = $total - self::netPaid($o);
            if ($diff > 0) {
                self::addAdjustment($orderId, 'charge', $diff, 'Sửa đơn: cần thu thêm', $actor);
            } elseif ($diff < 0) {
                self::addAdjustment($orderId, 'refund', -$diff, 'Sửa đơn: cần hoàn lại', $actor);
            }
        }
    }

    /** Số tiền khách đã trả cho đơn (paid_amount, gồm cả tiền admin xác nhận tay), trừ các khoản đã hoàn. */
    public static function netPaid(array $o): int
    {
        $refunded = (int) Db::value("SELECT COALESCE(SUM(amount),0) FROM order_adjustments WHERE order_id = ? AND kind = 'refund' AND status = 'done'", [$o['id']]);
        return (int) $o['paid_amount'] - $refunded;
    }

    public static function addAdjustment(int $orderId, string $kind, int $amount, string $reason, string $actor, string $status = 'open', ?string $ref = null): int
    {
        if (!in_array($kind, ['charge', 'refund'], true) || $amount <= 0) {
            throw new \InvalidArgumentException('adjustment');
        }
        return Db::insert('order_adjustments', [
            'order_id' => $orderId, 'kind' => $kind, 'amount' => $amount, 'reason' => mb_substr($reason, 0, 300), 'status' => $status,
            'ref' => $ref !== null ? mb_substr($ref, 0, 64) : null, 'actor' => mb_substr($actor, 0, 60), 'created_at' => Clock::sql(),
            'done_at' => $status === 'done' ? Clock::sql() : null,
        ]);
    }

    /**
     * Ghi nhận đã hoàn tiền cho khách (chủ tiệm chuyển tay ngoài hệ thống). Nếu có khoản "cần hoàn" đang mở thì đóng khoản đó.
     */
    public static function recordRefund(int $orderId, int $amount, string $reason, string $ref, string $actor): void
    {
        if ($amount <= 0) {
            throw new HttpException(422, 'amount');
        }
        if (trim($reason) === '') {
            throw new HttpException(422, 'reason_required');
        }
        Db::tx(function () use ($orderId, $amount, $reason, $ref, $actor): void {
            $o = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($o === null) {
                throw new HttpException(404, 'not_found');
            }
            if ($amount > self::netPaid($o)) {
                throw new HttpException(422, 'more_than_paid');
            }
            $open = Db::one("SELECT * FROM order_adjustments WHERE order_id = ? AND kind = 'refund' AND status = 'open' ORDER BY id LIMIT 1", [$orderId]);
            if ($open !== null && (int) $open['amount'] === $amount) {
                Db::run("UPDATE order_adjustments SET status = 'done', ref = ?, done_at = ?, reason = CONCAT(reason, ' · ', ?) WHERE id = ?", [mb_substr($ref, 0, 64) ?: null, Clock::sql(), mb_substr($reason, 0, 100), $open['id']]);
            } else {
                self::addAdjustment($orderId, 'refund', $amount, $reason, $actor, 'done', $ref !== '' ? $ref : null);
            }
            self::event($orderId, $o['status'], $o['status'], $actor, sprintf('Đã hoàn %s. %s%s', Pricing::vnd($amount), $reason, $ref !== '' ? ' (GD ' . $ref . ')' : ''));
        });
    }

    /** Admin ghi nhận đã thu khoản thu thêm (tiền mặt hoặc chuyển khoản không tự khớp). */
    public static function settleCharge(int $orderId, int $adjId, string $actor, string $ref = ''): void
    {
        Db::tx(function () use ($orderId, $adjId, $actor, $ref): void {
            $o = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            $a = Db::one("SELECT * FROM order_adjustments WHERE id = ? AND order_id = ? AND kind = 'charge' AND status = 'open'", [$adjId, $orderId]);
            if ($o === null || $a === null) {
                throw new HttpException(404, 'not_found');
            }
            Db::run("UPDATE order_adjustments SET status = 'done', ref = ?, done_at = ? WHERE id = ?", [$ref !== '' ? mb_substr($ref, 0, 64) : null, Clock::sql(), $adjId]);
            Db::run('UPDATE orders SET paid_amount = paid_amount + ?, updated_at = ? WHERE id = ?', [$a['amount'], Clock::sql(), $orderId]);
            self::event($orderId, $o['status'], $o['status'], $actor, 'Đã thu thêm ' . Pricing::vnd((int) $a['amount']));
        });
    }

    /** Đổi trạng thái có kiểm tra. Trả về đơn sau khi đổi. */
    public static function transition(int $orderId, string $to, string $actor, ?string $note = null, array $extra = []): array
    {
        return Db::tx(function () use ($orderId, $to, $actor, $note, $extra): array {
            $o = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($o === null) {
                throw new HttpException(404, 'not_found');
            }
            if (!self::canTransition($o['status'], $to) || ($to === 'shipping' && $o['method'] !== 'ship')) {
                throw new HttpException(409, 'bad_transition');
            }
            $set = ['status' => $to, 'updated_at' => Clock::sql()] + $extra;
            if ($to === 'paid' && $o['paid_at'] === null) {
                $set['paid_at'] = Clock::sql();
            }
            if ($to === 'paid' && !isset($set['paid_amount']) && (int) $o['paid_amount'] < (int) $o['total']) {
                // Admin xác nhận đã nhận đủ (tiền mặt, chuyển khoản không qua webhook…): ghi nhận số tiền đơn
                $set['paid_amount'] = (int) $o['total'];
            }
            $cols = implode(', ', array_map(fn ($k) => "$k = :$k", array_keys($set)));
            Db::run("UPDATE orders SET $cols WHERE id = :id", $set + ['id' => $orderId]);
            self::event($orderId, $o['status'], $to, $actor, $note);
            return self::find($orderId);
        });
    }

    public static function event(int $orderId, ?string $from, string $to, string $actor, ?string $note = null): void
    {
        Db::insert('order_events', [
            'order_id' => $orderId,
            'from_status' => $from,
            'to_status' => $to,
            'actor' => mb_substr($actor, 0, 60),
            'note' => $note !== null ? mb_substr($note, 0, 300) : null,
            'created_at' => Clock::sql(),
        ]);
    }

    public static function events(int $orderId): array
    {
        return Db::all('SELECT * FROM order_events WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    /** Đơn chờ tiền quá hạn → hết hạn. */
    public static function expireStale(): int
    {
        $ids = Db::all("SELECT id FROM orders WHERE status = 'pending' AND expires_at < ?", [Clock::sql()]);
        $n = 0;
        foreach ($ids as $r) {
            try {
                self::transition((int) $r['id'], 'expired', 'hệ thống');
                $n++;
            } catch (HttpException) {
                // đã đổi trạng thái ở nơi khác
            }
        }
        return $n;
    }

    /** Ảnh gốc và tệp in được xoá sau 7 ngày; bản nháp bỏ dở bị xoá sau 1 ngày. */
    public static function cleanup(): array
    {
        $now = Clock::now();
        $drafts = Db::all("SELECT id FROM orders WHERE status = 'draft' AND created_at < ?", [Clock::sql($now->modify('-1 day'))]);
        foreach ($drafts as $d) {
            foreach (self::photos((int) $d['id']) as $p) {
                Images::delete($p['file']);
            }
            Db::run('DELETE FROM orders WHERE id = ?', [$d['id']]);
        }
        $old = Db::all(
            "SELECT DISTINCT o.id FROM orders o JOIN order_photos p ON p.order_id = o.id
             WHERE o.status <> 'draft' AND o.created_at < ? AND p.file <> ''",
            [Clock::sql($now->modify('-7 days'))]
        );
        foreach ($old as $o) {
            foreach (self::photos((int) $o['id']) as $p) {
                Images::delete($p['file']);
            }
            Db::run("UPDATE order_photos SET file = '' WHERE order_id = ?", [$o['id']]);
            self::removePrintDir((int) $o['id']);
        }
        return ['drafts' => count($drafts), 'photos' => count($old)];
    }

    public static function removePrintDir(int $orderId): void
    {
        $dir = Config::storage('print') . '/' . $orderId;
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }
}
