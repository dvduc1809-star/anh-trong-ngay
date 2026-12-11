<?php
declare(strict_types=1);

namespace App;

final class Orders
{
    public const STATUSES = ['draft', 'pending', 'pending_cash', 'expired', 'review', 'paid', 'printing', 'printed', 'ready', 'shipping', 'done', 'cancelled'];

    /** Các bước chuyển trạng thái hợp lệ (SPEC 2). */
    public const TRANSITIONS = [
        'draft' => ['pending', 'pending_cash'],
        'pending' => ['paid', 'review', 'expired', 'cancelled'],
        'pending_cash' => ['paid', 'done', 'cancelled'],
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

    /** Trạng thái còn được sửa đơn (trước khi in). */
    public const EDITABLE = ['pending', 'pending_cash', 'review', 'paid'];

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /** Bước kế tiếp admin bấm được (đơn giao đi qua "đang giao"). */
    public static function nextStatus(array $o): ?string
    {
        return match ($o['status']) {
            'pending', 'expired', 'review', 'pending_cash' => 'paid',
            'paid' => 'printing',
            'printing' => 'printed',
            'printed' => 'ready',
            'ready' => $o['method'] === 'ship' ? 'shipping' : 'done',
            'shipping' => 'done',
            default => null,
        };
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

    /** @return array<int, array> */
    public static function photosById(int $orderId): array
    {
        $out = [];
        foreach (self::photos($orderId) as $p) {
            $out[(int) $p['id']] = $p;
        }
        return $out;
    }

    public static function items(int $orderId): array
    {
        return Db::all('SELECT * FROM order_items WHERE order_id = ? ORDER BY sort, id', [$orderId]);
    }

    /** Danh sách tuỳ chọn thêm đã lưu ở một dòng. */
    public static function itemAddons(array $item): array
    {
        $a = json_decode((string) ($item['addons'] ?? ''), true);
        return is_array($a) ? $a : [];
    }

    /** Số tiền khách còn phải trả (dương) hoặc tiệm cần hoàn (âm). */
    public static function amountDue(array $o): int
    {
        return (int) $o['total'] - ((int) $o['paid_amount'] - (int) $o['refunded_amount']);
    }

    /**
     * Ảnh khách tải lên. $kind: 'photo' (ảnh in thường, hiện ở lưới ảnh) | 'part' (ảnh dùng trong polaroid / collage / sticker,
     * không hiện ở lưới ảnh in thường — giai đoạn 7).
     */
    public static function addPhoto(array $order, array $stored, string $origName, ?string $takenAt = null, ?string $faces = null, string $kind = 'photo'): array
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
            'kind' => $kind === 'part' ? 'part' : 'photo',
            'file' => $stored['file'],
            'orig_name' => mb_substr($origName !== '' ? $origName : 'anh.jpg', 0, 200),
            'w_px' => $stored['w'],
            'h_px' => $stored['h'],
            'taken_at' => $takenAt ?? ($stored['taken_at'] ?? null),
            'icc' => $stored['icc'] ?? null,
            'color' => $stored['color'] ?? 'srgb',
            'faces' => $faces,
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
        // Ảnh thẻ: ảnh gốc và ảnh đã xử lý luôn đi cùng nhau
        $ids = [$photoId];
        if (($p['kind'] ?? 'photo') === IdPhoto::KIND_OUT && $p['src_id'] !== null) {
            $ids[] = (int) $p['src_id'];
        } elseif (($p['kind'] ?? 'photo') === IdPhoto::KIND_SRC) {
            foreach (Db::all('SELECT id FROM order_photos WHERE order_id = ? AND src_id = ?', [$order['id'], $photoId]) as $r) {
                $ids[] = (int) $r['id'];
            }
        }
        foreach ($ids as $id) {
            $row = Db::one('SELECT * FROM order_photos WHERE id = ? AND order_id = ?', [$id, $order['id']]);
            if ($row === null) {
                continue;
            }
            Db::run('DELETE FROM order_items WHERE order_id = ? AND photo_id = ?', [$order['id'], $id]);
            Db::run('DELETE FROM order_photos WHERE id = ?', [$id]);
            Images::delete($row['file']);
        }
    }

    /**
     * Ảnh thẻ (SPEC 4 bước 5): lưu ảnh gốc (đã mã hoá lại) và ảnh đã xử lý (đúng điểm ảnh của mẫu ở 300 DPI) cùng tham số.
     * $replace: id ảnh đã xử lý cũ (khách chỉnh lại) — cặp ảnh cũ bị xoá sau khi lưu cặp mới.
     * @return array dòng order_photos của ảnh đã xử lý
     */
    public static function addIdPhoto(array $order, array $src, array $out, string $origName, array $meta, ?int $replace = null): array
    {
        $files = [$src['file'], $out['file']];
        if ($order['status'] !== 'draft') {
            array_map([Images::class, 'delete'], $files);
            throw new HttpException(409, 'not_draft');
        }
        $old = null;
        if ($replace !== null) {
            $old = Db::one('SELECT * FROM order_photos WHERE id = ? AND order_id = ? AND kind = ?', [$replace, $order['id'], IdPhoto::KIND_OUT]);
            if ($old === null) {
                array_map([Images::class, 'delete'], $files);
                throw new HttpException(404, 'not_found');
            }
        }
        $count = (int) Db::value('SELECT COUNT(*) FROM order_photos WHERE order_id = ?', [$order['id']]) - ($old !== null ? 2 : 0);
        if ($count + 2 > Settings::int('max_photos')) {
            array_map([Images::class, 'delete'], $files);
            throw new HttpException(422, 'too_many_photos');
        }
        $now = Clock::sql();
        $row = fn (array $st, string $kind, ?int $srcId, ?string $metaJson, string $name): array => [
            'order_id' => $order['id'], 'kind' => $kind, 'src_id' => $srcId, 'file' => $st['file'], 'orig_name' => mb_substr($name, 0, 200),
            'w_px' => $st['w'], 'h_px' => $st['h'], 'taken_at' => $st['taken_at'] ?? null, 'icc' => $st['icc'] ?? null,
            'color' => $st['color'] ?? 'srgb', 'meta' => $metaJson, 'sort' => $count, 'created_at' => $now,
        ];
        $name = $origName !== '' ? $origName : 'anh-the.jpg';
        $srcId = Db::insert('order_photos', $row($src, IdPhoto::KIND_SRC, null, null, $name));
        $outId = Db::insert('order_photos', $row($out, IdPhoto::KIND_OUT, $srcId, (string) json_encode($meta), $name));
        if ($old !== null) {
            // giữ số bộ / tuỳ chọn của dòng cũ (nếu bản nháp đã có dòng, vd sau "In lại đơn này")
            Db::run('UPDATE order_items SET photo_id = ? WHERE order_id = ? AND photo_id = ?', [$outId, $order['id'], $old['id']]);
            self::removePhoto($order, (int) $old['id']);
        }
        Db::run('UPDATE orders SET updated_at = ? WHERE id = ?', [$now, $order['id']]);
        return Db::one('SELECT * FROM order_photos WHERE id = ?', [$outId]);
    }

    /** Tổng số tấm in của một dòng (ảnh thẻ: số bộ × số tấm mỗi bộ). */
    public static function pieceCount(array $item): int
    {
        return (int) $item['qty'] * max(1, (int) ($item['pieces'] ?? 1));
    }

    /**
     * Báo giá cho bản nháp (trang đặt in gọi mỗi khi giỏ thay đổi / khách nhập mã giảm giá).
     * @return array{items:array, errors:array, quote:array}
     */
    public static function quoteDraft(array $order, array $in): array
    {
        $cart = Cart::items($in['lines'] ?? [], self::photosById((int) $order['id']));
        $zoneFee = null;
        if (($in['method'] ?? '') === 'ship') {
            $zone = Db::one('SELECT * FROM zones WHERE id = ? AND enabled = 1', [(int) ($in['zone_id'] ?? 0)]);
            $zoneFee = $zone ? (int) $zone['fee'] : null;
        }
        return ['items' => $cart['items'], 'errors' => $cart['errors'], 'quote' => Cart::quote($cart['items'], (string) ($in['coupon'] ?? ''), null, $zoneFee)];
    }

    /**
     * Khách chốt đơn. Kiểm toàn bộ dữ liệu, tính tiền theo bảng giá hiện tại, giữ đơn trong hold_minutes phút.
     * @return array{order:array, errors:array<string,string>}
     */
    public static function submit(array $order, array $in): array
    {
        if ($order['status'] !== 'draft') {
            throw new HttpException(409, 'already_submitted');
        }
        if (Settings::get('accepting') !== '1') {
            throw new HttpException(503, 'not_accepting');
        }
        $pay = ($in['pay'] ?? 'bank') === 'cash' ? 'cash' : 'bank';
        if ($pay === 'bank' && !Settings::bankReady()) {
            throw new HttpException(503, 'payment_not_configured');
        }
        $photos = self::photosById((int) $order['id']);
        $cart = Cart::items($in['lines'] ?? [], $photos);
        $errors = $cart['errors'];
        $items = $cart['items'];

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
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'invalid';
        }
        $phone = Phone::normalize((string) ($in['phone'] ?? ''));
        if ($phone === null) {
            $errors['phone'] = 'invalid';
        }
        $note = trim((string) ($in['note'] ?? ''));
        if (mb_strlen($note) > 500) {
            $errors['note'] = 'too_long';
        }
        // Liên hệ thêm (SPEC 3.7): email không bắt buộc, ứng dụng liên lạc + ID
        $email = Contact::email((string) ($in['email'] ?? ''));
        if ($email === false) {
            $errors['email'] = 'invalid';
            $email = null;
        }
        $app = Contact::app((string) ($in['contact_app'] ?? ''), (string) ($in['contact_id'] ?? ''));
        if ($app['error'] !== null) {
            $errors['contact'] = $app['error'];
        }
        // Kênh nhận thông báo (SPEC 3.7): chỉ kênh đang bật và hợp với số điện thoại / email
        $notify = Notify::chosen($in['notify'] ?? null, Notify::offered(Notify::enabledChannels(), $phone, $email));
        $quote = Cart::quote($items, (string) ($in['coupon'] ?? ''), $phone, $zone ? (int) $zone['fee'] : null);
        if ($quote['coupon'] !== null && !$quote['coupon']['ok']) {
            $errors['coupon'] = (string) $quote['coupon']['reason'];
        }
        if ($pay === 'cash' && $method !== '') {
            $why = Cash::eligible($method, (int) $quote['pricing']['total'], $phone);
            if ($why !== null) {
                $errors['pay'] = $why;
            }
        }
        $slot = (string) ($in['slot'] ?? '');
        if (!Schedule::isValid($slot, Schedule::current(max(1, $quote['sheets'])))) {
            $errors['slot'] = 'unavailable';
        }
        // Giữ thứ tự lỗi giống v1 để giao diện cuộn tới ô lỗi đầu tiên
        $orderKeys = ['size', 'design', 'lines', 'photos', 'method', 'zone', 'address', 'slot', 'name', 'phone', 'email', 'contact', 'note', 'coupon', 'pay'];
        uksort($errors, fn ($a, $b) => array_search($a, $orderKeys, true) <=> array_search($b, $orderKeys, true));
        if ($errors) {
            return ['order' => $order, 'errors' => $errors];
        }

        $p = $quote['pricing'];
        $couponRow = $quote['couponRow'];
        $status = $pay === 'cash' ? 'pending_cash' : 'pending';
        // Ngôn ngữ của khách lúc chốt đơn (khách có thể đổi ngôn ngữ giữa chừng): dùng cho thông báo, biên nhận
        $lang = I18n::valid($in['lang'] ?? null) ? (string) $in['lang'] : (string) $order['lang'];
        $result = Db::tx(function () use ($order, $items, $photos, $p, $quote, $couponRow, $method, $zone, $address, $slot, $name, $phone, $note, $email, $app, $pay, $status, $lang, $notify): array {
            $locked = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$order['id']]);
            if ($locked['status'] !== 'draft') {
                throw new HttpException(409, 'already_submitted');
            }
            if ($couponRow !== null) {
                // Khoá dòng mã để hai đơn cùng lúc không vượt tổng lượt dùng
                $c = Db::one('SELECT * FROM coupons WHERE id = ? FOR UPDATE', [$couponRow['id']]);
                $why = $c === null ? 'not_found' : Coupons::validate($c, Coupons::context($c, $phone, (int) $order['id']));
                if ($why !== null) {
                    return ['errors' => ['coupon' => $why]];
                }
            }
            self::writeItems((int) $order['id'], $items, $p['lines']);
            // Ảnh không nằm trong dòng nào bị bỏ khỏi đơn (giữ ảnh gốc của ảnh thẻ đang dùng: chủ tiệm cần để đối chiếu / chỉnh lại)
            $used = Cart::usedPhotoIds($items);
            foreach ($photos as $pid => $ph) {
                if (!isset($used[$pid])) {
                    Db::run('DELETE FROM order_photos WHERE id = ?', [$pid]);
                    Images::delete($ph['file']);
                }
            }
            Db::run("UPDATE counters SET v = LAST_INSERT_ID(v + 1) WHERE k = 'order_no'");
            $n = (int) Db::value('SELECT LAST_INSERT_ID()');
            $code = 'IA' . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
            $now = Clock::now();
            $slotAt = new \DateTimeImmutable($slot . ':00');
            Db::run(
                'UPDATE orders SET code = ?, status = ?, lang = ?, name = ?, phone = ?, email = ?, contact_app = ?, contact_id = ?, notify = ?, note = ?, method = ?,
                 zone_id = ?, zone_name = ?, address = ?,
                 slot_at = ?, qty_total = ?, sheets = ?, summary = ?, subtotal = ?, coupon_code = ?, discount = ?, ship_fee = ?, ship_discount = ?,
                 total = ?, pay_method = ?, print_after = ?, expires_at = ?, submitted_at = ?, updated_at = ? WHERE id = ?',
                [
                    $code, $status, $lang, $name, $phone, $email, $app['app'], $app['id'], $notify ? implode(',', $notify) : null, $note !== '' ? $note : null, $method,
                    $zone['id'] ?? null, $zone['name'] ?? null,
                    $address !== '' ? $address : null, $slot . ':00', min(65535, Cart::pieces($items)), min(65535, $quote['sheets']), Cart::summary($items), $p['subtotal'],
                    $couponRow['code'] ?? null, $p['discount'], $p['ship_fee'], $p['ship_discount'], $p['total'], $pay,
                    $pay === 'cash' ? Clock::sql(Cash::printAfter(Cash::policy(), Settings::int('cash_print_before_min'), $now, $slotAt)) : null,
                    $pay === 'cash' ? null : Clock::sql($now->modify('+' . max(1, Settings::int('hold_minutes')) . ' minutes')),
                    Clock::sql($now), Clock::sql($now), $order['id'],
                ]
            );
            if ($couponRow !== null) {
                Coupons::hold((int) $couponRow['id'], (int) $order['id'], (string) $phone, $p['discount'] + $p['ship_discount']);
            }
            self::event((int) $order['id'], 'draft', $status, 'khách');
            return ['errors' => []];
        });
        if ($result['errors']) {
            return ['order' => $order, 'errors' => $result['errors']];
        }
        $after = self::find((int) $order['id']);
        if ((int) $after['total'] === 0) {
            // Mã giảm giá 100%: không có gì để thu, đơn được xác nhận luôn
            $after = self::transition((int) $order['id'], 'paid', 'hệ thống', 'Đơn 0 ₫ (giảm giá toàn bộ)');
            Telegram::orderPaid($after);
        } elseif ($status === 'pending_cash') {
            if ($after['print_after'] !== null && $after['print_after'] <= Clock::sql()) {
                Cash::release((int) $after['id']);
                $after = self::find((int) $order['id']);
            }
            Telegram::cashOrder($after);
            Notify::forOrder($after, 'cash_accepted');
        }
        return ['order' => $after, 'errors' => []];
    }

    /** Ghi lại toàn bộ dòng của đơn (xoá dòng cũ). $priced: kết quả Pricing::quote()['lines'] cùng thứ tự. */
    private static function writeItems(int $orderId, array $items, array $priced): void
    {
        Db::run('DELETE FROM order_items WHERE order_id = ?', [$orderId]);
        $now = Clock::sql();
        foreach ($items as $i => $it) {
            $pr = $priced[$i] ?? ['unit' => 0, 'addon_unit' => 0, 'line_total' => 0];
            Db::insert('order_items', [
                'order_id' => $orderId,
                'photo_id' => (int) $it['photo']['id'],
                'product_type' => (string) $it['size']['product_type'],
                'size_id' => (int) $it['size']['id'],
                'size_name' => (string) $it['size']['name'],
                'w_mm' => (int) $it['size']['w_mm'],
                'h_mm' => (int) $it['size']['h_mm'],
                'media_id' => (int) $it['size']['media_id'],
                'qty' => (int) $it['qty'],
                'pieces' => max(1, (int) ($it['pieces'] ?? 1)),
                'unit_price' => $pr['unit'],
                'addons_price' => $pr['addon_unit'],
                'line_total' => $pr['line_total'],
                'addons' => $it['addons'] ? json_encode(array_map(fn ($a) => [
                    'id' => (int) $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'price' => (int) $a['price'],
                ], $it['addons']), JSON_UNESCAPED_UNICODE) : null,
                'fit_mode' => $it['fit'],
                'crop_x' => round($it['crop']['x'], 4),
                'crop_y' => round($it['crop']['y'], 4),
                'crop_w' => round($it['crop']['w'], 4),
                'crop_h' => round($it['crop']['h'], 4),
                'params' => match (true) {
                    $it['size']['product_type'] === IdPhoto::TYPE => null,
                    Design::is((string) $it['size']['product_type']) => Design::paramsJson($it['params'] ?? []),
                    default => Images::paramsJson($it['params'] ?? []),
                },
                'low_res' => $it['low_res'] ? 1 : 0,
                'sort' => $i,
                'created_at' => $now,
            ]);
        }
    }

    /**
     * Chủ tiệm sửa đơn trước khi in (SPEC 2): tính lại giá theo bảng giá hiện tại, ghi lịch sử.
     * Chênh lệch tiền hiện ở đơn: còn thiếu → khách quét VietQR (cùng nội dung mã đơn) để trả thêm; thừa → chủ tiệm ghi khoản hoàn.
     * @param mixed $rawLines dòng mới (cùng định dạng khách gửi)
     * @return array{order:array, errors:array<string,string>}
     */
    public static function edit(int $orderId, mixed $rawLines, string $actor, string $reason): array
    {
        $o = self::find($orderId);
        if ($o === null) {
            throw new HttpException(404, 'not_found');
        }
        if (!in_array($o['status'], self::EDITABLE, true)) {
            throw new HttpException(409, 'not_editable');
        }
        $reason = trim($reason);
        if ($reason === '') {
            return ['order' => $o, 'errors' => ['reason' => 'required']];
        }
        $cart = Cart::items($rawLines, self::photosById($orderId));
        if ($cart['errors']) {
            return ['order' => $o, 'errors' => $cart['errors']];
        }
        $zoneFee = null;
        if ($o['method'] === 'ship') {
            $zone = $o['zone_id'] ? Db::one('SELECT * FROM zones WHERE id = ?', [$o['zone_id']]) : null;
            $zoneFee = $zone ? (int) $zone['fee'] : (int) $o['ship_fee'] + (int) $o['ship_discount'];
        }
        // Mã giảm giá đã gắn với đơn vẫn giữ (không kiểm lại hạn dùng / lượt dùng), chỉ tính lại số tiền giảm.
        $quote = Cart::quote($cart['items'], (string) ($o['coupon_code'] ?? ''), null, $zoneFee, $orderId, false);
        $p = $quote['pricing'];
        $before = sprintf('%s · %s', $o['summary'], Pricing::vnd((int) $o['total']));
        return Db::tx(function () use ($o, $cart, $quote, $p, $actor, $reason, $before): array {
            $locked = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$o['id']]);
            if (!in_array($locked['status'], self::EDITABLE, true)) {
                throw new HttpException(409, 'not_editable');
            }
            self::writeItems((int) $o['id'], $cart['items'], $p['lines']);
            PrintFiles::invalidate((int) $o['id'], $actor, 'đơn được sửa');
            Db::run(
                'UPDATE orders SET qty_total = ?, sheets = ?, summary = ?, subtotal = ?, discount = ?, ship_fee = ?, ship_discount = ?, total = ?, updated_at = ? WHERE id = ?',
                [min(65535, Cart::pieces($cart['items'])), min(65535, $quote['sheets']), Cart::summary($cart['items']), $p['subtotal'], $p['discount'], $p['ship_fee'], $p['ship_discount'], $p['total'], Clock::sql(), $o['id']]
            );
            Db::run('UPDATE coupon_uses SET discount = ?, updated_at = ? WHERE order_id = ?', [$p['discount'] + $p['ship_discount'], Clock::sql(), $o['id']]);
            $after = self::find((int) $o['id']);
            $due = self::amountDue($after);
            $note = sprintf('Sửa đơn (%s): %s → %s · %s', $reason, $before, $after['summary'] . ' · ' . Pricing::vnd((int) $after['total']),
                $due > 0 && $after['status'] !== 'pending' ? 'cần thu thêm ' . Pricing::vnd($due) : ($due < 0 ? 'cần hoàn ' . Pricing::vnd(-$due) : 'không chênh lệch'));
            if ($after['status'] !== 'pending' && $due !== 0) {
                Db::run('UPDATE orders SET review_note = ? WHERE id = ?', [mb_substr($note, 0, 300), $o['id']]);
            }
            self::event((int) $o['id'], $after['status'], $after['status'], $actor, $note);
            if ($after['status'] !== 'pending' && $due !== 0 && ($after['status'] !== 'pending_cash' || $due < 0)) {
                // SPEC 10.1: báo khách khoản cần thu thêm / sẽ hoàn (đơn tiền mặt chưa trả: khách trả đúng số mới khi tới nhận)
                Notify::forOrder($after, $due > 0 ? 'topup' : 'refund', Clock::sql() . '|' . $due);
            }
            if ($after['status'] === 'paid') {
                PrintFiles::enqueue((int) $o['id']);
            }
            return ['order' => self::find((int) $o['id']), 'errors' => []];
        });
    }

    /** Ghi nhận khoản hoàn tiền (chủ tiệm đã chuyển tay ngoài hệ thống). */
    public static function refund(int $orderId, int $amount, string $reason, string $txnRef, string $actor): array
    {
        $reason = trim($reason);
        if ($amount <= 0 || $reason === '') {
            throw new HttpException(422, 'invalid');
        }
        return Db::tx(function () use ($orderId, $amount, $reason, $txnRef, $actor): array {
            $o = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($o === null || $o['status'] === 'draft') {
                throw new HttpException(404, 'not_found');
            }
            if ($amount > (int) $o['paid_amount'] - (int) $o['refunded_amount']) {
                throw new HttpException(422, 'more_than_paid');
            }
            Db::insert('refunds', [
                'order_id' => $orderId, 'amount' => $amount, 'reason' => mb_substr($reason, 0, 300),
                'txn_ref' => trim($txnRef) !== '' ? mb_substr(trim($txnRef), 0, 64) : null, 'actor' => mb_substr($actor, 0, 60),
                'refunded_at' => Clock::now()->format('Y-m-d'), 'created_at' => Clock::sql(),
            ]);
            Db::run('UPDATE orders SET refunded_amount = refunded_amount + ?, updated_at = ? WHERE id = ?', [$amount, Clock::sql(), $orderId]);
            $after = self::find($orderId);
            if (self::amountDue($after) === 0 && $after['review_note'] !== null) {
                Db::run('UPDATE orders SET review_note = NULL WHERE id = ?', [$orderId]);
            }
            self::event($orderId, $o['status'], $o['status'], $actor, 'Hoàn ' . Pricing::vnd($amount) . ': ' . $reason . (trim($txnRef) !== '' ? ' (mã GD ' . trim($txnRef) . ')' : ''));
            return self::find($orderId);
        });
    }

    public static function refunds(int $orderId): array
    {
        return Db::all('SELECT * FROM refunds WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    /** Đổi trạng thái có kiểm tra. Trả về đơn sau khi đổi. */
    public static function transition(int $orderId, string $to, string $actor, ?string $note = null, array $extra = []): array
    {
        return Db::tx(function () use ($orderId, $to, $actor, $note, $extra): array {
            $o = Db::one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$orderId]);
            if ($o === null) {
                throw new HttpException(404, 'not_found');
            }
            if (!self::canTransition($o['status'], $to)) {
                throw new HttpException(409, 'bad_transition');
            }
            if ($to === 'shipping' && $o['method'] !== 'ship') {
                throw new HttpException(409, 'bad_transition');
            }
            $set = ['status' => $to, 'updated_at' => Clock::sql()] + $extra;
            if ($to === 'paid' && $o['paid_at'] === null) {
                $set['paid_at'] = Clock::sql();
            }
            $cols = implode(', ', array_map(fn ($k) => "$k = :$k", array_keys($set)));
            Db::run("UPDATE orders SET $cols WHERE id = :id", $set + ['id' => $orderId]);
            Coupons::onOrderStatus($orderId, $to);
            self::event($orderId, $o['status'], $to, $actor, $note);
            if ($to === 'paid') {
                PrintFiles::enqueue($orderId); // SPEC 8.4: đơn đã trả tiền → tự tạo file in qua hàng đợi
            }
            $after = (array) self::find($orderId);
            Notify::onStatus($after, (string) $o['status'], $to); // SPEC 10.1: xếp tin cho khách trong cùng giao dịch
            return $after;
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

    /** Đơn chờ tiền quá hạn → hết hạn (trả lượt mã giảm giá). */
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

    /** Ảnh còn lưu (chưa tới hạn xoá) để khách "In lại đơn này". */
    public static function photosKept(int $orderId): bool
    {
        return (bool) Db::value("SELECT 1 FROM order_photos WHERE order_id = ? AND file <> '' LIMIT 1", [$orderId]);
    }

    /**
     * "In lại đơn này" (SPEC 3.9): tạo bản nháp mới từ ảnh còn lưu, giữ các dòng (khổ còn bật).
     * Ảnh được sao chép sang tệp mới để hạn xoá của hai đơn độc lập nhau.
     */
    public static function reorder(array $order): array
    {
        if (in_array($order['status'], ['draft', 'pending'], true) || !self::photosKept((int) $order['id'])) {
            throw new HttpException(409, 'cannot_reorder');
        }
        if (Settings::get('accepting') !== '1') {
            throw new HttpException(503, 'not_accepting');
        }
        $draft = self::createDraft((string) $order['lang']);
        $map = [];
        foreach (self::photos((int) $order['id']) as $i => $p) {
            $copy = Images::copy($p['file']);
            if ($copy === null) {
                continue;
            }
            $map[(int) $p['id']] = Db::insert('order_photos', [
                'order_id' => $draft['id'], 'kind' => $p['kind'] ?? 'photo', 'src_id' => null, 'file' => $copy, 'orig_name' => $p['orig_name'],
                'w_px' => $p['w_px'], 'h_px' => $p['h_px'], 'taken_at' => $p['taken_at'], 'icc' => $p['icc'] ?? null, 'color' => $p['color'] ?? 'srgb',
                'faces' => $p['faces'] ?? null, 'meta' => $p['meta'] ?? null, 'sort' => $i, 'created_at' => Clock::sql(),
            ]);
        }
        // ảnh thẻ: nối lại ảnh đã xử lý với bản sao ảnh gốc; thiếu ảnh gốc thì bỏ cả ảnh đã xử lý
        foreach (self::photos((int) $order['id']) as $p) {
            if (($p['kind'] ?? 'photo') !== IdPhoto::KIND_OUT || !isset($map[(int) $p['id']])) {
                continue;
            }
            $src = $map[(int) $p['src_id']] ?? null;
            if ($src === null) {
                self::removePhoto(self::find((int) $draft['id']) ?? $draft, $map[(int) $p['id']]);
                unset($map[(int) $p['id']]);
                continue;
            }
            Db::run('UPDATE order_photos SET src_id = ? WHERE id = ?', [$src, $map[(int) $p['id']]]);
        }
        $enabled = [];
        foreach (Catalog::sizes() as $s) {
            $enabled[(int) $s['id']] = true;
        }
        foreach (self::items((int) $order['id']) as $i => $it) {
            if (!isset($map[(int) $it['photo_id']]) || !isset($enabled[(int) $it['size_id']])) {
                continue;
            }
            $row = $it;
            if (($it['product_type'] ?? '') === 'collage') {
                // ô collage trỏ tới bản sao ảnh; thiếu ảnh của ô nào thì bỏ cả dòng
                $p = Design::params($it['params']);
                foreach ($p['cells'] ?? [] as $k => $c) {
                    if (!isset($map[(int) ($c['p'] ?? 0)])) {
                        continue 2;
                    }
                    $p['cells'][$k]['p'] = $map[(int) $c['p']];
                }
                $row['params'] = Design::paramsJson($p);
            }
            unset($row['id']);
            $row['order_id'] = $draft['id'];
            $row['photo_id'] = $map[(int) $it['photo_id']];
            $row['created_at'] = Clock::sql();
            Db::insert('order_items', $row);
        }
        return self::find((int) $draft['id']);
    }

    /** Dòng gợi ý của bản nháp (vd sau "In lại đơn này") cho trang đặt in. */
    public static function draftLines(int $orderId): array
    {
        return array_map(fn ($it) => [
            'photo_id' => (int) $it['photo_id'], 'size_id' => (int) $it['size_id'], 'qty' => (int) $it['qty'], 'type' => (string) $it['product_type'],
            'addons' => array_map(fn ($a) => (int) $a['id'], self::itemAddons($it)), 'fit' => $it['fit_mode'],
            'crop' => ['x' => (float) $it['crop_x'], 'y' => (float) $it['crop_y'], 'w' => (float) $it['crop_w'], 'h' => (float) $it['crop_h']],
        ] + (Design::is((string) $it['product_type']) ? ['params' => self::designClientParams($it)] : Images::params($it['params'] ?? null)), self::items($orderId));
    }

    /** Tham số dòng thiết kế gửi lại trang đặt (bỏ phần server tự thêm: thông số thẻ, ô bố cục). */
    public static function designClientParams(array $it): array
    {
        $p = Design::params($it['params'] ?? null);
        unset($p['card']);
        if (isset($p['cells']) && is_array($p['cells'])) {
            $p['cells'] = array_map(fn ($c) => ['p' => (int) ($c['p'] ?? 0), 'c' => $c['c'] ?? null], $p['cells']);
        }
        return $p;
    }

    /** Tham số chỉnh của dòng đã lưu, theo đúng định dạng khách gửi (dùng khi chủ tiệm sửa đơn). */
    public static function lineParams(array $it): array
    {
        return Design::is((string) $it['product_type']) ? self::designClientParams($it) : Images::params($it['params'] ?? null);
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
            Db::run("UPDATE orders SET print_state = 'deleted' WHERE id = ? AND print_state <> ''", [$o['id']]);
            Jobs::cancel('print_file', (int) $o['id']);
        }
        $id = self::cleanupIdPhotos();
        return ['drafts' => count($drafts), 'photos' => count($old), 'id_photos' => $id];
    }

    /**
     * Ảnh thẻ là dữ liệu cá nhân nhạy cảm hơn (SPEC 4, 14): xoá sớm hơn ảnh thường — id_keep_days ngày (mặc định 3) sau khi
     * đơn xong hoặc bị huỷ. Tệp in của đơn (có chứa ảnh thẻ) bị xoá cùng. Đơn chưa xong vẫn theo hạn 7 ngày chung.
     */
    public static function cleanupIdPhotos(): int
    {
        $days = max(0, Settings::int('id_keep_days'));
        $cut = Clock::sql(Clock::now()->modify('-' . $days . ' days'));
        $rows = Db::all(
            "SELECT DISTINCT o.id FROM orders o JOIN order_photos p ON p.order_id = o.id
             WHERE o.status IN ('done', 'cancelled') AND p.kind IN ('id_src', 'id_out') AND p.file <> ''
               AND COALESCE((SELECT MAX(e.created_at) FROM order_events e WHERE e.order_id = o.id AND e.to_status = o.status), o.updated_at) < ?",
            [$cut]
        );
        foreach ($rows as $o) {
            foreach (Db::all("SELECT file FROM order_photos WHERE order_id = ? AND kind IN ('id_src', 'id_out') AND file <> ''", [$o['id']]) as $p) {
                Images::delete($p['file']);
            }
            Db::run("UPDATE order_photos SET file = '' WHERE order_id = ? AND kind IN ('id_src', 'id_out')", [$o['id']]);
            self::removePrintDir((int) $o['id']);
            Db::run("UPDATE orders SET print_state = 'deleted' WHERE id = ? AND print_state <> ''", [$o['id']]);
            Jobs::cancel('print_file', (int) $o['id']);
        }
        return count($rows);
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
